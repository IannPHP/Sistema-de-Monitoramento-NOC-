<?php

namespace App\Services\Noc;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ciclo de coleta: chama a RB e a OLT, grava as métricas e gera os alertas.
 * Roda em loop no container "coletor" (php artisan noc:coletar).
 */
class Monitor
{
    private ?MikrotikSsh $rb = null;

    private ?HiosoOlt $olt = null;

    private ?Demo $demo = null;

    private array $flags = [];      // alertas ativos

    private array $errors = [];     // coletor => mensagem

    private ?array $prevUsers = null;

    private ?int $prevCount = null;

    private ?array $prevOnus = null;

    private int $lastOlt = 0;

    private array $usage;           // consumo do dia por cliente

    public function __construct()
    {
        $cfg = config('noc');
        if ($cfg['demo']) {
            $this->demo = new Demo;
        } else {
            if ($cfg['rb']['host']) {
                $this->rb = new MikrotikSsh($cfg['rb']);
            }
            if ($cfg['olt']['host']) {
                $this->olt = new HiosoOlt($cfg['olt']);
            }
        }
        [, $saved] = Store::getState('usage_today');
        $this->usage = $saved ?: ['day' => null, 'users' => []];
    }

    public function notify(string $level, string $source, string $message): void
    {
        Store::addEvent($level, $source, $message);
        Log::info("[{$level}] {$source}: {$message}");
        $a = config('noc.alerts');
        if ($a['telegram_token'] && $a['telegram_chat_id'] && $level !== 'info') {
            $icon = ['critico' => '🔴', 'aviso' => '🟠', 'ok' => '🟢'][$level] ?? '';
            try {
                Http::timeout(10)->asForm()->post("https://api.telegram.org/bot{$a['telegram_token']}/sendMessage", [
                    'chat_id' => $a['telegram_chat_id'],
                    'text' => "{$icon} ".config('noc.client_name')." · {$source}\n{$message}",
                ]);
            } catch (Throwable $e) {
                Log::warning('Falha ao enviar alerta no Telegram: '.$e->getMessage());
            }
        }
    }

    /** Liga/desliga um alerta, avisando só na mudança. */
    private function flag(string $key, bool $active, string $level, string $source, string $on, string $off): void
    {
        $was = $this->flags[$key]['active'] ?? false;
        if ($active && ! $was) {
            $this->notify($level, $source, $on);
        } elseif (! $active && $was) {
            $this->notify('ok', $source, $off);
        }
        $this->flags[$key] = ['active' => $active, 'level' => $level, 'source' => $source, 'message' => $on];
    }

    private function failed(string $name, Throwable $e): void
    {
        $msg = $e->getMessage() ?: get_class($e);
        if (! isset($this->errors[$name])) {
            $this->notify('critico', $name, "Sem resposta na coleta: {$msg}");
        }
        $this->errors[$name] = $msg;
    }

    private function recovered(string $name): void
    {
        if (isset($this->errors[$name])) {
            $this->notify('ok', $name, 'Coleta normalizada');
            unset($this->errors[$name]);
        }
    }

    private function trackSessions(array $sessions, int $now): void
    {
        $names = array_column($sessions, 'user');
        if ($this->prevUsers !== null) {
            foreach (['desconectou' => array_diff($this->prevUsers, $names), 'conectou' => array_diff($names, $this->prevUsers)] as $verb => $list) {
                if (count($list) > 15) {
                    Store::addEvent('info', 'PPPoE', count($list)." clientes {$verb}");
                } else {
                    foreach ($list as $u) {
                        Store::addEvent('info', 'PPPoE', "{$u} {$verb}");
                    }
                }
            }
        }
        $count = count($sessions);
        if ($this->prevCount) {
            $drop = 100 * ($this->prevCount - $count) / $this->prevCount;
            $this->flag('pppoe_drop', $drop >= config('noc.alerts.pppoe_drop_pct'), 'critico', 'PPPoE',
                sprintf('Queda em massa: %d → %d sessões (%.0f%%)', $this->prevCount, $count, $drop),
                "Sessões voltando: {$count} online");
        }
        $this->prevUsers = $names;
        $this->prevCount = $count;

        // consumo do dia por cliente
        $day = (new \DateTime('@'.$now))->setTimezone(new \DateTimeZone(config('noc.timezone')))->format('Y-m-d');
        if ($this->usage['day'] !== $day) {
            $this->usage = ['day' => $day, 'users' => []];
        }
        foreach ($sessions as $s) {
            $u = $this->usage['users'][$s['user']] ?? [0, 0];
            $this->usage['users'][$s['user']] = [$u[0] + ($s['down_bytes'] ?? 0), $u[1] + ($s['up_bytes'] ?? 0)];
        }
        Store::setState('sessions', $sessions, $now);
        Store::setState('usage_today', $this->usage, $now);
    }

    private function trackOnus(array $onus, ?float $temp, int $now): array
    {
        $cfg = config('noc.olt');
        $sum = HiosoOlt::summary($onus, $cfg['weak_dbm']);
        $byId = array_column($onus, null, 'id');
        if ($this->prevOnus !== null) {
            $went = [];
            foreach ($byId as $id => $o) {
                $before = $this->prevOnus[$id] ?? null;
                if ($before && $before['online'] && ! $o['online']) {
                    $went[] = $id;
                }
                if ($o['online'] && $o['rx_dbm'] !== null && $o['rx_dbm'] < $cfg['weak_dbm']
                    && ! (($before['rx_dbm'] ?? 0) < $cfg['weak_dbm'])) {
                    Store::addEvent('aviso', $cfg['name'], sprintf('ONU %s%s com sinal fraco (%s dBm)', $id,
                        $o['name'] ? " ({$o['name']})" : '', number_format($o['rx_dbm'], 1, ',', '')));
                }
            }
            if ($went) {
                Store::addEvent('info', $cfg['name'], count($went) > 10
                    ? count($went).' ONUs ficaram offline'
                    : 'ONU offline: '.implode(', ', $went));
            }
        }
        // PON inteira sem ONU online = provável rompimento de fibra
        foreach ($sum['pons'] as $p) {
            $this->flag('pon_'.$p['pon'], $p['online'] === 0 && $p['offline'] > 0, 'critico', $cfg['name'],
                "PON {$p['pon']} sem nenhuma ONU online (possível rompimento de fibra)",
                "PON {$p['pon']} voltou: {$p['online']} ONUs online");
        }
        $this->prevOnus = $byId;
        Store::setState('onus', $onus, $now);

        return $sum + ['temp_c' => $temp];
    }

    public function tick(): void
    {
        $now = time();
        $interval = config('noc.poll_seconds');
        $samples = [];
        $rb = null;
        $sessions = null;
        $olt = null;
        $cfgOlt = config('noc.olt');

        if ($this->demo) {
            $d = $this->demo->poll($interval);
            $samples = $d['samples'];
            $rb = $d['rb'];
            $sessions = $d['sessions'];
            $ping = $d['ping'];
            $olt = ['up' => true, 'ping_ms' => $ping['ms'], 'loss_pct' => 0, 'telnet_ts' => $now]
                + $this->trackOnus($d['onus'], $d['temp_c'], $now);
        } else {
            if ($this->rb) {
                try {
                    $r = $this->rb->poll();
                    $samples += $r['samples'];
                    $rb = $r['info'];
                    $sessions = $r['sessions'];
                    $this->recovered('RB');
                } catch (Throwable $e) {
                    $this->failed('RB', $e);
                }
            }
            if ($this->olt) {
                $ping = HiosoOlt::ping($cfgOlt['host']);
                $samples['olt.ping_ms'] = $ping['ms'];
                $samples['olt.loss_pct'] = $ping['loss'];
                $samples['olt.up'] = $ping['loss'] < 100 ? 1 : 0;
                [, $prev] = Store::getState('olt');
                $olt = array_merge($prev ?: [], ['up' => $ping['loss'] < 100, 'ping_ms' => $ping['ms'], 'loss_pct' => $ping['loss']]);
                if ($now - $this->lastOlt >= $cfgOlt['poll_seconds']) {
                    $this->lastOlt = $now;
                    try {
                        $raw = $this->olt->fetch();
                        Store::setState('olt_raw', $this->olt->lastRaw, $now);
                        $p = HiosoOlt::parse($raw);
                        $olt = array_merge($olt, $this->trackOnus($p['onus'], $p['temp_c'], $now), ['telnet_ts' => $now]);
                        $this->recovered('OLT');
                    } catch (Throwable $e) {
                        Store::setState('olt_raw', $this->olt->lastRaw, $now);
                        $this->failed('OLT', $e);
                    }
                }
                if (isset($olt['onu_online'])) {
                    $samples['olt.onu_online'] = $olt['onu_online'];
                    $samples['olt.temp_c'] = $olt['temp_c'] ?? null;
                }
            }
        }

        if ($rb) {
            $wan = 'Link '.$rb['wan_interface'];
            $this->flag('wan_down', ! $rb['wan_up'], 'critico', $wan, 'Porta do link CAIU (sem link)', 'Porta do link voltou');
            $cap = config('noc.rb.wan_capacity_mbps') * 1e6;
            $pct = $cap ? 100 * ($samples['wan.rx_bps'] ?? 0) / $cap : 0;
            $lim = config('noc.alerts.wan_usage_pct');
            $this->flag('wan_full', $pct >= $lim, 'aviso', $wan, "Link acima de {$lim}% da capacidade", 'Consumo do link normalizado');
            Store::setState('rb', $rb, $now);
        }
        if ($olt) {
            $this->flag('olt_down', ! $olt['up'], 'critico', $cfgOlt['name'], 'OLT não responde ao ping', 'OLT respondendo novamente');
            Store::setState('olt', $olt, $now);
        }
        if ($sessions !== null) {
            $this->trackSessions($sessions, $now);
        }
        Store::writeSamples($now, $samples);

        $active = array_values(array_filter($this->flags, fn ($f) => $f['active']));
        foreach ($this->errors as $name => $msg) {
            $active[] = ['level' => 'critico', 'source' => $name, 'message' => "Sem resposta na coleta: {$msg}"];
        }
        Store::setState('alerts', $active, $now);
    }

    public function run(): never
    {
        // Na primeira vez em coleta real, apaga tudo o que veio antes (dados simulados).
        // Usa uma marca própria para valer também em instalações que já rodaram versões antigas.
        [, $realDesde] = Store::getState('dados_reais_desde');
        if (! $this->demo && ! $realDesde) {
            \Illuminate\Support\Facades\DB::table('noc_samples')->delete();
            \Illuminate\Support\Facades\DB::table('noc_events')->delete();
            \Illuminate\Support\Facades\DB::table('noc_state')->delete();
            Store::setState('dados_reais_desde', time());
            Store::addEvent('ok', 'Sistema', 'Coleta real iniciada (histórico anterior apagado)');
        }
        if ($this->demo) {
            \Illuminate\Support\Facades\DB::table('noc_state')->where('name', 'dados_reais_desde')->delete();
        }
        if ($this->demo && ! Store::latest(['wan.rx_bps'], 3600)['wan.rx_bps']) {
            $this->demo->backfill();
            Store::addEvent('ok', 'Sistema', 'Painel iniciado em modo demonstração');
        }
        $lastPrune = 0;
        while (true) {
            $start = microtime(true);
            try {
                $this->tick();
            } catch (Throwable $e) {
                Log::error('Erro no ciclo de coleta: '.$e->getMessage());
            }
            if ($start - $lastPrune > 3600) {
                Store::prune(config('noc.retention_days'));
                $lastPrune = $start;
            }
            $sleep = config('noc.poll_seconds') - (microtime(true) - $start);
            usleep((int) max(1, $sleep) * 1_000_000);
        }
    }
}
