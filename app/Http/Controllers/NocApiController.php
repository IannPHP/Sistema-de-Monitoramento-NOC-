<?php

namespace App\Http\Controllers;

use App\Services\Noc\Store;
use Illuminate\Http\Request;

/**
 * API JSON consumida pelo painel (public/noc/app.js).
 */
class NocApiController extends Controller
{
    private const RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    private const GROUPS = [
        'wan' => ['wan.rx_bps', 'wan.tx_bps'],
        'pppoe' => ['pppoe.count'],
        'olt' => ['oltport.down_bps', 'oltport.up_bps'],
        'onu' => ['olt.onu_online'],
        'ping' => ['olt.ping_ms'],
        'rb' => ['rb.cpu', 'rb.mem_pct'],
    ];

    public function overview()
    {
        $now = time();
        $poll = config('noc.poll_seconds');
        [$rbTs, $rb] = Store::getState('rb');
        [$oltTs, $olt] = Store::getState('olt');
        if (! config('noc.olt.host') && ! config('noc.demo')) {
            $olt = null; // OLT não configurada: não mostra nada antigo
        }
        [$sTs, $sessions] = Store::getState('sessions');
        [, $alerts] = Store::getState('alerts');
        $last = Store::latest(['wan.rx_bps', 'wan.tx_bps', 'wan.up', 'oltport.down_bps', 'oltport.up_bps', 'pppoe.count'], $poll * 4);

        $off = Store::tzOffset();
        $midnight = $now - (($now + $off) % 86400);
        $today = intdiv($now + $off, 86400);
        $sum = Store::dailySum(['wan.rx_bytes', 'wan.tx_bytes'], $midnight);
        $peak = Store::series(['wan.rx_bps'], $midnight, $now, 86400 * 2, 'max')['series'][0];
        $peak = array_filter($peak, fn ($v) => $v !== null);

        // informação antiga (equipamento sem resposta) não deve aparecer como "no ar"
        $rbStale = ! $rbTs || $now - $rbTs > $poll * 4;
        if ($olt && $now - $oltTs > max($poll * 4, 60)) {
            $olt['up'] = null;
        }
        if ($olt) {
            $olt += ['name' => config('noc.olt.name'), 'model' => config('noc.olt.model'), 'host' => config('noc.olt.host') ?: '—',
                'weak_dbm' => config('noc.olt.weak_dbm')];
            $olt['telnet_age'] = isset($olt['telnet_ts']) ? $now - $olt['telnet_ts'] : null;
        }

        return [
            'client' => config('noc.client_name'),
            'demo' => config('noc.demo'),
            'now' => $now,
            'poll_seconds' => $poll,
            'age' => $rbTs ? $now - $rbTs : null,
            'wan' => [
                'interface' => config('noc.rb.wan_interface'),
                'up' => $rb && ! $rbStale ? (bool) ($rb['wan_up'] ?? false) : null,
                'link_rate' => $rb['link_rate'] ?? null,
                'capacity_bps' => config('noc.rb.wan_capacity_mbps') * 1e6,
                'rx_bps' => $last['wan.rx_bps'], 'tx_bps' => $last['wan.tx_bps'],
                'today_rx_bytes' => $sum['wan.rx_bytes'][$today] ?? null,
                'today_tx_bytes' => $sum['wan.tx_bytes'][$today] ?? null,
                'peak_today_bps' => $peak ? max($peak) : null,
            ],
            'rb' => $rb,
            'olt' => $olt,
            'olt_traffic' => ['down_bps' => $last['oltport.down_bps'], 'up_bps' => $last['oltport.up_bps'],
                'source' => config('noc.rb.olt_interface') || config('noc.demo') ? 'rb' : null],
            'pppoe' => ['count' => $sessions !== null ? count($sessions) : $last['pppoe.count']],
            'alerts' => $alerts ?: [],
        ];
    }

    public function series(Request $r)
    {
        $group = $r->query('group');
        $range = $r->query('range', '24h');
        abort_unless(isset(self::GROUPS[$group], self::RANGES[$range]), 400, 'Parâmetro inválido');
        $span = self::RANGES[$range];
        $now = time();
        $step = max(config('noc.poll_seconds'), intdiv($span, 360));

        return ['step' => $step] + Store::series(self::GROUPS[$group], $now - $span, $now, $step);
    }

    public function pppoe()
    {
        [$ts, $sessions] = Store::getState('sessions');
        [, $usage] = Store::getState('usage_today');
        $users = $usage['users'] ?? [];
        foreach ($sessions ?? [] as $i => $s) {
            [$sessions[$i]['today_down_bytes'], $sessions[$i]['today_up_bytes']] = $users[$s['user']] ?? [0, 0];
            unset($sessions[$i]['down_bytes'], $sessions[$i]['up_bytes']);
        }

        return ['ts' => $ts, 'sessions' => $sessions ?? []];
    }

    public function onus()
    {
        return Store::getState('onus')[1] ?? [];
    }

    public function usage(Request $r)
    {
        $days = max(1, min(60, (int) $r->query('days', 30)));
        $now = time();
        $off = Store::tzOffset();
        $sum = Store::dailySum(['wan.rx_bytes', 'wan.tx_bytes'], $now - $days * 86400);
        $first = intdiv($now + $off, 86400) - $days + 1;
        $out = [];
        for ($d = $first; $d < $first + $days; $d++) {
            $out[] = ['day' => gmdate('Y-m-d', $d * 86400),
                'rx_bytes' => $sum['wan.rx_bytes'][$d] ?? null, 'tx_bytes' => $sum['wan.tx_bytes'][$d] ?? null];
        }

        return $out;
    }

    public function events(Request $r)
    {
        return Store::events(max(1, min(500, (int) $r->query('limit', 80))));
    }
}
