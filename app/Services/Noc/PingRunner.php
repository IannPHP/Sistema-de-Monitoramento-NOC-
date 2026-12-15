<?php

namespace App\Services\Noc;

/**
 * Equipamento monitorado só por ping: responde ou não, latência e perda.
 */
class PingRunner extends Runner
{
    private int $down = 0;

    public function tick(int $now): void
    {
        $p = HiosoOlt::ping($this->device->host);
        $up = $p['loss'] < 100;
        // 2 coletas seguidas sem resposta antes de avisar
        $this->down = $up ? 0 : $this->down + 1;
        $isLink = (bool) $this->device->opt('is_link', false);
        $this->flag('ping_down', $this->down >= 2, 'critico', 'Não responde ao ping', 'Voltou a responder ao ping',
            $isLink ? 'link' : 'equipamento', ['Endereço' => $this->device->host]);
        Store::setState($this->key('ping'), ['up' => $up, 'ms' => $p['ms'], 'loss_pct' => $p['loss']], $now);
        $this->write($now, ['ping.up' => $up ? 1 : 0, 'ping.ms' => $p['ms'], 'ping.loss_pct' => $p['loss']]);
    }
}
