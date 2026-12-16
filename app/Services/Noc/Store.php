<?php

namespace App\Services\Noc;

use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Leitura e gravação das métricas, eventos e estado no banco.
 */
class Store
{
    public static function writeSamples(int $ts, array $values): void
    {
        $rows = [];
        foreach ($values as $key => $value) {
            if ($value !== null && is_numeric($value)) {
                $rows[] = ['ts' => $ts, 'key' => $key, 'value' => (float) $value];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('noc_samples')->insert($chunk);
        }
    }

    public static function addEvent(string $level, string $source, string $message, ?int $ts = null): void
    {
        DB::table('noc_events')->insert([
            'ts' => $ts ?? time(),
            'level' => $level,
            'source' => mb_substr($source, 0, 64),
            'message' => mb_substr($message, 0, 255),
        ]);
    }

    public static function setState(string $name, mixed $data, ?int $ts = null): void
    {
        DB::table('noc_state')->upsert(
            [['name' => $name, 'ts' => $ts ?? time(), 'data' => json_encode($data)]],
            ['name'],
            ['ts', 'data'],
        );
    }

    /** @return array{0: ?int, 1: mixed} [ts, data] */
    public static function getState(string $name): array
    {
        $row = DB::table('noc_state')->where('name', $name)->first();

        return $row ? [(int) $row->ts, json_decode($row->data, true)] : [null, null];
    }

    /**
     * Série agregada em blocos de $step segundos.
     *
     * @return array{ts: int[], series: array<int, array<int, ?float>>}
     */
    public static function series(array $keys, int $start, int $end, int $step, string $agg = 'avg'): array
    {
        $fn = ['avg' => 'AVG', 'max' => 'MAX', 'sum' => 'SUM'][$agg];
        $first = $start - ($start % $step);
        $ts = [];
        for ($t = $first; $t <= $end; $t += $step) {
            $ts[] = $t;
        }
        $index = array_flip($ts);
        $series = [];
        foreach ($keys as $key) {
            $vals = array_fill(0, count($ts), null);
            $rows = DB::select(
                "SELECT (ts - (ts % ?)) AS b, {$fn}(value) AS v FROM noc_samples
                 WHERE key = ? AND ts BETWEEN ? AND ? GROUP BY b",
                [$step, $key, $start, $end],
            );
            foreach ($rows as $r) {
                if (isset($index[(int) $r->b])) {
                    $vals[$index[(int) $r->b]] = $r->v === null ? null : (float) $r->v;
                }
            }
            $series[] = $vals;
        }

        return ['ts' => $ts, 'series' => $series];
    }

    /** Último valor gravado de cada métrica (até $maxAge segundos atrás). */
    public static function latest(array $keys, int $maxAge): array
    {
        $out = [];
        foreach ($keys as $key) {
            $v = DB::table('noc_samples')->where('key', $key)->where('ts', '>=', time() - $maxAge)
                ->orderByDesc('ts')->value('value');
            $out[$key] = $v === null ? null : (float) $v;
        }

        return $out;
    }

    /** Dia (AAAA-MM-DD) no fuso do painel. */
    public static function localDay(int $ts): string
    {
        return (new \DateTime('@'.$ts))->setTimezone(new DateTimeZone(config('noc.timezone')))->format('Y-m-d');
    }

    public static function tzOffset(): int
    {
        return (new DateTimeZone(config('noc.timezone')))->getOffset(new \DateTime('now'));
    }

    /** Soma por dia local. @return array<string, array<int, float>> chave => [dia => soma] */
    public static function dailySum(array $keys, int $since): array
    {
        $off = self::tzOffset();
        $out = [];
        foreach ($keys as $key) {
            $rows = DB::select(
                'SELECT ((ts + ?) / 86400) AS d, SUM(value) AS v FROM noc_samples WHERE key = ? AND ts >= ? GROUP BY d',
                [$off, $key, $since],
            );
            $out[$key] = [];
            foreach ($rows as $r) {
                $out[$key][(int) $r->d] = (float) $r->v;
            }
        }

        return $out;
    }

    /**
     * Soma consumo do dia na tabela noc_usage.
     *
     * @param  array<int, array{kind: string, name: string, down: int, up: int, seconds?: int}>  $rows
     */
    public static function addUsage(int $deviceId, string $day, array $rows): void
    {
        $data = [];
        foreach ($rows as $r) {
            $down = max(0, (int) ($r['down'] ?? 0));
            $up = max(0, (int) ($r['up'] ?? 0));
            $sec = max(0, (int) ($r['seconds'] ?? 0));
            if ($down + $up + $sec === 0) {
                continue;
            }
            $data[] = ['device_id' => $deviceId, 'day' => $day, 'kind' => $r['kind'],
                'name' => mb_substr($r['name'], 0, 120), 'down' => $down, 'up' => $up, 'seconds' => $sec];
        }
        foreach (array_chunk($data, 200) as $chunk) {
            DB::table('noc_usage')->upsert($chunk, ['device_id', 'day', 'kind', 'name'], [
                'down' => DB::raw('noc_usage.down + excluded.down'),
                'up' => DB::raw('noc_usage.up + excluded.up'),
                'seconds' => DB::raw('noc_usage.seconds + excluded.seconds'),
            ]);
        }
    }

    public static function events(int $limit = 80): array
    {
        return DB::table('noc_events')->orderByDesc('ts')->orderByDesc('id')->limit($limit)
            ->get(['ts', 'level', 'source', 'message'])
            ->map(fn ($e) => (array) $e)->all();
    }

    public static function prune(int $days): void
    {
        $cut = time() - $days * 86400;
        DB::table('noc_samples')->where('ts', '<', $cut)->delete();
        DB::table('noc_events')->where('ts', '<', $cut)->delete();
        Alarms::prune($days);
    }
}
