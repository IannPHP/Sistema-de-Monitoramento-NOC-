<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Uma verificação de um host (como um item do Zabbix).
 */
class Check extends Model
{
    protected $table = 'noc_checks';

    protected $fillable = ['device_id', 'type', 'name', 'params', 'interval_s', 'category', 'severity', 'active', 'position'];

    protected $attributes = ['active' => true, 'interval_s' => 60, 'category' => 'equipamento', 'params' => '{}'];

    /** tipo => [nome, intervalo padrão, campos] */
    public const TYPES = [
        'ping' => ['Ping (ICMP)', 30, ['max_ms', 'max_loss']],
        'tcp' => ['Porta TCP aberta', 60, ['port', 'max_ms']],
        'http' => ['Site / HTTP', 60, ['url', 'keyword', 'insecure', 'max_ms']],
        'snmp_port' => ['Interface por SNMP (status e tráfego)', 30, ['interface', 'capacity_mbps', 'max_pct']],
        'snmp_oid' => ['Valor SNMP (OID)', 60, ['oid', 'unit', 'multiplier', 'min', 'max']],
    ];

    protected function casts(): array
    {
        return ['params' => 'array', 'active' => 'boolean', 'interval_s' => 'integer'];
    }

    public function device()
    {
        return $this->belongsTo(Device::class);
    }

    public function p(string $key, mixed $default = null): mixed
    {
        $v = $this->params[$key] ?? null;

        return $v === null || $v === '' ? $default : $v;
    }

    public function typeName(): string
    {
        return self::TYPES[$this->type][0] ?? $this->type;
    }

    /** Resumo do que a verificação olha, para listas. */
    public function summary(): string
    {
        return match ($this->type) {
            'tcp' => 'porta '.$this->p('port'),
            'http' => (string) $this->p('url', 'http://'.$this->device?->host),
            'snmp_port' => (string) $this->p('interface'),
            'snmp_oid' => (string) $this->p('oid'),
            default => '',
        };
    }
}
