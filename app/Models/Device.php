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
            // portas da RB ligadas na OLT (uma por PON), somadas como uma LAG: [[nome, interface], ...]
            'olt_ports' => self::labeled((string) $this->opt('olt_interface', '')),
            // IP de gerência da OLT: a própria RB pinga (latência até a OLT no painel)
            'olt_ping_ip' => $this->opt('olt_ping_ip') ?: null,
            // logins PPPoE que não são clientes (ex.: o link que chega por PPPoE)
            'ppp_ignore' => self::list((string) $this->opt('ppp_ignore', '')),
            // ping feito pela própria RB (vazio = desligado)
            // destinos do ping, com nome opcional (Google=google.com): [[nome, destino], ...]
            'ping_list' => array_slice(self::labeled((string) $this->opt('ping_targets', '')), 0, self::PING_MAX),
            'ping_targets' => array_column(array_slice(self::labeled((string) $this->opt('ping_targets', '')), 0, self::PING_MAX), 1),
            'ping_count' => (int) $this->opt('ping_count', 10),
            // equipamentos da rede do cliente (Nome=IP): a RB pinga 2 vezes cada coleta e alarma quem não responder
            // portas da RB acompanhadas (Nome=interface): status e tráfego, alarme quando caem
            // links extras (Nome=interface): gráfico e números grandes iguais aos do link principal, alarme quando cai
            'link_list' => array_slice(self::labeled((string) $this->opt('extra_links', '')), 0, self::LINK_MAX),
            // ping que sai pela interface do link (ex.: 8.8.8.8 pelo PPPoE): [[chave, interface, destino], ...]
            'link_ping' => $this->linkPing(),
            'port_list' => array_slice(self::labeled((string) $this->opt('port_targets', '')), 0, self::PORT_MAX),
            // ícone escolhido por item: "e:<ip>" (equipamento) ou "p:<interface>" (porta) => código de ICONS
            'icons' => array_filter((array) $this->opt('item_icons', []), fn ($i) => in_array($i, self::ICONS, true)),
            'equip_list' => array_slice(self::labeled((string) $this->opt('equip_targets', '')), 0, self::EQUIP_MAX),
            'ping_loss_pct' => (float) $this->opt('ping_loss_pct', 20),
            'ping_max_ms' => $this->opt('ping_max_ms') !== null ? (float) $this->opt('ping_max_ms') : null,
            // PPPoE: queda em massa e mínimo de clientes online
            'pppoe_drop_pct' => (float) $this->opt('pppoe_drop_pct', config('noc.alerts.pppoe_drop_pct')),
            'pppoe_drop_min' => (int) $this->opt('pppoe_drop_min', 5),
            'pppoe_min' => $this->opt('pppoe_min') !== null ? (int) $this->opt('pppoe_min') : null,
            // cliente offline há mais dias que isso sai da lista de offline (cancelado)
            'pppoe_offline_days' => (int) $this->opt('pppoe_offline_days', 30),
            // minutos desconectado até alarmar a queda de um cliente (0 = não alarma cliente por cliente)
            'pppoe_client_down_min' => (int) $this->opt('pppoe_client_down_min', 5),
            // CPU da RB acima disso por 3 coletas alarma (0 = não alarma)
            'cpu_alert_pct' => (float) $this->opt('cpu_alert_pct', 70),
            // queda do consumo do link: caiu pelo menos X% contra a média de 15 min, se a média passava de Y Mbps (0 = não alarma)
            'wan_drop_pct' => (float) $this->opt('wan_drop_pct', 60),
            'wan_drop_min_mbps' => (float) $this->opt('wan_drop_min_mbps', 20),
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

    /** Máximo de destinos de ping por RB. */
    public const PING_MAX = 8;

    /** Equipamentos da rede pingados pela RB (2 pings cada, aparecem no painel como online/offline). */
    public const EQUIP_MAX = 30;

    /** Portas da RB acompanhadas (status UP/DOWN e tráfego), no quadro "Equipamentos da rede". */
    public const PORT_MAX = 20;

    /** Links extras por RB (backup, LAN, SFP...), cada um com gráfico igual ao do link principal. */
    public const LINK_MAX = 4;

    /** Ícones que podem ir antes do nome de um equipamento ou porta (mesmos códigos de public/noc/icons.js). */
    /** Onde um host aparece no painel, em que formato e tamanho (Administração → host → "No painel"). */
    public const PANEL_PLACES = ['topo' => 'Nos cartões do topo', 'blocos' => 'Abaixo dos cartões do topo', 'links' => 'Junto dos gráficos de link',
        'equipamentos' => 'No quadro "Equipamentos da rede"',
        'fim' => 'No fim do painel', 'oculto' => 'Não mostrar (só alarmes)'];

    public const PANEL_FORMATS = ['quadrado' => 'Quadrado (nome, status e valor)', 'lista' => 'Lista de verificações', 'grafico' => 'Gráfico (igual ao do link)'];

    /**
     * Posições de cada lugar: os blocos fixos do painel têm ordem 10, 20, 30...; o host fica antes (5),
     * entre dois blocos (15, 25...) ou no fim (95). Hosts na mesma posição ficam em ordem de nome.
     */
    public static function panelSlots(?self $rb = null): array
    {
        $after = function (array $names) {
            $out = [5 => 'Primeiro (antes de '.$names[0].')'];
            foreach ($names as $i => $n) {
                $last = $i === count($names) - 1;
                $out[$last ? 95 : $i * 10 + 15] = $last ? "Último (depois de {$n})" : "Depois de {$n}";
            }

            return $out;
        };
        $links = ['link principal'];
        foreach ($rb ? $rb->mikrotikConfig()['link_list'] : [] as [$label]) {
            $links[] = $label;
        }
        $only = [5 => 'Primeiro', 95 => 'Último'];

        return [
            'topo' => $after(['Link', 'Download', 'Upload', 'Consumo hoje', 'Clientes PPPoE', 'OLT', 'RB · CPU']),
            'links' => $after($links),
            'equipamentos' => $after(['Portas da RB', 'Equipamentos']),
            'blocos' => $only, 'fim' => $only, 'oculto' => [95 => '—'],
        ];
    }

    public const PANEL_SIZES = [1 => 'Pequeno', 2 => 'Médio', 3 => 'Grande', 4 => 'Linha inteira'];

    /** Opções de painel de um host, com os padrões. */
    public function panel(): array
    {
        $place = $this->opt('panel_place', 'blocos');
        $format = $this->opt('panel_format', 'lista');
        $size = (int) $this->opt('panel_size', 2);

        return [
            'place' => isset(self::PANEL_PLACES[$place]) ? $place : 'blocos',
            'format' => isset(self::PANEL_FORMATS[$format]) ? $format : 'lista',
            'size' => isset(self::PANEL_SIZES[$size]) ? $size : 2,
            'order' => (int) $this->opt('panel_order', 95),
            'icon' => in_array($this->opt('panel_icon'), self::ICONS, true) ? $this->opt('panel_icon') : null,
        ];
    }

    public const ICONS = ['roteador', 'wifi', 'switch', 'camera', 'dvr', 'tv', 'computador', 'notebook', 'celular', 'servidor',
        'impressora', 'videogame', 'som', 'lampada', 'casa', 'nuvem', 'telefone', 'porta',
        'starlink', 'radio', 'torre', 'olt', 'onu', 'cto', 'firewall', 'ap', 'nobreak', 'rack', 'predio', 'satelite', 'provedor'];

    /** Destinos sugeridos para o ping da RB (sites que os clientes mais usam). */
    public const PING_SUGESTAO = 'Google=google.com, YouTube=youtube.com, Cloudflare=1.1.1.1, Instagram=instagram.com, WhatsApp=web.whatsapp.com, Netflix=netflix.com';

    /**
     * Lista "Nome=valor, valor2" em [[nome, valor], ...]. Sem nome, o nome é o próprio valor.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    /** Ping por link: o principal (opção wan_ping) e cada link extra (opção link_ping = {interface: destino}). */
    private function linkPing(): array
    {
        $out = [];
        $wan = (string) $this->opt('wan_interface', 'ether1');
        if ($t = trim((string) $this->opt('wan_ping', ''))) {
            $out[] = ['L0', $wan, $t];
        }
        $map = (array) $this->opt('link_ping', []);
        foreach (array_slice(self::labeled((string) $this->opt('extra_links', '')), 0, self::LINK_MAX) as $n => [, $iface]) {
            if ($t = trim((string) ($map[$iface] ?? ''))) {
                $out[] = ['L'.($n + 1), $iface, $t];
            }
        }

        return $out;
    }

    public static function labeled(string $csv): array
    {
        $out = [];
        foreach (self::list($csv) as $item) {
            [$a, $b] = array_pad(array_map('trim', explode('=', $item, 2)), 2, null);
            $out[] = $b !== null && $b !== '' ? [$a ?: $b, $b] : [$a, $a];
        }

        return $out;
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
