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

    private array $usage;

    public function __construct(Device $device, Monitor $monitor)
    {
        parent::__construct($device, $monitor);
        $this->ssh = new MikrotikSsh($device->mikrotikConfig());
        [, $saved] = Store::getState($this->key('usage_today'));
        $this->usage = $saved ?: ['day' => null, 'users' => []];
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
        $info = $r['info'];
        $samples = $r['samples'];

        $this->flag('wan_down', ! $info['wan_up'], 'critico', "Porta do link ({$cfg['wan_interface']}) CAIU", "Porta do link ({$cfg['wan_interface']}) voltou");
        $cap = $cfg['wan_capacity_mbps'] * 1e6;
        $pct = $cap ? 100 * ($samples['wan.rx_bps'] ?? 0) / $cap : 0;
        $lim = config('noc.alerts.wan_usage_pct');
        $this->flag('wan_full', $pct >= $lim, 'aviso', "Link acima de {$lim}% da capacidade", 'Consumo do link normalizado');

        $this->sessions($r['sessions'], $now);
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
        if ($this->prevCount) {
            $drop = 100 * ($this->prevCount - $count) / $this->prevCount;
            $this->flag('pppoe_drop', $drop >= config('noc.alerts.pppoe_drop_pct'), 'critico',
                sprintf('Queda em massa de PPPoE: %d → %d sessões (%.0f%%)', $this->prevCount, $count, $drop),
                "Sessões PPPoE voltando: {$count} online");
        }
        $this->prevUsers = $names;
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
}
