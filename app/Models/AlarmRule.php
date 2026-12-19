<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Regra de alarme: se um tipo de alerta alarma (tela de Alarmes, e-mail e Telegram) e com qual classe.
 * Sem linha no banco vale o padrão de RULES.
 */
class AlarmRule extends Model
{
    protected $table = 'noc_alarm_rules';

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code', 'active', 'level'];

    /** código => [nome, onde, classe padrão, explicação] */
    public const RULES = [
        'link_caiu' => ['Porta do link caiu', 'RB MikroTik', 'desastre', 'A interface do link na RB ficou sem conexão.'],
        'link_extra_caiu' => ['Link extra caiu', 'RB MikroTik', 'desastre', 'Um dos links extras da RB (backup, LAN, SFP...) ficou sem link.'],
        'link_sem_ping' => ['Link sem ping', 'RB MikroTik', 'desastre', 'O link está UP mas o ping que sai pela interface dele (ex.: 8.8.8.8 pelo PPPoE) não teve resposta em 2 coletas seguidas: link sem tráfego.'],
        'pppoe_queda' => ['Queda em massa de PPPoE', 'RB MikroTik', 'desastre', 'Muitos clientes PPPoE caíram em poucos minutos (porcentagem e mínimo de clientes configurados na RB, em Equipamentos).'],
        'pppoe_cliente' => ['Cliente PPPoE caiu', 'RB MikroTik', 'atencao', 'Um cliente PPPoE ficou desconectado por mais tempo que o configurado na RB (padrão 5 min). Abre um alarme por cliente e fecha quando ele volta.'],
        'pppoe_baixo' => ['Poucos clientes PPPoE online', 'RB MikroTik', 'atencao', 'Clientes PPPoE online abaixo do mínimo configurado na RB (só se o mínimo estiver preenchido).'],
        'rb_ping_perda' => ['Perda de pacotes no ping da RB', 'RB MikroTik', 'critico', 'O ping feito pela própria RB passou do limite de perda em 2 coletas seguidas.'],
        'rb_ping_latencia' => ['Latência alta no ping da RB', 'RB MikroTik', 'atencao', 'A latência média do ping feito pela RB passou do limite em 2 coletas seguidas (só se o limite estiver preenchido).'],
        'rb_equip_down' => ['Equipamento da rede não responde', 'RB MikroTik', 'critico', 'Um equipamento da lista "Equipamentos da rede" da RB (Deco, switch, câmera...) não respondeu ao ping da RB em 2 coletas seguidas.'],
        'rb_porta_caiu' => ['Porta da RB caiu', 'RB MikroTik', 'critico', 'Uma porta da lista "Portas acompanhadas" da RB (ex.: a do DVR ou do switch) ficou sem link.'],
        'rb_sem_resposta' => ['RB sem resposta', 'RB MikroTik', 'desastre', 'O painel não conseguiu entrar na RB por SSH (2 tentativas na mesma coleta; de fora, costuma ser queda do link).'],
        'rb_reiniciou' => ['RB reiniciou', 'RB MikroTik', 'critico', 'A RB foi reiniciada ou ficou sem energia: abre quando ela volta ligada há menos de 10 min e fecha sozinho depois disso. Pega também o reinício rápido, que acontece entre duas coletas.'],
        'link_consumo_caiu' => ['Consumo do link caiu', 'RB MikroTik', 'critico', 'O download do link caiu de repente em relação à média dos últimos 15 minutos (porcentagem e mínimo configurados na RB). Fecha quando o consumo volta.'],
        'rb_cpu_alta' => ['CPU da RB alta', 'RB MikroTik', 'atencao', 'A CPU da RB ficou acima do limite configurado (padrão 70%) por 3 coletas seguidas. Fecha quando volta abaixo do limite.'],
        'link_cheio' => ['Link acima do limite de uso', 'RB MikroTik', 'atencao', 'O uso do link passou do limite configurado na RB (padrão 90%).'],
        'olt_sem_ping' => ['OLT não responde ao ping', 'OLT', 'critico', 'A OLT parou de responder ao ping.'],
        'olt_sem_resposta' => ['OLT sem resposta na coleta', 'OLT', 'critico', 'O painel não conseguiu ler a OLT por Telnet em 2 coletas seguidas.'],
        'pon_sem_onu' => ['PON sem nenhuma ONU online', 'OLT', 'critico', 'Todas as ONUs de uma PON ficaram offline: possível rompimento de fibra.'],
        'host_falha' => ['Verificação de host falhou', 'Hosts', 'critico', 'Ping, porta TCP, site, interface SNMP ou valor SNMP falhou 2 vezes seguidas.'],
        'host_limite' => ['Verificação de host passou do limite', 'Hosts', 'atencao', 'Tempo de resposta, perda, uso da porta ou valor SNMP fora do limite.'],
        'host_sem_resposta' => ['Host sem resposta na coleta', 'Hosts', 'critico', 'Erro ao rodar as verificações do host em 2 coletas seguidas.'],
    ];

    /** @var array<string, array{active: bool, level: string}>|null */
    private static ?array $cache = null;

    protected static function booted(): void
    {
        static::saved(fn () => self::$cache = null);
        static::deleted(fn () => self::$cache = null);
    }

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    /** @return array<string, array{active: bool, level: string}> todas as regras, já com o padrão */
    public static function all_(): array
    {
        if (self::$cache === null) {
            $saved = self::query()->get()->keyBy('code');
            self::$cache = [];
            foreach (self::RULES as $code => [, , $level]) {
                $r = $saved->get($code);
                self::$cache[$code] = ['active' => $r ? $r->active : true,
                    'level' => $r && isset(Alarm::LEVELS[$r->level]) ? $r->level : $level];
            }
        }

        return self::$cache;
    }

    /**
     * Se alarma e com qual classe. $override vem de uma verificação de host:
     * null = segue a regra, "off" = não alarma, ou uma classe própria.
     *
     * @return array{active: bool, level: string}
     */
    public static function resolve(string $code, ?string $override = null): array
    {
        $r = self::all_()[$code] ?? ['active' => true, 'level' => 'critico'];
        if ($override === 'off') {
            return ['active' => false, 'level' => $r['level']];
        }

        return ['active' => $r['active'], 'level' => isset(Alarm::LEVELS[$override ?? '']) ? $override : $r['level']];
    }
}
