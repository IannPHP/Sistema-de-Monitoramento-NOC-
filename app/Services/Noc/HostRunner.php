<?php

namespace App\Services\Noc;

use App\Models\Device;

/**
 * Host estilo Zabbix: roda cada verificação no seu intervalo, grava os valores e avisa quando
 * uma verificação falha (2 vezes seguidas) ou passa do limite.
 */
class HostRunner extends Runner
{
    private CheckRunner $exec;

    /** id da verificação => [última execução, falhas seguidas] */
    private array $runs = [];

    public function __construct(Device $device, Monitor $monitor)
    {
        parent::__construct($device, $monitor);
        $this->exec = new CheckRunner;
    }

    public function tick(int $now): void
    {
        $checks = $this->device->checks()->where('active', true)->get();
        [, $state] = Store::getState($this->key('checks'));
        $state = array_intersect_key($state ?: [], $checks->keyBy('id')->all());
        $samples = [];
        $ran = false;

        // host com "Alarmar" desligado: as falhas ficam só no registro de eventos
        $quiet = $this->device->opt('alarm', true) === false;
        foreach ($checks as $c) {
            [$last, $fails] = $this->runs[$c->id] ?? [0, 0];
            if ($now - $last < max(10, $c->interval_s)) {
                continue;
            }
            $ran = true;
            $r = $this->exec->run($c, $this->device);
            $fails = $r['ok'] ? 0 : $fails + 1;
            $this->runs[$c->id] = [$now, $fails];

            $where = trim($c->name.($c->summary() ? " ({$c->summary()})" : ''));
            $details = ['Host' => $this->device->host, 'Verificação' => $c->typeName().($c->summary() ? ' · '.$c->summary() : '')];
            $this->flag("c{$c->id}_down", $fails >= 2, 'host_falha', "{$where}: ".($r['error'] ?? 'falhou'), "{$where}: voltou ao normal",
                $c->category, $details + ['Erro' => $r['error'] ?? '—'], $quiet ? 'off' : $c->severity);
            $this->flag("c{$c->id}_limit", $r['limit'] !== null, 'host_limite', "{$where}: {$r['limit']}", "{$where}: dentro do limite de novo",
                $c->category === 'link' ? 'link_cheio' : $c->category, $details, $quiet ? 'off' : $c->severity);

            $state[$c->id] = ['ts' => $now, 'ok' => $r['ok'], 'fails' => $fails, 'text' => $r['text'], 'value' => $r['value'],
                'unit' => $r['unit'], 'error' => $r['error'], 'limit' => $r['limit'], 'capacity_bps' => $r['capacity_bps'] ?? null];
            foreach ($r['metrics'] as $k => $v) {
                $samples["c{$c->id}.{$k}"] = $v;
            }
        }
        // verificações removidas: tira os alertas delas
        foreach (array_keys($this->flags) as $k) {
            if (preg_match('/^c(\d+)_/', $k, $m) && ! isset($state[(int) $m[1]])) {
                unset($this->flags[$k]);
            }
        }
        if ($ran) {
            Store::setState($this->key('checks'), $state, $now);
            $this->write($now, $samples);
        }
    }
}
