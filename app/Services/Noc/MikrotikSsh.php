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
 *   LINK|status|velocidade
 * Funciona em RouterOS v6 e v7 com um usuário do grupo "read".
 */
class MikrotikSsh
{
    protected ?SSH2 $ssh = null;

    /** contadores da coleta anterior: nome da interface => [rx, tx, id] */
    private array $prev = [];

    private ?float $prevTs = null;

    public function __construct(private array $cfg) {}

    public function script(): string
    {
        $wan = $this->safeName($this->cfg['wan_interface']);

        return implode(';', [
            ':put ("RES|".[/system resource get cpu-load]."|".[/system resource get free-memory]."|".[/system resource get total-memory]."|".[/system resource get uptime]."|".[/system resource get board-name]."|".[/system resource get version])',
            ':put ("ID|".[/system identity get name])',
            ':foreach i in=[/interface find] do={:put ("IF|".[/interface get $i name]."|".[/interface get $i rx-byte]."|".[/interface get $i tx-byte]."|".[/interface get $i running]."|".$i)}',
            ':foreach i in=[/ppp active find] do={:put ("PPP|".[/ppp active get $i name]."|".[/ppp active get $i address]."|".[/ppp active get $i caller-id]."|".[/ppp active get $i uptime]."|".[/ppp active get $i service])}',
            ':do {:local m [/interface ethernet monitor '.$wan.' once as-value]; :put ("LINK|".($m->"status")."|".($m->"rate"))} on-error={:put "LINK||"}',
        ]);
    }

    private function safeName(string $name): string
    {
        if (! preg_match('/^[A-Za-z0-9._\-]+$/', $name)) {
            throw new RuntimeException("Nome de interface inválido: {$name}");
        }

        return $name;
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
        $ssh->setTimeout(30);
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

    public static function parse(string $raw): array
    {
        $res = [];
        $ident = null;
        $ifaces = [];
        $ppp = [];
        $link = [];
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            $p = explode('|', trim($line));
            switch ($p[0]) {
                case 'RES':
                    $res = ['cpu' => (int) ($p[1] ?? 0), 'free' => (int) ($p[2] ?? 0), 'total' => (int) ($p[3] ?? 0),
                        'uptime' => $p[4] ?? null, 'board' => $p[5] ?? null, 'version' => $p[6] ?? null];
                    break;
                case 'ID':
                    $ident = $p[1] ?? null;
                    break;
                case 'IF':
                    if (count($p) >= 6) {
                        $ifaces[$p[1]] = ['rx' => (int) $p[2], 'tx' => (int) $p[3], 'running' => $p[4] === 'true', 'id' => $p[5]];
                    }
                    break;
                case 'PPP':
                    if (count($p) >= 5) {
                        $ppp[] = ['user' => $p[1], 'address' => $p[2], 'mac' => $p[3], 'uptime' => $p[4], 'service' => $p[5] ?? null];
                    }
                    break;
                case 'LINK':
                    $link = ['status' => $p[1] ?? null, 'rate' => $p[2] ?? null];
                    break;
            }
        }

        return compact('res', 'ident', 'ifaces', 'ppp', 'link');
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
        if (! empty($this->cfg['olt_interface'])) {
            [$orx, $otx] = $rates($this->cfg['olt_interface']);
            // visto da RB: o que sai pela porta da OLT é o download dos clientes
            $samples['oltport.down_bps'] = $otx;
            $samples['oltport.up_bps'] = $orx;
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

        $info = [
            'identity' => $d['ident'], 'board' => $res['board'] ?? null, 'version' => $res['version'] ?? null,
            'uptime_s' => self::uptime($res['uptime'] ?? null), 'cpu' => $samples['rb.cpu'], 'mem_pct' => $samples['rb.mem_pct'],
            'wan_interface' => $wanName, 'wan_up' => (bool) $samples['wan.up'],
            'link_rate' => $d['link']['rate'] ?? null, 'link_status' => $d['link']['status'] ?? null,
        ];

        return ['samples' => $samples, 'info' => $info, 'sessions' => $sessions, 'dt' => $dt];
    }
}
