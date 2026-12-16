<?php

namespace App\Services\Noc;

use App\Models\Device;
use Throwable;

/**
 * Base dos coletores por equipamento: guarda alertas ativos e erros de coleta.
 */
abstract class Runner
{
    /** @var array<string, array{active: bool, level: string, source: string, message: string, key: string, category: string}> */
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

    /** Liga/desliga um alerta, avisando só quando muda. */
    protected function flag(string $key, bool $active, string $level, string $on, string $off, string $category = 'outros', array $details = []): void
    {
        $was = $this->flags[$key]['active'] ?? false;
        if ($active && ! $was) {
            $this->monitor->notify($level, $this->device->name, $on, $category, $details, $this->device);
        } elseif (! $active && $was) {
            $this->monitor->notify('ok', $this->device->name, $off, $category, $details, $this->device);
        }
        $this->flags[$key] = ['active' => $active, 'level' => $level, 'source' => $this->device->name, 'message' => $on,
            'key' => $key, 'category' => $category];
    }

    private int $failures = 0;

    /** Categoria da falta de resposta (na RB, de fora, ela costuma ser queda do link). */
    protected function failCategory(): string
    {
        return 'equipamento';
    }

    public function failed(Throwable $e): void
    {
        $msg = $e->getMessage() ?: get_class($e);
        // só avisa na 2ª coleta seguida sem resposta, para não alarmar por uma falha passageira
        if (++$this->failures < 2) {
            return;
        }
        if ($this->error === null) {
            $this->monitor->notify('critico', $this->device->name, "Sem resposta na coleta: {$msg}", $this->failCategory(),
                ['Endereço' => $this->device->host.($this->device->port ? ':'.$this->device->port : ''), 'Erro' => $msg], $this->device);
        }
        $this->error = $msg;
        Store::setState($this->key('erro'), $msg);
    }

    protected function recovered(): void
    {
        $this->failures = 0;
        if ($this->error !== null) {
            $this->monitor->notify('ok', $this->device->name, 'Voltou a responder: coleta normalizada', $this->failCategory(), [], $this->device);
            $this->error = null;
        }
        Store::setState($this->key('erro'), null);
    }

    /** Alertas ativos deste equipamento. */
    public function alerts(): array
    {
        $out = [];
        foreach ($this->flags as $f) {
            if ($f['active']) {
                $out[] = $f + ['device_id' => $this->device->id];
            }
        }
        if ($this->error !== null) {
            $out[] = ['level' => 'critico', 'source' => $this->device->name, 'message' => "Sem resposta na coleta: {$this->error}",
                'device_id' => $this->device->id, 'key' => 'erro', 'category' => $this->failCategory()];
        }

        return $out;
    }

    public function close(): void {}
}
