<?php

namespace App\Services\Noc;

use App\Models\Device;

/**
 * Porta de outro equipamento (switch, roteador do POP...) lida por SNMP.
 */
class SnmpRunner extends Runner
{
    private SnmpPort $port;

    public function __construct(Device $device, Monitor $monitor)
    {
        parent::__construct($device, $monitor);
        $c = $device->snmpConfig();
        $this->port = new SnmpPort(new Snmp($c['host'], $c['port'], $c['community']), $c['interface']);
    }

    protected function failCategory(): string
    {
        return $this->device->snmpConfig()['is_link'] ? 'link' : 'equipamento';
    }

    public function tick(int $now): void
    {
        $c = $this->device->snmpConfig();
        try {
            $r = $this->port->poll();
        } catch (\Throwable $e) {
            $this->failed($e);

            return;
        }
        $this->recovered();
        $this->flag('port_down', ! $r['up'], 'critico', "Porta {$c['interface']} CAIU", "Porta {$c['interface']} voltou",
            $c['is_link'] ? 'link' : 'porta', ['Porta' => $c['interface'], 'Endereço' => $c['host']]);

        $cap = ($c['capacity_mbps'] ?: $r['speed_mbps']) * 1e6;
        Store::setState($this->key('port'), $r + ['interface' => $c['interface'], 'capacity_bps' => $cap ?: null], $now);
        $this->write($now, [
            'port.up' => $r['up'] ? 1 : 0,
            'port.rx_bps' => $r['rx_bps'], 'port.tx_bps' => $r['tx_bps'],
            'port.rx_bytes' => $r['rx_bytes'], 'port.tx_bytes' => $r['tx_bytes'],
        ]);
    }
}
