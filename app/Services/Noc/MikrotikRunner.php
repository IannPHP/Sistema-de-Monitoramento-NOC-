<?php

namespace App\Services\Noc;

use App\Models\Device;

/**
 * Coleta de uma RB MikroTik: link, PPPoE, CPU e memória.
 */
class MikrotikRunner extends Runner
{
    /** Segundos depois de ligar em que a RB conta como "reiniciou". */
    public const REBOOT_WINDOW = 600;

    private MikrotikSsh $ssh;

    private ?array $prevUsers = null;

    /** contagem de PPPoE das últimas coletas: [[ts, sessões], ...] */
    private array $history = [];

    /** coletas seguidas acima/abaixo do limite, por alvo de ping: alvo => [perda, latência] */
    private array $pingHits = [];

    /** janela usada para achar o "antes" da queda em massa (a queda pode vir em mais de uma coleta) */
    private const DROP_WINDOW = 180;

    /** sessões antes de uma queda em massa ainda ativa */
    private ?array $dropBase = null;

    private array $usage;

    /** todos os logins PPPoE já vistos nesta RB: usuário => [ip, mac, primeira vez, última vez online] */
    private array $known;

    public function __construct(Device $device, Monitor $monitor)
    {
        parent::__construct($device, $monitor);
        $this->ssh = new MikrotikSsh($device->mikrotikConfig());
        [, $saved] = Store::getState($this->key('usage_today'));
        $this->usage = $saved ?: ['day' => null, 'users' => []];
        [, $known] = Store::getState($this->key('ppp_known'));
        $this->known = $known ?: [];
    }

    protected function failRule(): string
    {
        return 'rb_sem_resposta';
    }

    /** A RB já tenta 2 conexões dentro da mesma coleta: alarma na 1ª coleta sem resposta. */
    protected function failAfter(): int
    {
        return 1;
    }

    protected function failCategory(): string
    {
        return 'link';
    }

    public function tick(int $now): void
    {
        try {
            $r = $this->ssh->poll();
        } catch (\Throwable $e) {
            $this->failed($e);

            return;
        }
        $this->recovered();
        $cfg = $this->device->mikrotikConfig();
        // tira os logins PPPoE que não são clientes (ex.: o link que chega por PPPoE)
        if ($cfg['ppp_ignore']) {
            $ignore = array_map('mb_strtolower', $cfg['ppp_ignore']);
            $r['sessions'] = array_values(array_filter($r['sessions'], fn ($s) => ! in_array(mb_strtolower($s['user']), $ignore, true)));
            $r['samples']['pppoe.count'] = count($r['sessions']);
        }
        $info = $r['info'];
        $samples = $r['samples'];

        $this->flag('wan_down', ! $info['wan_up'], 'link_caiu', "Porta do link ({$cfg['wan_interface']}) CAIU", "Porta do link ({$cfg['wan_interface']}) voltou",
            'link', ['Interface' => $cfg['wan_interface'], 'Contratado' => $cfg['wan_capacity_mbps'].' Mbps']);
        // reinício: a RB voltou ligada há menos de 10 min (o alarme fecha sozinho depois disso)
        $up = $info['uptime_s'] ?? null;
        $this->flag('rb_reboot', $up !== null && $up < self::REBOOT_WINDOW, 'rb_reiniciou', 'RB reiniciou (ligada há '.intdiv((int) $up, 60).' min)',
            'RB estável de novo (ligada há mais de 10 min)', 'equipamento', ['Ligada há' => intdiv((int) $up, 60).' min', 'Versão' => $info['version'] ?? '']);
        $cap = $cfg['wan_capacity_mbps'] * 1e6;
        $pct = $cap ? 100 * ($samples['wan.rx_bps'] ?? 0) / $cap : 0;
        $lim = config('noc.alerts.wan_usage_pct');
        $this->flag('wan_full', $pct >= $lim, 'link_cheio', "Link acima de {$lim}% da capacidade", 'Consumo do link normalizado', 'link_cheio');
        $this->cpuAlarm($samples['rb.cpu'] ?? null, $cfg);
        $this->wanDrop($samples['wan.rx_bps'] ?? null, $now, $cfg);

        $this->sessions($r['sessions'], $now, $cfg);
        $samples['pppoe.offline'] = $this->known($r['sessions'], $now, $cfg);
        $samples += $this->ping($r['ping'] ?? [], $cfg, $now);
        $info['olt_ping'] = $this->oltPing($r['olt_ping'] ?? null, $cfg, $samples);
        $samples += $this->equip($r['equip'] ?? [], $now);
        $this->ports($r['ports'] ?? [], $now);
        $this->links($r['links'] ?? [], $now);
        $samples += $this->linkPing($r['link_ping'] ?? [], $cfg, $now);
        $this->usage($r, $now);
        Store::setState($this->key('rb'), $info, $now);
        $this->write($now, $samples);
    }

    /** Coletas seguidas com a CPU acima do limite. */
    private int $cpuHigh = 0;

    /** @var array<int, array{0: int, 1: float}> download do link nos últimos 15 min */
    private array $wanHist = [];

    /** Média de antes da queda de consumo (null = sem queda) e coletas seguidas abaixo. */
    private ?array $wanDropBase = null;

    private int $wanLow = 0;

    private function cpuAlarm(?float $cpu, array $cfg): void
    {
        $lim = $cfg['cpu_alert_pct'];
        if ($cpu === null || $lim <= 0) {
            return;
        }
        $this->cpuHigh = $cpu >= $lim ? $this->cpuHigh + 1 : 0;
        $active = ($this->flags['rb_cpu']['active'] ?? false) ? $cpu >= $lim : $this->cpuHigh >= 3;
        $this->flag('rb_cpu', $active, 'rb_cpu_alta', sprintf('CPU da RB alta: %.0f%% (limite %.0f%%)', $cpu, $lim),
            sprintf('CPU da RB normalizada: %.0f%%', $cpu), 'equipamento', ['CPU' => sprintf('%.0f%%', $cpu), 'Limite' => sprintf('%.0f%%', $lim)]);
    }

    /**
     * Consumo do link caiu de repente: download abaixo de (100 - X)% da média dos 15 min anteriores
     * em 2 coletas seguidas, se essa média passava do mínimo. Fecha quando volta a 70% da média de antes.
     */
    private function wanDrop(?float $bps, int $now, array $cfg): void
    {
        if ($bps === null || $cfg['wan_drop_pct'] <= 0) {
            return;
        }
        $mb = fn ($v) => number_format($v / 1e6, 1, ',', '.').' Mbps';
        if ($this->wanDropBase !== null) {
            if ($bps >= 0.7 * $this->wanDropBase['avg'] || $now - $this->wanDropBase['ts'] > 7200) {
                $this->flag('wan_drop', false, 'link_consumo_caiu', '', "Consumo do link normalizado: {$mb($bps)} (antes da queda: {$mb($this->wanDropBase['avg'])})", 'link',
                    ['Antes da queda' => $mb($this->wanDropBase['avg']), 'Agora' => $mb($bps)]);
                $this->wanDropBase = null;
                $this->wanHist = [];
            }

            return;
        }
        // média dos 15 min, sem as 2 últimas coletas (a queda pode ter começado nelas)
        $old = array_slice($this->wanHist, 0, -2);
        $avg = count($old) >= 6 ? array_sum(array_column($old, 1)) / count($old) : null;
        $low = $avg !== null && $avg >= $cfg['wan_drop_min_mbps'] * 1e6 && $bps <= $avg * (1 - $cfg['wan_drop_pct'] / 100);
        $this->wanLow = $low ? $this->wanLow + 1 : 0;
        if ($this->wanLow >= 2) {
            $this->wanDropBase = ['avg' => $avg, 'ts' => $now];
            $this->wanLow = 0;
            $this->flag('wan_drop', true, 'link_consumo_caiu', sprintf('Consumo do link caiu: %s → %s (%.0f%% a menos)', $mb($avg), $mb($bps), 100 * (1 - $bps / $avg)), '', 'link',
                ['Média dos 15 min' => $mb($avg), 'Agora' => $mb($bps), 'Interface' => $cfg['wan_interface']]);

            return;
        }
        $this->wanHist[] = [$now, $bps];
        $this->wanHist = array_values(array_filter($this->wanHist, fn ($h) => $now - $h[0] <= 900));
    }

    private function sessions(array $sessions, int $now, array $cfg): void
    {
        $names = array_column($sessions, 'user');
        if ($this->prevUsers !== null) {
            foreach (['desconectou' => array_diff($this->prevUsers, $names), 'conectou' => array_diff($names, $this->prevUsers)] as $verb => $list) {
                if (count($list) > 15) {
                    Store::addEvent('info', $this->device->name, count($list)." clientes PPPoE {$verb}");
                } else {
                    foreach ($list as $u) {
                        Store::addEvent('info', $this->device->name, "PPPoE {$u} {$verb}");
                    }
                }
            }
        }
        $count = count($sessions);
        // Queda em massa: compara com o maior número de sessões dos últimos 3 minutos (pega também
        // uma queda que vem aos poucos, em 2 ou 3 coletas). Precisa passar dos dois limites da RB:
        // a porcentagem e o mínimo de clientes que caíram. O alerta fica ativo até voltarem 80%
        // das sessões de antes da queda (ou até 2 horas), para não avisar "voltou" à toa.
        $this->history = array_values(array_filter($this->history, fn ($h) => $now - $h[0] <= self::DROP_WINDOW));
        $base = $this->history ? max(array_column($this->history, 1)) : null;
        if ($this->dropBase === null && $base) {
            $lost = $base - $count;
            $drop = 100 * $lost / $base;
            if ($base >= 3 && $lost >= max(1, $cfg['pppoe_drop_min']) && $drop >= $cfg['pppoe_drop_pct']) {
                $this->dropBase = ['count' => $base, 'ts' => $now];
                $this->flag('pppoe_drop', true, 'pppoe_queda',
                    sprintf('Queda em massa de PPPoE: %d → %d sessões (%d caíram, %.0f%%)', $base, $count, $lost, $drop), '', 'pppoe',
                    ['Antes' => "{$base} sessões", 'Agora' => "{$count} sessões", 'Caíram' => "{$lost} clientes", 'Queda' => sprintf('%.0f%%', $drop)]);
                $this->history = [];   // a próxima queda conta a partir daqui
            }
        } elseif ($this->dropBase !== null && ($count >= 0.8 * $this->dropBase['count'] || $now - $this->dropBase['ts'] > 7200)) {
            $this->flag('pppoe_drop', false, 'pppoe_queda', '', "Sessões PPPoE voltaram: {$count} online (antes da queda: {$this->dropBase['count']})", 'pppoe',
                ['Antes da queda' => "{$this->dropBase['count']} sessões", 'Agora' => "{$count} sessões"]);
            $this->dropBase = null;
        }
        $this->history[] = [$now, $count];

        // Poucos clientes online: abaixo do mínimo configurado na RB (vazio = não confere)
        if ($cfg['pppoe_min'] !== null && $cfg['pppoe_min'] > 0) {
            $this->flag('pppoe_low', $count < $cfg['pppoe_min'], 'pppoe_baixo',
                "Poucos clientes PPPoE online: {$count} (mínimo {$cfg['pppoe_min']})", "Clientes PPPoE online normalizados: {$count}", 'pppoe',
                ['Online' => "{$count} sessões", 'Mínimo' => "{$cfg['pppoe_min']} sessões"]);
        } elseif (isset($this->flags['pppoe_low'])) {
            $this->flag('pppoe_low', false, 'pppoe_baixo', '', 'Alarme de mínimo de PPPoE desligado', 'pppoe');
        }

        $day = (new \DateTime('@'.$now))->setTimezone(new \DateTimeZone(config('noc.timezone')))->format('Y-m-d');
        if ($this->usage['day'] !== $day) {
            $this->usage = ['day' => $day, 'users' => []];
        }
        foreach ($sessions as $s) {
            $u = $this->usage['users'][$s['user']] ?? [0, 0];
            $this->usage['users'][$s['user']] = [$u[0] + ($s['down_bytes'] ?? 0), $u[1] + ($s['up_bytes'] ?? 0)];
        }
        Store::setState($this->key('sessions'), $sessions, $now);
        Store::setState($this->key('usage_today'), $this->usage, $now);
    }

    /**
     * Guarda todos os logins PPPoE que já conectaram na RB (os clientes autenticam por RADIUS,
     * então a RB não tem a lista completa). Offline = já foi visto e não está conectado agora.
     * Quem fica offline mais que "pppoe_offline_days" (padrão 30) sai da lista: cliente cancelado.
     *
     * @return int clientes offline
     */
    private function known(array $sessions, int $now, array $cfg): int
    {
        $ignore = array_map('mb_strtolower', $cfg['ppp_ignore']);
        foreach ($sessions as $s) {
            $old = $this->known[$s['user']] ?? null;
            $this->known[$s['user']] = ['address' => $s['address'], 'mac' => $s['mac'], 'first' => $old['first'] ?? $now, 'last' => $now];
        }
        $keep = max(1, $cfg['pppoe_offline_days']) * 86400;
        $online = array_flip(array_column($sessions, 'user'));
        $offline = 0;
        foreach ($this->known as $u => $k) {
            if ($now - $k['last'] > $keep || in_array(mb_strtolower($u), $ignore, true)) {
                unset($this->known[$u]);
            } elseif (! isset($online[$u])) {
                $offline++;
            }
        }
        $this->clientAlarms($online, $now, $cfg);
        Store::setState($this->key('ppp_known'), $this->known, $now);

        return $offline;
    }

    /**
     * Ping feito pela própria RB: perda de pacotes e latência por alvo.
     * Alarma na 2ª coleta seguida fora do limite e normaliza na 2ª seguida dentro (sem pisca-pisca).
     *
     * @return array métricas ping.<alvo>.loss e ping.<alvo>.rtt
     */
    private function ping(array $results, array $cfg, int $now): array
    {
        $samples = [];
        $state = [];
        $labels = array_column($cfg['ping_list'] ?? [], 0, 1);
        foreach ($results as $t => $p) {
            $k = self::pingKey($t);
            $name = ($labels[$t] ?? $t) === $t ? $t : "{$labels[$t]} ({$t})";
            $samples["ping.{$k}.loss"] = $p['loss'];
            $samples["ping.{$k}.rtt"] = $p['rtt'];
            $state[] = ['target' => $t, 'label' => $labels[$t] ?? $t, 'key' => $k] + $p;
            if ($p['error'] !== null) {
                // sem permissão ou sem leitura: não decide nada, só registra uma vez
                if (($this->pingHits[$t]['err'] ?? null) !== $p['error']) {
                    Store::addEvent('info', $this->device->name, "Ping da RB para {$name}: {$p['error']}");
                }
                $this->pingHits[$t]['err'] = $p['error'];

                continue;
            }
            $h = ($this->pingHits[$t] ?? []) + ['loss' => 0, 'rtt' => 0, 'err' => null];
            $h['err'] = null;
            $lossBad = $p['loss'] !== null && $p['loss'] >= $cfg['ping_loss_pct'];
            $rttBad = $cfg['ping_max_ms'] && $p['rtt'] !== null && $p['rtt'] > $cfg['ping_max_ms'];
            // contador: positivo = coletas seguidas ruins, negativo = coletas seguidas boas
            foreach (['loss' => $lossBad, 'rtt' => $rttBad] as $m => $bad) {
                $h[$m] = $bad ? min(10, max(1, $h[$m] + 1)) : max(-10, min(-1, $h[$m] - 1));
            }
            $this->pingHits[$t] = $h;
            $details = ['Destino' => $name, 'Perda' => $p['loss'] === null ? '—' : str_replace('.', ',', (string) $p['loss']).'%',
                'Latência média' => $p['rtt'] === null ? '—' : number_format($p['rtt'], 1, ',', '').' ms',
                'Pings' => "{$p['received']} de {$p['sent']} responderam"];
            $lossOn = ($this->flags["ping_loss_{$k}"]['active'] ?? false) ? $h['loss'] > -2 : $h['loss'] >= 2;
            $this->flag("ping_loss_{$k}", $lossOn, 'rb_ping_perda',
                $p['loss'] >= 100 ? "Ping da RB para {$name}: sem resposta (100% de perda)" : "Ping da RB para {$name}: perda de pacotes de {$details['Perda']}",
                "Ping da RB para {$name}: perda de pacotes normalizada ({$details['Perda']})", 'link', $details);
            if ($cfg['ping_max_ms'] || isset($this->flags["ping_rtt_{$k}"])) {
                $rttOn = $cfg['ping_max_ms'] && (($this->flags["ping_rtt_{$k}"]['active'] ?? false) ? $h['rtt'] > -2 : $h['rtt'] >= 2);
                $this->flag("ping_rtt_{$k}", (bool) $rttOn, 'rb_ping_latencia',
                    "Ping da RB para {$name}: latência alta ({$details['Latência média']}, limite ".(int) $cfg['ping_max_ms'].' ms)',
                    "Ping da RB para {$name}: latência normalizada ({$details['Latência média']})", 'link', $details);
            }
        }
        // alvo tirado da RB: fecha o alarme que tinha ficado aberto
        $keys = array_column($state, 'key');
        foreach ($this->flags as $fk => $f) {
            if ($f['active'] && preg_match('/^ping_(loss|rtt)_(.+)$/', $fk, $m) && ! in_array($m[2], $keys, true)) {
                $this->flag($fk, false, $f['rule'], '', 'Ping da RB: destino removido do monitoramento', 'link');
            }
        }
        Store::setState($this->key('ping'), $state, $now);

        return $samples;
    }

    /** porta da RB não encontrada (avisa uma vez no registro de eventos) */
    private array $portMissing = [];

    /**
     * Portas da RB acompanhadas (ex.: DVR=ether4): UP/DOWN e tráfego no quadro "Equipamentos da rede".
     * Alarma assim que a porta perde o link e fecha quando volta (igual à porta do link).
     */
    private function ports(array $list, int $now): void
    {
        $keys = [];
        foreach ($list as $p) {
            $keys[] = $p['key'];
            $name = "Porta {$p['label']} ({$p['interface']})";
            if ($p['running'] === null) {
                if (! isset($this->portMissing[$p['key']])) {
                    Store::addEvent('info', $this->device->name, "{$name}: interface não encontrada na RB (confira o nome)");
                }
                $this->portMissing[$p['key']] = true;

                continue;
            }
            unset($this->portMissing[$p['key']]);
            $this->flag("port_{$p['key']}", ! $p['running'], 'rb_porta_caiu', "{$name} CAIU (sem link)", "{$name} voltou", 'porta',
                ['Porta' => $p['label'], 'Interface' => $p['interface']]);
        }
        foreach ($this->flags as $fk => $f) {
            if ($f['active'] && str_starts_with($fk, 'port_') && ! in_array(substr($fk, 5), $keys, true)) {
                $this->flag($fk, false, $f['rule'], '', 'Porta removida do monitoramento', 'porta');
            }
        }
        Store::setState($this->key('ports'), $list, $now);
    }

    /** Links extras (backup, LAN, SFP...): alarme na hora em que a interface fica sem link. */
    private function links(array $list, int $now): void
    {
        $keys = [];
        foreach ($list as $l) {
            $keys[] = $l['key'];
            if ($l['running'] === null) {
                continue;   // interface não encontrada: aparece "?" no painel
            }
            $name = "Link {$l['label']} ({$l['interface']})";
            $this->flag("xlink_{$l['key']}", ! $l['running'], 'link_extra_caiu', "{$name} CAIU", "{$name} voltou", 'link',
                ['Link' => $l['label'], 'Interface' => $l['interface']]);
        }
        foreach ($this->flags as $fk => $f) {
            if ($f['active'] && str_starts_with($fk, 'xlink_') && ! in_array(substr($fk, 6), $keys, true)) {
                $this->flag($fk, false, $f['rule'], '', 'Link removido do monitoramento', 'link');
            }
        }
        Store::setState($this->key('links'), $list, $now);
    }

    /** coletas seguidas ruins (+) ou boas (-) do ping de cada link */
    private array $linkPingHits = [];

    /**
     * Ping que sai pela interface do link (ex.: 8.8.8.8 pelo PPPoE): o link pode estar UP e não passar tráfego.
     * Sem resposta em 2 coletas = "Link sem ping"; perda acima do limite da RB em 2 coletas = perda no link.
     */
    private function linkPing(array $results, array $cfg, int $now): array
    {
        $samples = [];
        $names = [(string) $cfg['wan_interface'] => 'principal'] + array_column($cfg['link_list'], 0, 1);
        $seen = [];
        foreach ($results as $key => $p) {
            $k = MikrotikSsh::metricKey($p['interface']);
            $seen[] = $k;
            $samples["lping.{$k}.loss"] = $p['loss'];
            $samples["lping.{$k}.rtt"] = $p['rtt'];
            if ($p['error'] !== null || $p['loss'] === null) {
                continue;
            }
            $h = $this->linkPingHits[$k] ?? ['dead' => 0, 'loss' => 0];
            foreach (['dead' => $p['loss'] >= 100, 'loss' => $p['loss'] >= $cfg['ping_loss_pct'] && $p['loss'] < 100] as $m => $bad) {
                $h[$m] = $bad ? min(10, max(1, $h[$m] + 1)) : max(-10, min(-1, $h[$m] - 1));
            }
            $this->linkPingHits[$k] = $h;
            $name = 'Link '.($names[$p['interface']] ?? $p['interface'])." ({$p['interface']})";
            $loss = str_replace('.', ',', (string) $p['loss']).'%';
            $details = ['Link' => $p['interface'], 'Destino' => $p['target'], 'Perda' => $loss,
                'Latência média' => $p['rtt'] === null ? '—' : number_format($p['rtt'], 1, ',', '').' ms'];
            $on = fn ($f, $c) => ($this->flags[$f]['active'] ?? false) ? $c > -2 : $c >= 2;
            $this->flag("lping_dead_{$k}", $on("lping_dead_{$k}", $h['dead']), 'link_sem_ping',
                "{$name}: sem resposta ao ping para {$p['target']} (link sem tráfego)", "{$name}: voltou a responder ao ping ({$p['target']})", 'link', $details);
            $this->flag("lping_loss_{$k}", $on("lping_loss_{$k}", $h['loss']), 'rb_ping_perda',
                "{$name}: perda de pacotes de {$loss} no ping para {$p['target']}", "{$name}: perda de pacotes normalizada ({$loss})", 'link', $details);
        }
        foreach ($this->flags as $fk => $f) {
            if ($f['active'] && preg_match('/^lping_(dead|loss)_(.+)$/', $fk, $m) && ! in_array($m[2], $seen, true)) {
                $this->flag($fk, false, $f['rule'], '', 'Ping do link desligado', 'link');
            }
        }
        Store::setState($this->key('link_ping'), $results, $now);

        return $samples;
    }

    /** coletas seguidas sem resposta, por equipamento da rede */
    private array $equipFails = [];

    /**
     * Equipamentos da rede do cliente (Decos, switches, câmeras...) pingados pela RB.
     * Alarma quando o equipamento não responde em 2 coletas seguidas e fecha na 1ª resposta.
     *
     * @return array métricas equip.<ip>.rtt e equip.<ip>.loss
     */
    private function equip(array $list, int $now): array
    {
        $samples = [];
        $state = [];
        foreach ($list as $e) {
            $k = self::pingKey($e['target']);
            $name = "{$e['label']} ({$e['target']})";
            $state[] = ['key' => $k, 'up' => $e['error'] === null && $e['loss'] !== null ? $e['loss'] < 100 : null] + $e;
            if (($e['down_bps'] ?? null) !== null) {
                $samples["equip.{$k}.down_bps"] = $e['down_bps'];
                $samples["equip.{$k}.up_bps"] = $e['up_bps'];
            }
            if ($e['error'] !== null || $e['loss'] === null) {
                continue;
            }
            $samples["equip.{$k}.rtt"] = $e['rtt'];
            $samples["equip.{$k}.loss"] = $e['loss'];
            $this->equipFails[$k] = $e['loss'] >= 100 ? ($this->equipFails[$k] ?? 0) + 1 : 0;
            $was = $this->flags["equip_{$k}"]['active'] ?? false;
            $this->flag("equip_{$k}", $was ? $e['loss'] >= 100 : $this->equipFails[$k] >= 2, 'rb_equip_down',
                "{$name} não responde ao ping da RB", "{$name} voltou a responder", 'equipamento',
                ['Equipamento' => $e['label'], 'IP' => $e['target'], 'Pings' => "{$e['received']} de {$e['sent']} responderam"]);
        }
        // equipamento tirado da lista: fecha o alarme que tinha ficado aberto
        $keys = array_column($state, 'key');
        foreach ($this->flags as $fk => $f) {
            if ($f['active'] && str_starts_with($fk, 'equip_') && ! in_array(substr($fk, 6), $keys, true)) {
                $this->flag($fk, false, $f['rule'], '', 'Equipamento removido do monitoramento', 'equipamento');
            }
        }
        Store::setState($this->key('equip'), $state, $now);

        return $samples;
    }

    /**
     * Um alarme por cliente PPPoE desconectado há mais de "pppoe_client_down_min" minutos.
     * Fecha sozinho quando o cliente volta; cliente que saiu da lista (cancelado) só some.
     */
    private function clientAlarms(array $online, int $now, array $cfg): void
    {
        $limit = $cfg['pppoe_client_down_min'] * 60;
        foreach ($this->known as $u => $k) {
            $key = 'ppp_'.$u;
            $down = $limit > 0 && ! isset($online[$u]) && $now - $k['last'] >= $limit;
            if (! $down && ! isset($this->flags[$key])) {
                continue;   // cliente online que nunca alarmou: nada a fazer
            }
            $this->flag($key, $down, 'pppoe_cliente', "Cliente PPPoE {$u} caiu", "Cliente PPPoE {$u} voltou", 'pppoe_cliente',
                ['Cliente' => $u, 'Último IP' => $k['address'] ?: '—', 'MAC' => $k['mac'] ?: '—',
                    'Visto pela última vez' => (new \DateTime('@'.$k['last']))->setTimezone(new \DateTimeZone(config('noc.timezone')))->format('d/m/Y H:i')]);
            if (! $down) {
                unset($this->flags[$key]);
            }
        }
        // saiu da lista de conhecidos (cancelado ou ignorado): tira o alarme sem avisar "voltou"
        foreach (array_keys($this->flags) as $key) {
            if (str_starts_with($key, 'ppp_') && ! isset($this->known[substr($key, 4)])) {
                unset($this->flags[$key]);
            }
        }
    }

    private int $oltPingFails = 0;

    /**
     * Ping da RB até o IP de gerência da OLT: latência no painel e alarme "OLT não responde ao ping"
     * (2 coletas seguidas sem nenhuma resposta).
     */
    private function oltPing(?array $p, array $cfg, array &$samples): ?array
    {
        if (! $cfg['olt_ping_ip']) {
            if (isset($this->flags['olt_ping_down'])) {
                $this->flag('olt_ping_down', false, 'olt_sem_ping', '', 'Ping da OLT pela RB desligado', 'equipamento');
            }

            return null;
        }
        if (! $p || $p['error'] !== null) {
            return ['target' => $cfg['olt_ping_ip'], 'loss' => null, 'rtt' => null, 'error' => $p['error'] ?? 'sem resposta do ping'];
        }
        $samples['oltping.rtt'] = $p['rtt'];
        $samples['oltping.loss'] = $p['loss'];
        $this->oltPingFails = $p['loss'] >= 100 ? $this->oltPingFails + 1 : 0;
        $was = $this->flags['olt_ping_down']['active'] ?? false;
        $this->flag('olt_ping_down', $was ? $p['loss'] >= 100 : $this->oltPingFails >= 2, 'olt_sem_ping',
            "OLT ({$cfg['olt_ping_ip']}) não responde ao ping da RB", "OLT ({$cfg['olt_ping_ip']}) respondendo novamente ao ping da RB", 'equipamento',
            ['Destino' => $cfg['olt_ping_ip'], 'Perda' => str_replace('.', ',', (string) $p['loss']).'%']);

        return ['target' => $cfg['olt_ping_ip'], 'loss' => $p['loss'], 'rtt' => $p['rtt'], 'error' => null];
    }

    /** Alvo do ping no nome da métrica (8.8.8.8 → 8_8_8_8). */
    public static function pingKey(string $target): string
    {
        return MikrotikSsh::metricKey($target);
    }

    /** Soma o consumo do link e de cada cliente no dia, para os relatórios. */
    private function usage(array $r, int $now): void
    {
        $dt = (float) ($r['dt'] ?? 0);
        $dt = $dt > 0 && $dt <= 300 ? (int) round($dt) : 0;   // sem somar buracos longos de coleta
        $rows = [[
            'kind' => 'link', 'name' => $this->device->mikrotikConfig()['wan_interface'],
            // visto da RB: o que entra pela porta do link é o download
            'down' => $r['samples']['wan.rx_bytes'] ?? 0, 'up' => $r['samples']['wan.tx_bytes'] ?? 0,
            'seconds' => $r['samples']['wan.rx_bytes'] !== null ? $dt : 0,
        ]];
        foreach ($r['sessions'] as $s) {
            $rows[] = ['kind' => 'cliente', 'name' => $s['user'], 'down' => $s['down_bytes'] ?? 0, 'up' => $s['up_bytes'] ?? 0,
                'seconds' => $s['down_bytes'] !== null ? $dt : 0];
        }
        // consumo de cada equipamento da rede (fila simples do IP na RB)
        foreach ($r['equip'] ?? [] as $e) {
            if (($e['down_bytes'] ?? null) !== null) {
                $rows[] = ['kind' => 'equipamento', 'name' => $e['target'], 'down' => $e['down_bytes'], 'up' => $e['up_bytes'], 'seconds' => $dt];
            }
        }
        // consumo de cada link extra (kind xlink: fica fora do relatório do link principal)
        foreach ($r['links'] ?? [] as $l) {
            if (($l['rx_bytes'] ?? null) !== null) {
                $rows[] = ['kind' => 'xlink', 'name' => $l['interface'], 'down' => $l['rx_bytes'], 'up' => $l['tx_bytes'], 'seconds' => $dt];
            }
        }
        Store::addUsage($this->device->id, Store::localDay($now), $rows);
    }

    public function close(): void
    {
        $this->ssh->reset();
    }
}
