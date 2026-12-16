<?php

namespace App\Services\Noc;

use App\Models\Device;

/**
 * Coleta de uma RB MikroTik: link, PPPoE, CPU e memória.
 */
class MikrotikRunner extends Runner
{
    private MikrotikSsh $ssh;

    private ?array $prevUsers = null;

    private ?int $prevCount = null;

    /** sessões antes de uma queda em massa ainda ativa */
    private ?array $dropBase = null;

    private array $usage;

    public function __construct(Device $device, Monitor $monitor)
    {
        parent::__construct($device, $monitor);
        $this->ssh = new MikrotikSsh($device->mikrotikConfig());
        [, $saved] = Store::getState($this->key('usage_today'));
        $this->usage = $saved ?: ['day' => null, 'users' => []];
    }

    protected function failRule(): string
    {
        return 'rb_sem_resposta';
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
        $cap = $cfg['wan_capacity_mbps'] * 1e6;
        $pct = $cap ? 100 * ($samples['wan.rx_bps'] ?? 0) / $cap : 0;
        $lim = config('noc.alerts.wan_usage_pct');
        $this->flag('wan_full', $pct >= $lim, 'link_cheio', "Link acima de {$lim}% da capacidade", 'Consumo do link normalizado', 'link_cheio');

        $this->sessions($r['sessions'], $now);
        $this->usage($r, $now);
        Store::setState($this->key('rb'), $info, $now);
        $this->write($now, $samples);
    }

    private function sessions(array $sessions, int $now): void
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
        // Queda em massa: compara com a coleta anterior. O alerta fica ativo até voltarem
        // 80% das sessões de antes da queda (ou até 2 horas), para não avisar "voltou" à toa.
        if ($this->dropBase === null && $this->prevCount) {
            $drop = 100 * ($this->prevCount - $count) / $this->prevCount;
            if ($this->prevCount >= 3 && $drop >= config('noc.alerts.pppoe_drop_pct')) {
                $this->dropBase = ['count' => $this->prevCount, 'ts' => $now];
                $this->flag('pppoe_drop', true, 'pppoe_queda',
                    sprintf('Queda em massa de PPPoE: %d → %d sessões (%.0f%%)', $this->prevCount, $count, $drop), '', 'pppoe',
                    ['Antes' => "{$this->prevCount} sessões", 'Agora' => "{$count} sessões", 'Queda' => sprintf('%.0f%%', $drop)]);
            }
        } elseif ($this->dropBase !== null && ($count >= 0.8 * $this->dropBase['count'] || $now - $this->dropBase['ts'] > 7200)) {
            $this->flag('pppoe_drop', false, 'pppoe_queda', '', "Sessões PPPoE voltaram: {$count} online (antes da queda: {$this->dropBase['count']})", 'pppoe',
                ['Antes da queda' => "{$this->dropBase['count']} sessões", 'Agora' => "{$count} sessões"]);
            $this->dropBase = null;
        }
        $this->prevCount = $count;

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
        Store::addUsage($this->device->id, Store::localDay($now), $rows);
    }

    public function close(): void
    {
        $this->ssh->reset();
    }
}
