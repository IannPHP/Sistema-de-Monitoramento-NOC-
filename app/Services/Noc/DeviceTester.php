<?php

namespace App\Services\Noc;

use App\Models\Device;
use Throwable;

/**
 * Testa o acesso a um equipamento e resume o que foi lido.
 * Usado pelo botão "Testar conexão" da administração e pelo comando noc:testar.
 */
class DeviceTester
{
    /** @return array{ok: bool, message: string, rows: array<int, array{0: string, 1: string}>, table?: array, raw: string} */
    public static function test(Device $d): array
    {
        return match ($d->type) {
            'hioso' => self::hioso($d),
            'snmp' => self::snmp($d),
            'ping' => self::ping($d),
            default => self::mikrotik($d),
        };
    }

    private static function snmp(Device $d): array
    {
        $c = $d->snmpConfig();
        $snmp = new Snmp($c['host'], $c['port'], $c['community']);
        try {
            $sys = $snmp->get([Snmp::SYS_NAME, Snmp::SYS_DESCR]);
            $port = new SnmpPort($snmp, $c['interface']);
            $list = $port->list();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Falhou: '.$e->getMessage(), 'rows' => [], 'raw' => ''];
        }
        $rows = [['Equipamento', (string) ($sys[Snmp::SYS_NAME] ?? '—')], ['Descrição', mb_substr((string) ($sys[Snmp::SYS_DESCR] ?? '—'), 0, 120)]];
        $table = ['title' => 'Portas do equipamento', 'head' => ['Número', 'Nome'], 'rows' => array_map(fn ($p) => [(string) $p['index'], $p['name']], $list)];
        try {
            $r = $port->poll();
            $rows[] = ['Porta '.$c['interface'], ($r['up'] ? 'no ar' : 'CAÍDA').($r['speed_mbps'] ? ' · '.$r['speed_mbps'].' Mbps' : '')];

            return ['ok' => true, 'message' => "SNMP respondendo. Porta {$c['interface']} encontrada.", 'rows' => $rows, 'table' => $table, 'raw' => ''];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'O SNMP respondeu, mas: '.$e->getMessage(), 'rows' => $rows, 'table' => $table, 'raw' => ''];
        }
    }

    private static function ping(Device $d): array
    {
        $p = HiosoOlt::ping($d->host);
        $ok = $p['loss'] < 100;

        return ['ok' => $ok, 'message' => $ok ? 'Respondendo ao ping.' : 'Sem resposta ao ping.',
            'rows' => [['Latência', $p['ms'] !== null ? round($p['ms'], 1).' ms' : '—'], ['Perda', $p['loss'].'%']], 'raw' => ''];
    }

    private static function mikrotik(Device $d): array
    {
        $cfg = $d->mikrotikConfig();
        try {
            $raw = (new MikrotikSsh($cfg))->raw();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Falhou: '.$e->getMessage(), 'rows' => [], 'raw' => ''];
        }
        $p = MikrotikSsh::parse($raw);
        $wan = $cfg['wan_interface'];
        $fis = array_filter($p['ifaces'], fn ($i, $n) => ! str_starts_with($n, '<'), ARRAY_FILTER_USE_BOTH);
        uasort($fis, fn ($a, $b) => ($b['rx'] + $b['tx']) <=> ($a['rx'] + $a['tx']));
        $table = [];
        foreach (array_slice($fis, 0, 8, true) as $n => $i) {
            $table[] = [$n, round($i['rx'] / 1e9, 1).' GB', round($i['tx'] / 1e9, 1).' GB', $i['running'] ? 'ativa' : 'parada'];
        }

        return [
            'ok' => true,
            'message' => 'Conectou!',
            'rows' => [
                ['Identidade', (string) $p['ident']],
                ['Placa / versão', ($p['res']['board'] ?? '?').' / '.($p['res']['version'] ?? '?')],
                ['CPU', ($p['res']['cpu'] ?? '?').'%'],
                ["Porta do link ({$wan})", isset($p['ifaces'][$wan]) ? ($p['ifaces'][$wan]['running'] ? 'no ar' : 'SEM LINK') : 'NÃO ENCONTRADA'],
                ['Velocidade negociada', (string) ($p['link']['rate'] ?? '-')],
                ['Sessões PPPoE ativas', (string) count($p['ppp'])],
            ],
            'table' => ['title' => 'Interfaces com mais tráfego (a do link costuma ser a primeira)',
                'head' => ['Interface', 'Recebido', 'Enviado', 'Status'], 'rows' => $table],
            'raw' => $raw,
        ];
    }

    private static function hioso(Device $d): array
    {
        $cfg = $d->hiosoConfig();
        $olt = new HiosoOlt($cfg);
        try {
            $raw = $olt->fetch();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Falhou: '.$e->getMessage(), 'rows' => [], 'raw' => HiosoOlt::clean($olt->lastRaw)];
        }
        $p = HiosoOlt::parse($raw);
        $s = HiosoOlt::summary($p['onus'], $cfg['weak_dbm']);
        $table = array_map(fn ($x) => [$x['pon'], (string) $x['online'], (string) $x['offline'],
            $x['avg_rx'] === null ? '-' : (string) round($x['avg_rx'], 1), $x['worst_rx'] === null ? '-' : (string) $x['worst_rx']], $s['pons']);

        return [
            'ok' => $s['onu_total'] > 0,
            'message' => $s['onu_total'] > 0 ? 'Conectou!' : 'Conectou, mas nenhuma ONU foi reconhecida: confira os comandos e veja a resposta da OLT abaixo',
            'rows' => [
                ['ONUs online', "{$s['onu_online']} de {$s['onu_total']}"],
                ['ONUs com sinal fraco', (string) $s['onu_weak']],
                ['Temperatura', $p['temp_c'] === null ? '-' : $p['temp_c'].' °C'],
            ],
            'table' => ['title' => 'PONs', 'head' => ['PON', 'Online', 'Offline', 'Sinal médio', 'Pior sinal'], 'rows' => $table],
            'raw' => HiosoOlt::clean($olt->lastRaw),
        ];
    }
}
