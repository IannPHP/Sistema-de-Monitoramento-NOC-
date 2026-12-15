<?php

namespace App\Services\Noc;

use App\Models\Device;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Relatórios de consumo: link da RB e clientes PPPoE, somados por dia (tabela noc_usage).
 */
class Report
{
    public const PERIODS = [
        'hoje' => 'Hoje',
        'ontem' => 'Ontem',
        '7d' => 'Últimos 7 dias',
        '30d' => 'Últimos 30 dias',
        'mes' => 'Este mês',
        'mes_anterior' => 'Mês passado',
        'personalizado' => 'Escolher datas',
    ];

    private const MESES = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho',
        'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    /**
     * Converte a escolha de período em datas (AAAA-MM-DD, no fuso do painel).
     *
     * @return array{0: string, 1: string, 2: string} [de, até, nome do período]
     */
    public static function period(?string $p, ?string $de = null, ?string $ate = null): array
    {
        $tz = new DateTimeZone(config('noc.timezone'));
        $today = new DateTimeImmutable('today', $tz);
        $f = fn (DateTimeImmutable $d) => $d->format('Y-m-d');

        switch ($p) {
            case 'hoje':
                return [$f($today), $f($today), 'Hoje, '.self::date($f($today))];
            case 'ontem':
                $y = $today->modify('-1 day');

                return [$f($y), $f($y), 'Ontem, '.self::date($f($y))];
            case '7d':
                return [$f($today->modify('-6 days')), $f($today), 'Últimos 7 dias'];
            case '30d':
                return [$f($today->modify('-29 days')), $f($today), 'Últimos 30 dias'];
            case 'mes_anterior':
                $first = $today->modify('first day of last month');

                return [$f($first), $f($first->modify('last day of this month')), self::month($first)];
            case 'personalizado':
                $valid = fn ($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;
                if ($valid($de) && $valid($ate)) {
                    [$a, $b] = $de <= $ate ? [$de, $ate] : [$ate, $de];
                    $min = $f((new DateTimeImmutable($b, $tz))->modify('-365 days'));
                    $a = max($a, $min);

                    return [$a, $b, self::date($a).' a '.self::date($b)];
                }
                // datas inválidas: cai no mês atual
            default:
                $first = $today->modify('first day of this month');

                return [$f($first), $f($today), self::month($first).' (até hoje)'];
        }
    }

    public static function date(string $day): string
    {
        [$y, $m, $d] = explode('-', $day);

        return "{$d}/{$m}/{$y}";
    }

    private static function month(DateTimeImmutable $d): string
    {
        return ucfirst(self::MESES[(int) $d->format('n')]).' de '.$d->format('Y');
    }

    /** Todos os dias de $de até $ate. */
    public static function days(string $de, string $ate): array
    {
        $out = [];
        for ($d = new DateTimeImmutable($de); $d->format('Y-m-d') <= $ate; $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /** Início e fim (timestamps) do período no fuso do painel. */
    private static function bounds(string $de, string $ate): array
    {
        $tz = new DateTimeZone(config('noc.timezone'));

        return [(new DateTimeImmutable($de, $tz))->getTimestamp(), (new DateTimeImmutable($ate, $tz))->modify('+1 day')->getTimestamp() - 1];
    }

    public static function link(Device $device, string $de, string $ate): array
    {
        $rows = DB::table('noc_usage')->where('device_id', $device->id)->where('kind', 'link')
            ->whereBetween('day', [$de, $ate])->groupBy('day')
            ->selectRaw('day, SUM(down) AS down, SUM(up) AS up, SUM(seconds) AS seconds')->get()->keyBy('day');

        $days = [];
        foreach (self::days($de, $ate) as $day) {
            $r = $rows[$day] ?? null;
            $days[] = ['day' => $day, 'down' => (int) ($r->down ?? 0), 'up' => (int) ($r->up ?? 0), 'seconds' => (int) ($r->seconds ?? 0)];
        }
        $down = array_sum(array_column($days, 'down'));
        $up = array_sum(array_column($days, 'up'));
        $seconds = array_sum(array_column($days, 'seconds'));

        [$t0, $t1] = self::bounds($de, $ate);
        $t1 = min($t1, time());
        $peak = DB::table('noc_samples')->where('key', $device->key('wan.rx_bps'))->whereBetween('ts', [$t0, $t1])
            ->orderByDesc('value')->first(['ts', 'value']);
        $peakUp = DB::table('noc_samples')->where('key', $device->key('wan.tx_bps'))->whereBetween('ts', [$t0, $t1])->max('value');
        $pppMax = DB::table('noc_samples')->where('key', $device->key('pppoe.count'))->whereBetween('ts', [$t0, $t1])->max('value');
        $span = max(1, $t1 - $t0 + 1);

        return [
            'days' => $days,
            'down' => $down, 'up' => $up, 'total' => $down + $up,
            'avg_down_bps' => $seconds ? $down * 8 / $seconds : null,
            'avg_up_bps' => $seconds ? $up * 8 / $seconds : null,
            'peak_down_bps' => $peak ? (float) $peak->value : null,
            'peak_down_ts' => $peak ? (int) $peak->ts : null,
            'peak_up_bps' => $peakUp !== null ? (float) $peakUp : null,
            'pppoe_max' => $pppMax !== null ? (int) $pppMax : null,
            'coverage_pct' => min(100, 100 * $seconds / $span),
            'capacity_bps' => $device->mikrotikConfig()['wan_capacity_mbps'] * 1e6,
            'interface' => $device->mikrotikConfig()['wan_interface'],
        ];
    }

    public static function clients(Device $device, string $de, string $ate): array
    {
        $rows = DB::table('noc_usage')->where('device_id', $device->id)->where('kind', 'cliente')
            ->whereBetween('day', [$de, $ate])
            ->whereNotIn(DB::raw('LOWER(name)'), array_map('mb_strtolower', $device->mikrotikConfig()['ppp_ignore']) ?: [''])
            ->groupBy('name')
            ->selectRaw('name, SUM(down) AS down, SUM(up) AS up, SUM(seconds) AS seconds, COUNT(DISTINCT day) AS days')
            ->orderByRaw('SUM(down) + SUM(up) DESC')->get();

        $total = (int) $rows->sum(fn ($r) => $r->down + $r->up);
        $list = $rows->map(fn ($r) => [
            'name' => $r->name, 'down' => (int) $r->down, 'up' => (int) $r->up, 'total' => (int) ($r->down + $r->up),
            'seconds' => (int) $r->seconds, 'days' => (int) $r->days,
            'share' => $total ? 100 * ($r->down + $r->up) / $total : 0,
        ])->all();

        return ['list' => $list, 'count' => count($list), 'total' => $total,
            'down' => array_sum(array_column($list, 'down')), 'up' => array_sum(array_column($list, 'up'))];
    }

    /** Barras do consumo diário do link (SVG desenhado no servidor, imprime igual à tela). */
    public static function chart(array $days): array
    {
        // períodos longos: agrupa por mês
        if (count($days) > 62) {
            $byMonth = [];
            foreach ($days as $d) {
                $k = substr($d['day'], 0, 7);
                $byMonth[$k] ??= ['day' => $k, 'down' => 0, 'up' => 0];
                $byMonth[$k]['down'] += $d['down'];
                $byMonth[$k]['up'] += $d['up'];
            }
            $items = array_map(fn ($m) => $m + ['label' => substr($m['day'], 5, 2).'/'.substr($m['day'], 2, 2), 'title' => self::month(new DateTimeImmutable($m['day'].'-01'))], array_values($byMonth));
        } else {
            $items = array_map(fn ($d) => $d + ['label' => substr($d['day'], 8, 2).'/'.substr($d['day'], 5, 2), 'title' => self::date($d['day'])], $days);
        }

        $W = 1000; $H = 260; $L = 64; $R = 8; $T = 10; $B = 26;
        $max = max(1, ...array_map(fn ($i) => max($i['down'], $i['up']), $items ?: [['down' => 0, 'up' => 0]]));
        [$step, $unit, $div] = self::niceStep($max);
        $top = $step * ceil($max / $step);
        $plotH = $H - $T - $B;
        $y = fn ($v) => $T + $plotH - $plotH * $v / $top;

        $ticks = [];
        for ($v = 0; $v <= $top + 1; $v += $step) {
            $ticks[] = ['y' => round($y($v), 1), 'label' => self::num($v / $div, $v / $div < 10 && fmod($v / $div, 1) != 0.0 ? 1 : 0).' '.$unit];
        }

        $n = max(1, count($items));
        $slot = ($W - $L - $R) / $n;
        $bw = max(2, min(26, ($slot - 6) / 2));      // largura de cada barra
        $every = (int) ceil($n / 16);                   // quantos rótulos do eixo X pular
        $bars = [];
        foreach ($items as $i => $it) {
            $cx = $L + $slot * ($i + 0.5);
            $bars[] = [
                'down' => self::bar($cx - $bw - 1, $bw, $y($it['down']), $y(0)),
                'up' => self::bar($cx + 1, $bw, $y($it['up']), $y(0)),
                'hit' => ['x' => round($L + $slot * $i, 1), 'w' => round($slot, 1)],
                'label' => $i % $every === 0 ? $it['label'] : null,
                'cx' => round($cx, 1),
                'title' => $it['title'].' · Download '.self::bytes($it['down']).' · Upload '.self::bytes($it['up']),
            ];
        }

        return ['w' => $W, 'h' => $H, 'left' => $L, 'right' => $W - $R, 'base' => round($y(0), 1), 'ticks' => $ticks, 'bars' => $bars];
    }

    /** Caminho SVG de uma barra com a ponta arredondada (4px) e a base reta. */
    private static function bar(float $x, float $w, float $yTop, float $yBase): ?string
    {
        $h = $yBase - $yTop;
        if ($h < 0.5) {
            return null;
        }
        $r = min(4, $w / 2, $h);
        $f = fn ($v) => round($v, 1);

        return "M{$f($x)},{$f($yBase)}V{$f($yTop + $r)}Q{$f($x)},{$f($yTop)} {$f($x + $r)},{$f($yTop)}H{$f($x + $w - $r)}Q{$f($x + $w)},{$f($yTop)} {$f($x + $w)},{$f($yTop + $r)}V{$f($yBase)}Z";
    }

    /** Passo "redondo" (1, 2, 5 × 10^n) do eixo, na unidade que cabe. */
    private static function niceStep(float $max): array
    {
        [$unit, $div] = collect([['TB', 1e12], ['GB', 1e9], ['MB', 1e6], ['KB', 1e3]])->first(fn ($u) => $max >= $u[1]) ?? ['B', 1];
        $raw = $max / 4;
        $mag = 10 ** floor(log10($raw));
        $step = collect([1, 2, 2.5, 5, 10])->map(fn ($m) => $m * $mag)->first(fn ($s) => $s >= $raw);

        return [$step, $unit, $div];
    }

    public static function num(float $v, int $dec = 1): string
    {
        return number_format($v, $dec, ',', '.');
    }

    public static function bytes(?float $v): string
    {
        if ($v === null) {
            return '—';
        }
        foreach ([['TB', 1e12], ['GB', 1e9], ['MB', 1e6], ['KB', 1e3]] as [$u, $d]) {
            if ($v >= $d) {
                $n = $v / $d;

                return self::num($n, $n >= 100 ? 0 : ($n >= 10 ? 1 : 2)).' '.$u;
            }
        }

        return self::num($v, 0).' B';
    }

    public static function bps(?float $v): string
    {
        if ($v === null) {
            return '—';
        }
        foreach ([['Gbps', 1e9], ['Mbps', 1e6], ['Kbps', 1e3]] as [$u, $d]) {
            if ($v >= $d) {
                $n = $v / $d;

                return self::num($n, $n >= 100 ? 0 : 1).' '.$u;
            }
        }

        return self::num($v, 0).' bps';
    }

    public static function duration(int $s): string
    {
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        $m = intdiv($s % 3600, 60);

        return $d ? "{$d}d {$h}h" : ($h ? "{$h}h {$m}min" : "{$m}min");
    }
}
