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
            'host' => self::host($d),
            default => self::mikrotik($d),
        };
    }

    /** Roda todas as verificações do host uma vez. */
    private static function host(Device $d): array
    {
        $checks = $d->checks()->get();
        if ($checks->isEmpty()) {
            return ['ok' => false, 'message' => 'Este host ainda não tem verificações. Adicione pelo menos uma (ex.: Ping).', 'rows' => [], 'raw' => ''];
        }
        $exec = new CheckRunner;
        $rows = [];
        $okAll = true;
        foreach ($checks as $c) {
            $r = $exec->run($c, $d);
            $okAll = $okAll && $r['ok'];
            $rows[] = [$c->name.' · '.$c->typeName(), ($r['ok'] ? 'OK · ' : 'FALHOU · ').($r['error'] ?? $r['text']).($r['limit'] ? ' · LIMITE: '.$r['limit'] : '')];
        }
        $out = ['ok' => $okAll, 'message' => $okAll ? 'Todas as verificações responderam.' : 'Alguma verificação falhou (veja abaixo).', 'rows' => $rows, 'raw' => ''];
        // com SNMP: mostra as interfaces do equipamento, para achar o nome certo
        if ($checks->contains(fn ($c) => str_starts_with($c->type, 'snmp'))) {
            try {
                $s = $d->snmpConfig();
                $list = (new SnmpPort(new Snmp($s['host'], $s['port'], $s['community']), ''))->list();
                $out['table'] = ['title' => 'Interfaces do equipamento (SNMP)', 'head' => ['Número', 'Nome'],
                    'rows' => array_map(fn ($p) => [(string) $p['index'], $p['name']], $list)];
            } catch (Throwable) {
            }
        }

        return $out;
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
        $pingRows = [];
        foreach (MikrotikSsh::pingResults($p['ping'], $cfg['ping_targets'], (new MikrotikSsh($cfg))->pingCount()) as $t => $r) {
            $pingRows[] = ["Ping da RB para {$t}", $r['error'] !== null ? 'Falhou: '.$r['error']
                : "{$r['received']} de {$r['sent']} responderam · perda {$r['loss']}%".($r['rtt'] !== null ? ' · média '.number_format($r['rtt'], 1, ',', '').' ms' : '')];
        }
        $ssh = new MikrotikSsh($cfg);
        $eq = MikrotikSsh::pingResults($p['ping'], $ssh->equipTargets(), MikrotikSsh::EQUIP_COUNT)
            + MikrotikSsh::pingResults($p['ping'], $cfg['ping_targets'], $ssh->pingCount());
        foreach ($cfg['link_list'] as [$label, $iface]) {
            $pingRows[] = ["Link {$label}", isset($p['ifaces'][$iface]) ? ($p['ifaces'][$iface]['running'] ? "{$iface}: UP" : "{$iface}: DOWN (sem link)") : "{$iface}: NÃO ENCONTRADA na RB"];
        }
        foreach ($cfg['port_list'] as [$label, $iface]) {
            $pingRows[] = ["Porta {$label}", isset($p['ifaces'][$iface]) ? ($p['ifaces'][$iface]['running'] ? "{$iface}: UP" : "{$iface}: DOWN (sem link)") : "{$iface}: NÃO ENCONTRADA na RB"];
        }
        foreach ($cfg['equip_list'] as [$label, $ip]) {
            $fila = isset($p['queues'][$ip]) ? ' · fila de consumo OK' : ' · sem fila de consumo';
            if (str_contains($ip, '/')) {
                $pingRows[] = ["Faixa {$label} ({$ip})", isset($p['queues'][$ip]) ? 'fila de consumo OK' : 'FILA NÃO ENCONTRADA (crie a fila simples na RB)'];

                continue;
            }
            $r = $eq[$ip] ?? null;
            if (! $r || $r['error'] !== null) {
                $res = 'Falhou: '.($r['error'] ?? 'sem resposta');
            } elseif ($r['received']) {
                $res = 'respondeu'.($r['rtt'] !== null ? ' · '.number_format($r['rtt'], 1, ',', '').' ms' : '');
            } else {
                $res = 'NÃO RESPONDEU';
            }
            $pingRows[] = ["Equipamento {$label} ({$ip})", $res.$fila];
        }
        foreach ($cfg['olt_ports'] as [$label, $iface]) {
            $pingRows[] = ["Porta da OLT {$label}", isset($p['ifaces'][$iface]) ? ($p['ifaces'][$iface]['running'] ? "{$iface}: no ar" : "{$iface}: SEM LINK") : "{$iface}: NÃO ENCONTRADA"];
        }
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
                ...$pingRows,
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
