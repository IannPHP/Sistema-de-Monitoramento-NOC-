<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Um equipamento monitorado. As senhas ficam criptografadas no banco com a APP_KEY.
 */
class Device extends Model
{
    protected $table = 'noc_devices';

    protected $attributes = ['active' => true];

    protected $fillable = ['name', 'type', 'host', 'port', 'username', 'password', 'enable_password', 'options', 'active'];

    protected $hidden = ['password', 'enable_password'];

    public const TYPES = [
        'mikrotik' => 'MikroTik (RB) · SSH',
        'hioso' => 'OLT Hioso · Telnet',
        'host' => 'Host · ping, SNMP, TCP, HTTP (estilo Zabbix)',
    ];

    /** Porta padrão de cada tipo. */
    public const PORTS = ['mikrotik' => 22, 'hioso' => 23, 'host' => 161];

    public function checks()
    {
        return $this->hasMany(Check::class)->orderBy('position')->orderBy('id');
    }

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'enable_password' => 'encrypted',
            'options' => 'array',
            'active' => 'boolean',
            'port' => 'integer',
        ];
    }

    public function opt(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    /** Prefixo das métricas e do estado deste equipamento. */
    public function key(string $name = ''): string
    {
        return "d{$this->id}.".$name;
    }

    public function typeName(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    /** Configuração no formato que o coletor MikroTik espera. */
    public function mikrotikConfig(): array
    {
        return [
            'host' => $this->host, 'port' => $this->port, 'user' => $this->username, 'password' => $this->password,
            'key_file' => null,
            'wan_interface' => $this->opt('wan_interface', 'ether1'),
            'wan_capacity_mbps' => (float) $this->opt('wan_capacity_mbps', 1000),
            'olt_interface' => $this->opt('olt_interface'),
            // logins PPPoE que não são clientes (ex.: o link que chega por PPPoE)
            'ppp_ignore' => self::list((string) $this->opt('ppp_ignore', '')),
            // ping feito pela própria RB (vazio = desligado)
            'ping_targets' => array_slice(self::list((string) $this->opt('ping_targets', '')), 0, 3),
            'ping_count' => (int) $this->opt('ping_count', 10),
            'ping_loss_pct' => (float) $this->opt('ping_loss_pct', 20),
            'ping_max_ms' => $this->opt('ping_max_ms') !== null ? (float) $this->opt('ping_max_ms') : null,
            // PPPoE: queda em massa e mínimo de clientes online
            'pppoe_drop_pct' => (float) $this->opt('pppoe_drop_pct', config('noc.alerts.pppoe_drop_pct')),
            'pppoe_drop_min' => (int) $this->opt('pppoe_drop_min', 5),
            'pppoe_min' => $this->opt('pppoe_min') !== null ? (int) $this->opt('pppoe_min') : null,
        ];
    }

    /** SNMP v2c do host (usado pelas verificações SNMP). A community fica criptografada como senha. */
    public function snmpConfig(): array
    {
        return ['host' => $this->host, 'port' => $this->port ?: 161, 'community' => $this->password ?: 'public'];
    }

    /** Configuração no formato que o coletor Hioso espera. */
    public function hiosoConfig(): array
    {
        $def = config('noc.olt.commands');

        return [
            'name' => $this->name, 'host' => $this->host, 'port' => $this->port,
            'user' => $this->username, 'password' => $this->password, 'enable_password' => $this->enable_password,
            'poll_seconds' => (int) $this->opt('poll_seconds', 120),
            'pons' => self::list($this->opt('pons', '1,2,3,4')),
            'weak_dbm' => (float) $this->opt('weak_dbm', -27),
            'commands' => [
                'pre' => array_values(array_filter(array_map('trim', explode(';', $this->opt('cmd_pre', implode(';', $def['pre'])))))),
                'onu_info' => $this->opt('cmd_onu_info', $def['onu_info']),
                'onu_optical' => $this->opt('cmd_onu_optical', $def['onu_optical']),
                'olt_optical' => $this->opt('cmd_olt_optical', $def['olt_optical']),
            ],
        ];
    }

    public static function list(string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $csv)), 'strlen'));
    }

    /** Muda quando algo que afeta a conexão muda (o coletor recria a conexão). */
    public function fingerprint(): string
    {
        return md5(json_encode([$this->host, $this->port, $this->username, $this->password, $this->enable_password, $this->options, $this->updated_at]));
    }
}
