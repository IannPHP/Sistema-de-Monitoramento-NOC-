<?php

namespace App\Services\Noc;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;
use RuntimeException;

/**
 * Coleta da MikroTik (RB) por SSH.
 *
 * Roda um script RouterOS que imprime uma linha por item, separada por "|":
 *   RES|cpu|mem livre|mem total|uptime|placa|versão
 *   ID|identidade
 *   IF|nome|rx-byte|tx-byte|running|id
 *   PPP|usuário|ip|mac|uptime|serviço
 *   PING|alvo|tempo|status        (uma linha por resposta do ping feito pela própria RB)
 *   PINGN|alvo|enviados|recebidos (RouterOS sem "as-value" no ping: só a contagem)
 *   PINGE|alvo                    (a RB recusou o ping: falta a permissão "test" no grupo)
 *   PPPC|n|status|uptime|ip       (link que é PPPoE client; n = 0 link principal, 1.. links extras)
 *   LINK|status|velocidade        (sempre a última linha)
 * Funciona em RouterOS v6 e v7 com um usuário do grupo "read" (o ping precisa também de "test").
 */
class MikrotikSsh
{
    protected ?SSH2 $ssh = null;

    /** contadores da coleta anterior: nome da interface => [rx, tx, id] */
    private array $prev = [];

    private ?float $prevTs = null;

    /** bytes das filas simples na coleta anterior: alvo => [up, down] */
    private array $prevQ = [];

    public function __construct(private array $cfg) {}

    public function script(): string
    {
        $wan = '[/interface ethernet find name='.self::quoteName((string) $this->cfg['wan_interface']).']';

        return implode(';', [
            ':put ("RES|".[/system resource get cpu-load]."|".[/system resource get free-memory]."|".[/system resource get total-memory]."|".[/system resource get uptime]."|".[/system resource get board-name]."|".[/system resource get version])',
            ':put ("ID|".[/system identity get name])',
            // sensores (temperatura, voltagem): só leitura; modelo sem sensor não imprime nada
            ':do {:foreach h in=[/system health find] do={:put ("HL|".[/system health get $h name]."|".[/system health get $h value])}} on-error={}',
            ':foreach i in=[/interface find] do={:put ("IF|".[/interface get $i name]."|".[/interface get $i rx-byte]."|".[/interface get $i tx-byte]."|".[/interface get $i running]."|".$i)}',
            ':foreach i in=[/ppp active find] do={:put ("PPP|".[/ppp active get $i name]."|".[/ppp active get $i address]."|".[/ppp active get $i caller-id]."|".[/ppp active get $i uptime]."|".[/ppp active get $i service])}',
            ...$this->pingLines(),
            // filas simples (só leitura): consumo por IP dos equipamentos da rede
            ...(! empty($this->cfg['equip_list']) ? [':foreach q in=[/queue simple find] do={:put ("Q|".[/queue simple get $q target]."|".[/queue simple get $q bytes]."|".[/queue simple get $q disabled])}'] : []),
            ...$this->pppoeClientLines(),
            ':do {:local m [/interface ethernet monitor '.$wan.' once as-value]; :put ("LINK|".($m->"status")."|".($m->"rate"))} on-error={:put "LINK||"}',
        ]);
    }

    /** Links que são PPPoE client: status, tempo conectado e IP (interface que não é PPPoE client não imprime nada). */
    private function pppoeClientLines(): array
    {
        $names = array_merge([(string) $this->cfg['wan_interface']], array_column($this->cfg['link_list'] ?? [], 1));
        $out = [];
        foreach ($names as $n => $name) {
            // só imprime se a interface for mesmo um PPPoE client (senão o link principal ethernet aparecia como "PPPoE desconectado")
            $out[] = ':do {:local id [/interface pppoe-client find name='.self::quoteName($name).']; :if ([:len $id] > 0) do={'
                .':local m [/interface pppoe-client monitor $id once as-value]; '
                .':put ("PPPC|'.$n.'|".($m->"status")."|".($m->"uptime")."|".($m->"local-address"))}} on-error={}';
        }

        return $out;
    }

    /**
     * Ping feito pela própria RB para cada alvo. Só lê (o ping não muda nada na RB).
     * Intervalo de 150 ms e no máximo 40 pings por coleta somando os destinos
     * (6 destinos = 6 pings cada, uns 6 segundos no total).
     */
    /** Pings que saem pela interface de cada link (resultado com a chave L0, L1...). */
    public const LINK_PING_COUNT = 4;

    private function pingLines(): array
    {
        $out = [];
        foreach ($this->cfg['link_ping'] ?? [] as [$key, $iface, $t]) {
            $t = self::safeTarget($t);
            $via = 'interface='.self::quoteName($iface);
            $out[] = ':do {:foreach p in=[/ping '.$t.' '.$via.' count='.self::LINK_PING_COUNT.' interval=150ms as-value] do={:put ("PING|'.$key.'|".($p->"time")."|".($p->"status"))}}'
                .' on-error={:put "PINGE|'.$key.'"}';
        }
        foreach ([[$this->pingAll(), $this->pingCount()], [$this->equipTargets(), self::EQUIP_COUNT]] as [$targets, $n]) {
            foreach ($targets as $t) {
                $out[] = $this->pingLine($t, $n);
            }
        }

        return $out;
    }

    /** Pings por coleta para cada equipamento da rede (rede local responde rápido). */
    public const EQUIP_COUNT = 2;

    /** IPs dos equipamentos da rede (os que já estão nos destinos de ping não repetem). */
    public function equipTargets(): array
    {
        // faixa (10.11.12.0/24) não é pingada: só mostra o consumo da fila
        $ips = array_filter(array_column($this->cfg['equip_list'] ?? [], 1), fn ($t) => ! str_contains($t, '/'));

        return array_values(array_diff(array_unique($ips), $this->pingAll()));
    }

    private function pingLine(string $t, int $n): string
    {
        $t = self::safeTarget($t);

        return ':do {:foreach p in=[/ping '.$t.' count='.$n.' interval=150ms as-value] do={:put ("PING|'.$t.'|".($p->"time")."|".($p->"status"))}}'
            .' on-error={:do {:local r [/ping '.$t.' count='.$n.' interval=150ms]; :put ("PINGN|'.$t.'|'.$n.'|".$r)} on-error={:put "PINGE|'.$t.'"}}';
    }

    /** Destinos do ping + o IP de gerência da OLT (a RB alcança a OLT; o servidor do painel não). */
    public function pingAll(): array
    {
        $all = $this->cfg['ping_targets'] ?? [];
        if (! empty($this->cfg['olt_ping_ip'])) {
            $all[] = $this->cfg['olt_ping_ip'];
        }

        return array_values(array_unique($all));
    }

    public function pingCount(): int
    {
        $n = max(1, count($this->pingAll()));

        return max(3, min(20, (int) ($this->cfg['ping_count'] ?? 10), intdiv(40, $n)));
    }

    /** Nome de interface ou destino no nome da métrica (ether6 → ether6, 8.8.8.8 → 8_8_8_8). */
    public static function isPppoeDynamic(string $name): bool
    {
        return (bool) preg_match('/^<pppoe-.+>$/', $name);
    }

    public static function metricKey(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9]/', '_', $name);
    }

    /** Equipamento da rede: IP/nome (pingado) ou faixa IPv4 em CIDR (só consumo, ex.: 10.11.12.0/24). */
    public static function safeEquipTarget(string $t): string
    {
        $t = trim($t);
        if (preg_match('#^\d{1,3}(\.\d{1,3}){3}/\d{1,2}$#', $t)) {
            return $t;
        }

        return self::safeTarget($t);
    }

    /** IPv4 ou nome de host simples (nada que vire comando no RouterOS). */
    public static function safeTarget(string $t): string
    {
        $t = trim($t);
        if (! preg_match('/^(\d{1,3}(\.\d{1,3}){3}|[A-Za-z0-9]([A-Za-z0-9\-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9\-]*[A-Za-z0-9])?)+)$/', $t)) {
            throw new RuntimeException("Alvo de ping inválido: {$t}");
        }

        return $t;
    }

    /**
     * Tempo do ping do RouterOS em ms: "12ms345us", "1s20ms", "345us" ou "00:00:00.012345".
     */
    public static function pingMs(string $s): ?float
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^(\d+):(\d+):(\d+(?:\.\d+)?)$/', $s, $m)) {
            return ($m[1] * 3600 + $m[2] * 60 + (float) $m[3]) * 1000;
        }
        if (! preg_match_all('/(\d+(?:\.\d+)?)(ms|us|s)/', $s, $m, PREG_SET_ORDER)) {
            return is_numeric($s) ? (float) $s : null;
        }
        $ms = 0.0;
        foreach ($m as [, $n, $u]) {
            $ms += (float) $n * ['s' => 1000, 'ms' => 1, 'us' => 0.001][$u];
        }

        return $ms;
    }

    /**
     * Junta as linhas de ping em perda (%) e latência média (ms) por alvo.
     *
     * @return array<string, array{sent: int, received: int, loss: ?float, rtt: ?float, error: ?string}>
     */
    public static function pingResults(array $lines, array $targets, int $count): array
    {
        $out = [];
        foreach ($targets as $t) {
            $l = $lines[$t] ?? null;
            if (! $l) {
                $out[$t] = ['sent' => 0, 'received' => 0, 'loss' => null, 'rtt' => null, 'error' => 'sem resposta do ping'];
            } elseif ($l['error']) {
                $out[$t] = ['sent' => 0, 'received' => 0, 'loss' => null, 'rtt' => null,
                    'error' => 'a RB não conseguiu pingar (falta a permissão "test" no grupo do usuário ou a RB não achou o nome no DNS)'];
            } elseif ($l['times'] !== null) {
                $ok = array_values(array_filter($l['times'], fn ($x) => $x !== null));
                $recv = min($count, count($ok));
                $out[$t] = ['sent' => $count, 'received' => $recv, 'loss' => round(100 * ($count - $recv) / $count, 1),
                    'rtt' => $ok ? round(array_sum($ok) / count($ok), 2) : null, 'error' => null];
            } else {
                $recv = max(0, min($l['sent'], $l['received']));
                $out[$t] = ['sent' => $l['sent'], 'received' => $recv,
                    'loss' => $l['sent'] ? round(100 * ($l['sent'] - $recv) / $l['sent'], 1) : null, 'rtt' => null, 'error' => null];
            }
        }

        return $out;
    }

    /** Nome de interface entre aspas para o script RouterOS (aceita espaço e "|", ex.: "ether1 | LINK WEB"). */
    public static function quoteName(string $name): string
    {
        if ($name === '' || preg_match('/["\\\\$`;\x00-\x1f]/', $name)) {
            throw new RuntimeException("Nome de interface inválido: {$name}");
        }

        return '"'.$name.'"';
    }

    protected function connect(): void
    {
        $ssh = new SSH2($this->cfg['host'], $this->cfg['port'], 10);
        $cred = ! empty($this->cfg['key_file'])
            ? PublicKeyLoader::load(file_get_contents($this->cfg['key_file']))
            : $this->cfg['password'];
        if (! $ssh->login($this->cfg['user'], $cred)) {
            throw new RuntimeException('Login SSH na RB recusado (usuário ou senha)');
        }
        // equipamento desligado faz o ping esperar: mais tempo quando há muitos equipamentos
        $ssh->setTimeout(30 + 2 * count($this->equipTargets()) + 2 * count($this->cfg['link_ping'] ?? []));
        $this->ssh = $ssh;
    }

    /** Executa o script e devolve a saída bruta (usado também pelo comando de teste). */
    public function raw(): string
    {
        // Se a conexão ficar presa (ex.: a RB demorou e o canal SSH não fechou), o phpseclib
        // recusa o próximo comando ("Please close the channel..."). Por isso, em qualquer
        // falha a conexão é descartada e a coleta tenta de novo uma vez, com conexão nova.
        for ($try = 1; ; $try++) {
            try {
                if (! $this->ssh || ! $this->ssh->isConnected()) {
                    $this->connect();
                }
                $out = $this->ssh->exec($this->script());
                $timedOut = $this->ssh->isTimeout();
                if ($timedOut) {
                    $this->reset();   // canal ficou aberto: não reaproveitar
                }
                if (is_string($out) && str_contains($out, 'LINK|')) {
                    return $out;      // chegou até a última linha do script
                }
                throw new RuntimeException($timedOut
                    ? 'A RB demorou mais de 30 segundos para responder'
                    : 'A RB não respondeu ao comando SSH');
            } catch (\Throwable $e) {
                $this->reset();
                $loginRecusado = str_contains($e->getMessage(), 'recusado');
                if ($try >= 2 || $loginRecusado) {
                    throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e);
                }
            }
        }
    }

    /** Fecha e descarta a conexão SSH (a próxima coleta abre outra). */
    public function reset(): void
    {
        try {
            $this->ssh?->disconnect();
        } catch (\Throwable) {
        }
        $this->ssh = null;
    }

    /** Primeiro sensor que existir na RB (os nomes mudam de modelo para modelo). */
    private static function firstHealth(array $h, array $names): ?float
    {
        foreach ($names as $n) {
            if (isset($h[$n])) {
                return $h[$n];
            }
        }

        return null;
    }

    public static function parse(string $raw): array
    {
        $res = [];
        $ident = null;
        $ifaces = [];
        $ppp = [];
        $link = [];
        $ping = [];
        $queues = [];
        $health = [];
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            $p = explode('|', trim($line));
            switch ($p[0]) {
                case 'RES':
                    $res = ['cpu' => (int) ($p[1] ?? 0), 'free' => (int) ($p[2] ?? 0), 'total' => (int) ($p[3] ?? 0),
                        'uptime' => $p[4] ?? null, 'board' => $p[5] ?? null, 'version' => $p[6] ?? null];
                    break;
                case 'HL':
                    if (($p[1] ?? '') !== '' && is_numeric($p[2] ?? null)) {
                        $health[$p[1]] = (float) $p[2];
                    }
                    break;
                case 'ID':
                    $ident = implode('|', array_slice($p, 1)) ?: null;
                    break;
                case 'IF':
                    // o nome pode ter "|" (ex.: "ether1 | LINK WEB"): os 4 campos do fim são fixos
                    if (($n = count($p)) >= 6) {
                        $ifaces[implode('|', array_slice($p, 1, $n - 5))] = ['rx' => (int) $p[$n - 4], 'tx' => (int) $p[$n - 3], 'running' => $p[$n - 2] === 'true', 'id' => $p[$n - 1]];
                    }
                    break;
                case 'PPP':
                    if (count($p) >= 5) {
                        $ppp[] = ['user' => $p[1], 'address' => $p[2], 'mac' => $p[3], 'uptime' => $p[4], 'service' => $p[5] ?? null];
                    }
                    break;
                case 'PING':
                    // resposta válida = tem tempo e não tem status (status = "timeout", "host unreachable"...)
                    $t = $p[1] ?? '';
                    $ping[$t] ??= ['times' => [], 'sent' => 0, 'received' => 0, 'error' => false];
                    $ms = self::pingMs($p[2] ?? '');
                    $ping[$t]['times'] ??= [];   // um PINGN antes deixou null
                    $ping[$t]['times'][] = ($p[3] ?? '') === '' ? $ms : null;
                    break;
                case 'PINGN':
                    $t = $p[1] ?? '';
                    if (! isset($ping[$t]['times']) || ! $ping[$t]['times']) {
                        $ping[$t] = ['times' => null, 'sent' => (int) ($p[2] ?? 0), 'received' => (int) ($p[3] ?? 0), 'error' => false];
                    }
                    break;
                case 'PINGE':
                    $t = $p[1] ?? '';
                    if (! isset($ping[$t])) {
                        $ping[$t] = ['times' => null, 'sent' => 0, 'received' => 0, 'error' => true];
                    }
                    break;
                case 'Q':
                    // Q|alvo(s)|up/down|disabled ; o alvo pode ter vários IPs separados por vírgula
                    if (count($p) >= 4 && ($p[3] ?? '') !== 'true' && preg_match('#^(\d+)/(\d+)$#', $p[2], $b)) {
                        foreach (explode(',', $p[1]) as $t) {
                            $t = trim($t);
                            $queues[$t] ??= ['up' => (int) $b[1], 'down' => (int) $b[2]];
                            if (str_ends_with($t, '/32')) {
                                $queues[substr($t, 0, -3)] ??= $queues[$t];
                            }
                        }
                    }
                    break;
                case 'PPPC':
                    if (($p[2] ?? '') === '') {
                        break;   // sem status: não é PPPoE client
                    }
                    $pppc[(int) $p[1]] = ['status' => $p[2] ?? null, 'uptime_s' => self::uptime($p[3] ?? null), 'address' => ($p[4] ?? '') ?: null];
                    break;
                case 'LINK':
                    $link = ['status' => $p[1] ?? null, 'rate' => $p[2] ?? null];
                    break;
            }
        }

        $pppc ??= [];

        return compact('res', 'ident', 'ifaces', 'ppp', 'link', 'ping', 'queues', 'pppc', 'health');
    }

    public static function uptime(?string $s): ?int
    {
        if (! $s) {
            return null;
        }
        $total = 0;
        preg_match_all('/(\d+)([wdhms])/', $s, $m, PREG_SET_ORDER);
        foreach ($m as [$_, $n, $u]) {
            $total += (int) $n * ['w' => 604800, 'd' => 86400, 'h' => 3600, 'm' => 60, 's' => 1][$u];
        }
        if (preg_match('/(\d+):(\d+):(\d+)$/', $s, $hms)) {
            $total += $hms[1] * 3600 + $hms[2] * 60 + $hms[3];
        }

        return $total;
    }

    /**
     * Uma coleta completa.
     *
     * @return array{samples: array, info: array, sessions: array}
     */
    public function poll(): array
    {
        $now = microtime(true);
        $d = self::parse($this->raw());
        $dt = $this->prevTs ? $now - $this->prevTs : 0;

        $rates = function (string $name) use ($d, $dt) {
            $cur = $d['ifaces'][$name] ?? null;
            $old = $this->prev[$name] ?? null;
            if (! $cur || ! $old || $cur['id'] !== $old['id'] || $dt <= 0) {
                return [null, null, null, null];
            }
            $drx = $cur['rx'] - $old['rx'];
            $dtx = $cur['tx'] - $old['tx'];
            if ($drx < 0 || $dtx < 0) {   // contador zerou
                return [null, null, null, null];
            }

            return [$drx / $dt * 8, $dtx / $dt * 8, $drx, $dtx];
        };

        $wanName = $this->cfg['wan_interface'];
        $wan = $d['ifaces'][$wanName] ?? null;
        [$rx, $tx, $rxb, $txb] = $rates($wanName);
        $samples = [
            'wan.up' => $wan && $wan['running'] ? 1 : 0,
            'wan.rx_bps' => $rx, 'wan.tx_bps' => $tx,
            'wan.rx_bytes' => $rxb, 'wan.tx_bytes' => $txb,
        ];
        // portas da RB ligadas na OLT (uma por PON): cada uma e a soma de todas, como uma LAG
        $oltPorts = [];
        foreach ($this->cfg['olt_ports'] ?? [] as [$label, $iface]) {
            [$orx, $otx] = $rates($iface);
            // visto da RB: o que sai pela porta da OLT é o download dos clientes
            $k = self::metricKey($iface);
            $samples["oltport.{$k}.down_bps"] = $otx;
            $samples["oltport.{$k}.up_bps"] = $orx;
            $oltPorts[] = ['label' => $label, 'interface' => $iface, 'down_bps' => $otx, 'up_bps' => $orx,
                'running' => $d['ifaces'][$iface]['running'] ?? null];
        }
        if ($oltPorts) {
            $down = array_filter(array_column($oltPorts, 'down_bps'), fn ($x) => $x !== null);
            $up = array_filter(array_column($oltPorts, 'up_bps'), fn ($x) => $x !== null);
            $samples['oltport.down_bps'] = $down ? array_sum($down) : null;
            $samples['oltport.up_bps'] = $up ? array_sum($up) : null;
        }
        // portas da RB acompanhadas no quadro "Equipamentos da rede" (status e tráfego)
        $ports = [];
        foreach ($this->cfg['port_list'] ?? [] as [$label, $iface]) {
            [$prx, $ptx] = $rates($iface);
            $k = self::metricKey($iface);
            $samples["port.{$k}.rx_bps"] = $prx;
            $samples["port.{$k}.tx_bps"] = $ptx;
            $ports[] = ['label' => $label, 'interface' => $iface, 'key' => $k,
                'running' => isset($d['ifaces'][$iface]) ? $d['ifaces'][$iface]['running'] : null, 'rx_bps' => $prx, 'tx_bps' => $ptx];
        }
        // links extras (backup, LAN, SFP...): entrada = rx da interface, saída = tx
        $links = [];
        foreach ($this->cfg['link_list'] ?? [] as $n => [$label, $iface]) {
            [$lrx, $ltx, $lrxb, $ltxb] = $rates($iface);
            $k = self::metricKey($iface);
            $samples["xlink.{$k}.rx_bps"] = $lrx;
            $samples["xlink.{$k}.tx_bps"] = $ltx;
            // <pppoe-login> é a interface dinâmica de um cliente do PPPoE server: some quando a sessão cai
            $running = isset($d['ifaces'][$iface]) ? $d['ifaces'][$iface]['running'] : (self::isPppoeDynamic($iface) ? false : null);
            $links[] = ['label' => $label, 'interface' => $iface, 'key' => $k, 'running' => $running, 'rx_bps' => $lrx, 'tx_bps' => $ltx,
                'rx_bytes' => $lrxb, 'tx_bytes' => $ltxb, 'pppoe' => $d['pppc'][$n + 1] ?? null];
        }
        $res = $d['res'];
        $samples['rb.cpu'] = $res['cpu'] ?? null;
        $samples['rb.mem_pct'] = ! empty($res['total']) ? 100 * ($res['total'] - $res['free']) / $res['total'] : null;
        $samples['pppoe.count'] = count($d['ppp']);

        $sessions = [];
        foreach ($d['ppp'] as $a) {
            // interface pppoe-in na RB: tx = download do cliente, rx = upload
            [$prx, $ptx, $prxb, $ptxb] = $rates("<pppoe-{$a['user']}>");
            $sessions[] = [
                'user' => $a['user'], 'address' => $a['address'], 'mac' => $a['mac'],
                'uptime_s' => self::uptime($a['uptime']), 'service' => $a['service'],
                'down_bps' => $ptx, 'up_bps' => $prx, 'down_bytes' => $ptxb, 'up_bytes' => $prxb,
            ];
        }

        $this->prev = $d['ifaces'];
        $this->prevTs = $now;
        $all = self::pingResults($d['ping'], $this->pingAll(), $this->pingCount());
        $ping = array_intersect_key($all, array_flip($this->cfg['ping_targets'] ?? []));
        $oltPing = ! empty($this->cfg['olt_ping_ip']) ? ($all[$this->cfg['olt_ping_ip']] ?? null) : null;
        $all += self::pingResults($d['ping'], $this->equipTargets(), self::EQUIP_COUNT);
        // ping pela interface de cada link: por chave L0 (principal), L1.. (extras)
        $linkPing = [];
        $lp = self::pingResults($d['ping'], array_column($this->cfg['link_ping'] ?? [], 0), self::LINK_PING_COUNT);
        foreach ($this->cfg['link_ping'] ?? [] as [$key, $iface, $t]) {
            $linkPing[$key] = ['interface' => $iface, 'target' => $t] + $lp[$key];
        }
        $equip = [];
        foreach ($this->cfg['equip_list'] ?? [] as [$label, $ip]) {
            $range = str_contains($ip, '/');
            $e = ['label' => $label, 'target' => $ip, 'range' => $range] + ($range
                ? ['sent' => 0, 'received' => 0, 'loss' => null, 'rtt' => null, 'error' => null]
                : ($all[$ip] ?? ['sent' => 0, 'received' => 0, 'loss' => null, 'rtt' => null, 'error' => 'sem resposta do ping']));
            // consumo pela fila simples do IP (visto do equipamento: "down" da fila = download dele)
            $q = $d['queues'][$ip] ?? null;
            $o = $this->prevQ[$ip] ?? null;
            $e['queue'] = $q !== null;
            $e['down_bps'] = $e['up_bps'] = $e['down_bytes'] = $e['up_bytes'] = null;
            if ($q && $o && $dt > 0 && $q['down'] >= $o['down'] && $q['up'] >= $o['up']) {
                $e['down_bytes'] = $q['down'] - $o['down'];
                $e['up_bytes'] = $q['up'] - $o['up'];
                $e['down_bps'] = $e['down_bytes'] * 8 / $dt;
                $e['up_bps'] = $e['up_bytes'] * 8 / $dt;
            }
            $equip[] = $e;
        }
        $this->prevQ = $d['queues'];

        $info = [
            'identity' => $d['ident'], 'board' => $res['board'] ?? null, 'version' => $res['version'] ?? null,
            'uptime_s' => self::uptime($res['uptime'] ?? null), 'cpu' => $samples['rb.cpu'], 'mem_pct' => $samples['rb.mem_pct'],
            'mem_free' => $res['free'] ?? null, 'mem_total' => $res['total'] ?? null,
            'temp_c' => self::firstHealth($d['health'] ?? [], ['temperature', 'cpu-temperature', 'board-temperature1', 'sfp-temperature']),
            'voltage' => self::firstHealth($d['health'] ?? [], ['voltage', 'psu1-voltage']),
            'wan_interface' => $wanName, 'wan_up' => (bool) $samples['wan.up'],
            'link_rate' => $d['link']['rate'] ?? null, 'link_status' => $d['link']['status'] ?? null,
            'wan_pppoe' => $d['pppc'][0] ?? null,
            'olt_ports' => $oltPorts,
            // nomes das interfaces físicas (sugestões no cadastro das portas)
            'interfaces' => array_slice(array_values(array_filter(array_keys($d['ifaces']), fn ($n) => ! str_starts_with($n, '<'))), 0, 80),
        ];

        return ['samples' => $samples, 'info' => $info, 'sessions' => $sessions, 'dt' => $dt, 'ping' => $ping, 'olt_ping' => $oltPing, 'equip' => $equip, 'ports' => $ports, 'links' => $links, 'link_ping' => $linkPing];
    }
}
