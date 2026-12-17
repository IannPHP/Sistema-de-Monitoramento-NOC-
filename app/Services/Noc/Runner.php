<?php

namespace App\Services\Noc;

use App\Models\AlarmRule;
use App\Models\Device;
use Throwable;

/**
 * Base dos coletores por equipamento: guarda alertas ativos e erros de coleta.
 */
abstract class Runner
{
    /** @var array<string, array{active: bool, rule: string, override: ?string, source: string, message: string, key: string, category: string}> */
    protected array $flags = [];

    protected ?string $error = null;

    public function __construct(protected Device $device, protected Monitor $monitor) {}

    abstract public function tick(int $now): void;

    protected function key(string $name): string
    {
        return $this->device->key($name);
    }

    /** Prefixa as métricas com o id do equipamento e grava. */
    protected function write(int $ts, array $samples): void
    {
        $out = [];
        foreach ($samples as $k => $v) {
            $out[$this->key($k)] = $v;
        }
        Store::writeSamples($ts, $out);
    }

    /**
     * Liga/desliga um alerta, avisando só quando muda.
     * $rule é o tipo de alarme (AlarmRule::RULES): a Administração decide se ele alarma e com qual classe.
     * $override é a classe própria de uma verificação de host (null = a da regra, "off" = não alarma).
     */
    protected function flag(string $key, bool $active, string $rule, string $on, string $off, string $category = 'outros', array $details = [], ?string $override = null): void
    {
        $was = $this->flags[$key]['active'] ?? false;
        $r = AlarmRule::resolve($rule, $override);
        if ($r['active'] && $active && ! $was) {
            $this->monitor->notify($r['level'], $this->device->name, $on, $category, $details, $this->device);
        } elseif ($r['active'] && ! $active && $was) {
            $this->monitor->notify('ok', $this->device->name, $off, $category, $details, $this->device);
        } elseif (! $r['active'] && $active !== $was) {
            // não alarma: fica só no registro de eventos
            Store::addEvent($active ? 'info' : 'ok', $this->device->name, $active ? $on : $off);
        }
        $this->flags[$key] = ['active' => $active, 'rule' => $rule, 'override' => $override, 'source' => $this->device->name,
            'message' => $on, 'key' => $key, 'category' => $category];
    }

    /** Tipo de alarme da falta de resposta deste equipamento. */
    protected function failRule(): string
    {
        return 'host_sem_resposta';
    }

    private int $failures = 0;

    /** Coletas seguidas sem resposta antes de alarmar (padrão 2, para não alarmar por uma falha passageira). */
    protected function failAfter(): int
    {
        return 2;
    }

    /** Categoria da falta de resposta (na RB, de fora, ela costuma ser queda do link). */
    protected function failCategory(): string
    {
        return 'equipamento';
    }

    public function failed(Throwable $e): void
    {
        $msg = $e->getMessage() ?: get_class($e);
        if (++$this->failures < $this->failAfter()) {
            return;
        }
        $r = AlarmRule::resolve($this->failRule());
        if ($this->error === null && $r['active']) {
            $this->monitor->notify($r['level'], $this->device->name, "Sem resposta na coleta: {$msg}", $this->failCategory(),
                ['Endereço' => $this->device->host.($this->device->port ? ':'.$this->device->port : ''), 'Erro' => $msg], $this->device);
        } elseif ($this->error === null) {
            Store::addEvent('info', $this->device->name, "Sem resposta na coleta: {$msg}");
        }
        $this->error = $msg;
        Store::setState($this->key('erro'), $msg);
    }

    protected function recovered(): void
    {
        $this->failures = 0;
        if ($this->error !== null) {
            if (AlarmRule::resolve($this->failRule())['active']) {
                $this->monitor->notify('ok', $this->device->name, 'Voltou a responder: coleta normalizada', $this->failCategory(), [], $this->device);
            } else {
                Store::addEvent('ok', $this->device->name, 'Voltou a responder: coleta normalizada');
            }
            $this->error = null;
        }
        Store::setState($this->key('erro'), null);
    }

    /** Alertas ativos deste equipamento. */
    public function alerts(): array
    {
        $out = [];
        foreach ($this->flags as $f) {
            $r = AlarmRule::resolve($f['rule'], $f['override']);
            if ($f['active'] && $r['active']) {
                $out[] = ['level' => $r['level'], 'source' => $f['source'], 'message' => $f['message'], 'key' => $f['key'],
                    'category' => $f['category'], 'rule' => $f['rule'], 'device_id' => $this->device->id];
            }
        }
        $r = AlarmRule::resolve($this->failRule());
        if ($this->error !== null && $r['active']) {
            $out[] = ['level' => $r['level'], 'source' => $this->device->name, 'message' => "Sem resposta na coleta: {$this->error}",
                'device_id' => $this->device->id, 'key' => 'erro', 'category' => $this->failCategory(), 'rule' => $this->failRule()];
        }

        return $out;
    }

    public function close(): void {}
}
