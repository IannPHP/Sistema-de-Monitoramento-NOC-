<?php

namespace App\Services\Noc;

use App\Models\Check;
use App\Models\Device;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Executa uma verificação de host e devolve o resultado.
 * Tudo só leitura: ping, abrir uma conexão TCP, um GET em HTTP, leituras SNMP.
 */
class CheckRunner
{
    /** contadores SNMP entre uma leitura e outra, por verificação */
    private array $ports = [];

    /**
     * @return array{ok: bool, value: ?float, unit: string, text: string, error: ?string,
     *   metrics: array<string, ?float>, limit: ?string}
     */
    public function run(Check $c, Device $d): array
    {
        try {
            $r = match ($c->type) {
                'ping' => $this->ping($c, $d),
                'tcp' => $this->tcp($c, $d),
                'http' => $this->http($c, $d),
                'snmp_port' => $this->snmpPort($c, $d),
                'snmp_oid' => $this->snmpOid($c, $d),
                default => throw new \RuntimeException("Tipo de verificação desconhecido: {$c->type}"),
            };
        } catch (Throwable $e) {
            $r = ['ok' => false, 'value' => null, 'unit' => '', 'text' => 'falhou', 'error' => $e->getMessage(), 'metrics' => []];
        }

        return $r + ['error' => null, 'limit' => null, 'metrics' => []];
    }

    public function forget(int $checkId): void
    {
        unset($this->ports[$checkId]);
    }

    private static function num(mixed $v): ?float
    {
        return $v === null || $v === '' ? null : (float) $v;
    }

    private function ping(Check $c, Device $d): array
    {
        $p = HiosoOlt::ping($d->host);
        $ok = $p['loss'] < 100;
        $limit = null;
        if ($ok && ($max = self::num($c->p('max_ms'))) !== null && $p['ms'] !== null && $p['ms'] > $max) {
            $limit = sprintf('latência %.1f ms acima de %s ms', $p['ms'], $max);
        }
        if ($ok && ($maxLoss = self::num($c->p('max_loss'))) !== null && $p['loss'] > $maxLoss) {
            $limit = sprintf('perda de %.0f%% acima de %s%%', $p['loss'], $maxLoss);
        }

        return ['ok' => $ok, 'value' => $p['ms'], 'unit' => 'ms',
            'text' => $ok ? sprintf('%.1f ms%s', $p['ms'], $p['loss'] > 0 ? sprintf(' · perda %.0f%%', $p['loss']) : '') : 'sem resposta',
            'error' => $ok ? null : 'Sem resposta ao ping', 'limit' => $limit,
            'metrics' => ['ms' => $p['ms'], 'loss' => $p['loss'], 'up' => $ok ? 1 : 0]];
    }

    private function tcp(Check $c, Device $d): array
    {
        $port = (int) $c->p('port');
        $t = microtime(true);
        $s = @stream_socket_client("tcp://{$d->host}:{$port}", $errno, $err, 5);
        $ms = (microtime(true) - $t) * 1000;
        if (! $s) {
            return ['ok' => false, 'value' => null, 'unit' => 'ms', 'text' => 'fechada',
                'error' => "Porta TCP {$port} não responde".($err ? " ({$err})" : ''), 'metrics' => ['up' => 0]];
        }
        fclose($s);
        $max = self::num($c->p('max_ms'));

        return ['ok' => true, 'value' => $ms, 'unit' => 'ms', 'text' => sprintf('aberta · %.0f ms', $ms),
            'limit' => $max !== null && $ms > $max ? sprintf('resposta em %.0f ms, acima de %s ms', $ms, $max) : null,
            'metrics' => ['ms' => $ms, 'up' => 1]];
    }

    private function http(Check $c, Device $d): array
    {
        $url = (string) $c->p('url', "http://{$d->host}/");
        $t = microtime(true);
        $req = Http::timeout(10)->withHeaders(['User-Agent' => 'PainelNOC/1.0']);
        if ($c->p('insecure')) {
            $req = $req->withoutVerifying();
        }
        $res = $req->get($url);
        $ms = (microtime(true) - $t) * 1000;
        $status = $res->status();
        $ok = $status >= 200 && $status < 400;
        $err = $ok ? null : "O site respondeu HTTP {$status}";
        if ($ok && ($kw = (string) $c->p('keyword', '')) !== '' && ! str_contains($res->body(), $kw)) {
            $ok = false;
            $err = "A página não contém \"{$kw}\"";
        }
        $max = self::num($c->p('max_ms'));

        return ['ok' => $ok, 'value' => $ms, 'unit' => 'ms', 'text' => sprintf('HTTP %d · %.0f ms', $status, $ms), 'error' => $err,
            'limit' => $ok && $max !== null && $ms > $max ? sprintf('resposta em %.0f ms, acima de %s ms', $ms, $max) : null,
            'metrics' => ['ms' => $ms, 'status' => $status, 'up' => $ok ? 1 : 0]];
    }

    private function snmp(Device $d): Snmp
    {
        $s = $d->snmpConfig();

        return new Snmp($s['host'], $s['port'], $s['community']);
    }

    private function snmpPort(Check $c, Device $d): array
    {
        $key = $c->id.'|'.$c->p('interface').'|'.$d->host;
        if (! isset($this->ports[$c->id]) || $this->ports[$c->id][0] !== $key) {
            $this->ports[$c->id] = [$key, new SnmpPort($this->snmp($d), (string) $c->p('interface'))];
        }
        $r = $this->ports[$c->id][1]->poll();
        $cap = (self::num($c->p('capacity_mbps')) ?: $r['speed_mbps']) * 1e6;
        $pct = $cap && $r['rx_bps'] !== null ? 100 * max($r['rx_bps'], $r['tx_bps'] ?? 0) / $cap : null;
        $maxPct = self::num($c->p('max_pct'));
        $txt = $r['up'] ? 'no ar' : 'CAÍDA';
        if ($r['rx_bps'] !== null) {
            $txt .= ' · entrada '.Report::bps($r['rx_bps']).' · saída '.Report::bps($r['tx_bps']);
        }

        return ['ok' => $r['up'], 'value' => $r['rx_bps'], 'unit' => 'bps', 'text' => $txt,
            'error' => $r['up'] ? null : 'Interface '.$c->p('interface').' caída',
            'limit' => $r['up'] && $maxPct !== null && $pct !== null && $pct > $maxPct ? sprintf('uso em %.0f%%, acima de %s%%', $pct, $maxPct) : null,
            'metrics' => ['up' => $r['up'] ? 1 : 0, 'rx_bps' => $r['rx_bps'], 'tx_bps' => $r['tx_bps'], 'rx_bytes' => $r['rx_bytes'], 'tx_bytes' => $r['tx_bytes']],
            'capacity_bps' => $cap ?: null];
    }

    private function snmpOid(Check $c, Device $d): array
    {
        $oid = (string) $c->p('oid');
        $raw = $this->snmp($d)->get([$oid])[$oid] ?? null;
        if ($raw === null) {
            throw new \RuntimeException("O equipamento não tem a OID {$oid}");
        }
        $unit = (string) $c->p('unit', '');
        if (! is_numeric($raw)) {
            return ['ok' => true, 'value' => null, 'unit' => $unit, 'text' => mb_substr((string) $raw, 0, 80), 'metrics' => []];
        }
        $v = (float) $raw * (self::num($c->p('multiplier')) ?? 1);
        $min = self::num($c->p('min'));
        $max = self::num($c->p('max'));
        $fmt = fn ($x) => Report::num($x, abs($x) < 100 && fmod($x, 1) != 0.0 ? 1 : 0);
        $limit = null;
        if ($max !== null && $v > $max) {
            $limit = "{$fmt($v)} {$unit} acima de {$fmt($max)} {$unit}";
        } elseif ($min !== null && $v < $min) {
            $limit = "{$fmt($v)} {$unit} abaixo de {$fmt($min)} {$unit}";
        }

        return ['ok' => true, 'value' => $v, 'unit' => $unit, 'text' => trim($fmt($v).' '.$unit), 'limit' => $limit, 'metrics' => ['value' => $v]];
    }
}
