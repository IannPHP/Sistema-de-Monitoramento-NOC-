<?php

namespace App\Services\Noc;

use App\Models\Device;

/**
 * Coleta de uma OLT Hioso: ping a cada ciclo, ONUs por Telnet no intervalo da OLT.
 */
class HiosoRunner extends Runner
{
    private HiosoOlt $olt;

    private int $lastTelnet = 0;

    private ?array $prevOnus = null;

    public function __construct(Device $device, Monitor $monitor)
    {
        parent::__construct($device, $monitor);
        $this->olt = new HiosoOlt($device->hiosoConfig());
    }

    protected function failRule(): string
    {
        return 'olt_sem_resposta';
    }

    /** Último ping da RB até esta OLT (até 2 minutos), ou null se nenhuma RB pinga este IP. */
    private function rbPing(string $host): ?array
    {
        foreach (Device::where('type', 'mikrotik')->where('active', true)->get() as $rb) {
            if (($rb->opt('olt_ping_ip')) === $host) {
                [$ts, $info] = Store::getState($rb->key('rb'));
                $p = $info['olt_ping'] ?? null;
                if (! $ts || time() - $ts > 120 || ! $p || $p['error'] !== null) {
                    return ['ms' => null, 'loss' => null];
                }

                return ['ms' => $p['rtt'], 'loss' => $p['loss']];
            }
        }

        return null;
    }

    public function tick(int $now): void
    {
        $cfg = $this->device->hiosoConfig();
        // Se uma RB pinga esta OLT (IP de gerência no cadastro da RB), usa o ping da RB: o servidor
        // do painel fica fora da rede do provedor e não alcança o IP interno da OLT. O alarme fica com a RB.
        $viaRb = $this->rbPing($cfg['host']);
        $ping = $viaRb ?? HiosoOlt::ping($cfg['host']);
        $up = $ping['loss'] !== null && $ping['loss'] < 100;
        $samples = ['olt.ping_ms' => $ping['ms'], 'olt.loss_pct' => $ping['loss'], 'olt.up' => $up ? 1 : 0];
        [, $prev] = Store::getState($this->key('olt'));
        $state = array_merge($prev ?: [], ['up' => $up, 'ping_ms' => $ping['ms'], 'loss_pct' => $ping['loss'], 'ping_via' => $viaRb ? 'rb' : 'servidor']);
        if (! $viaRb) {
            $this->flag('olt_down', ! $up, 'olt_sem_ping', 'OLT não responde ao ping', 'OLT respondendo novamente', 'equipamento');
        } elseif (isset($this->flags['olt_down'])) {
            $this->flag('olt_down', false, 'olt_sem_ping', '', 'Ping da OLT agora é feito pela RB', 'equipamento');
        }

        if ($now - $this->lastTelnet >= $cfg['poll_seconds']) {
            $this->lastTelnet = $now;
            try {
                $raw = $this->olt->fetch();
                Store::setState($this->key('olt_raw'), $this->olt->lastRaw, $now);
                $p = HiosoOlt::parse($raw);
                $state = array_merge($state, $this->onus($p['onus'], $cfg), ['temp_c' => $p['temp_c'], 'telnet_ts' => $now]);
                $this->recovered();
            } catch (\Throwable $e) {
                Store::setState($this->key('olt_raw'), $this->olt->lastRaw, $now);
                $this->failed($e);
            }
        }
        if (isset($state['onu_online'])) {
            $samples['olt.onu_online'] = $state['onu_online'];
            $samples['olt.temp_c'] = $state['temp_c'] ?? null;
        }
        Store::setState($this->key('olt'), $state, $now);
        $this->write($now, $samples);
    }

    private function onus(array $onus, array $cfg): array
    {
        $name = $this->device->name;
        $sum = HiosoOlt::summary($onus, $cfg['weak_dbm']);
        $byId = array_column($onus, null, 'id');
        if ($this->prevOnus !== null) {
            $went = [];
            foreach ($byId as $id => $o) {
                $before = $this->prevOnus[$id] ?? null;
                if ($before && $before['online'] && ! $o['online']) {
                    $went[] = $id;
                }
                if ($o['online'] && $o['rx_dbm'] !== null && $o['rx_dbm'] < $cfg['weak_dbm'] && ! (($before['rx_dbm'] ?? 0) < $cfg['weak_dbm'])) {
                    Store::addEvent('atencao', $name, sprintf('ONU %s%s com sinal fraco (%s dBm)', $id,
                        $o['name'] ? " ({$o['name']})" : '', number_format($o['rx_dbm'], 1, ',', '')));
                }
            }
            if ($went) {
                Store::addEvent('info', $name, count($went) > 10 ? count($went).' ONUs ficaram offline' : 'ONU offline: '.implode(', ', $went));
            }
        }
        foreach ($sum['pons'] as $p) {
            $this->flag('pon_'.$p['pon'], $p['online'] === 0 && $p['offline'] > 0, 'pon_sem_onu',
                "PON {$p['pon']} sem nenhuma ONU online (possível rompimento de fibra)",
                "PON {$p['pon']} voltou: {$p['online']} ONUs online");
        }
        $this->prevOnus = $byId;
        Store::setState($this->key('onus'), $onus);

        return $sum + ['weak_dbm' => $cfg['weak_dbm']];
    }
}
