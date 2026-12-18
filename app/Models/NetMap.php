<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Mapa de topologia: data = {w, h, nodes: [{id, x, y, icon, label, ref, ip, port, color}],
 * links: [{id, a, b, label, color, cap, ...}], legend: [{id, name, color, desc, cond, val, on}]}.
 */
class NetMap extends Model
{
    protected $table = 'noc_maps';

    protected $fillable = ['name', 'data', 'position'];

    protected $casts = ['data' => 'array'];

    public const NODE_MAX = 300;

    public const LINK_MAX = 600;

    public const PTS_MAX = 20;

    public const BOX_FIELDS = ['speed', 'tx', 'rx', 'down', 'up'];

    public const LEGEND_MAX = 20;

    /** Condições da legenda: down/up/unk pela situação; sat (% da capacidade), loss (%), lat (ms) e bps (Mbps) pelo valor; none = só cor. */
    public const CONDS = ['none', 'down', 'up', 'unk', 'sat', 'loss', 'lat', 'bps'];

    /** Legenda de um mapa novo (o Jose Ian muda, apaga e cria outras em Editar mapa → Legenda). */
    public const DEFAULT_LEGEND = [
        ['id' => 'down', 'name' => 'Caiu', 'color' => '#ff4d4f', 'desc' => 'Sem resposta ou porta/link DOWN', 'cond' => 'down', 'val' => 0, 'on' => 'all'],
        ['id' => 'sat', 'name' => '90% da capacidade', 'color' => '#ff8c1a', 'desc' => 'Tráfego perto do limite do link', 'cond' => 'sat', 'val' => 90, 'on' => 'all'],
        ['id' => 'loss', 'name' => 'Perda de pacotes', 'color' => '#ffd23f', 'desc' => 'Ping com perda', 'cond' => 'loss', 'val' => 5, 'on' => 'all'],
        ['id' => 'lat', 'name' => 'Latência alta', 'color' => '#c77dff', 'desc' => 'Ping demorando', 'cond' => 'lat', 'val' => 100, 'on' => 'all'],
        ['id' => 'up', 'name' => 'No ar', 'color' => '#4fb8f5', 'desc' => 'Funcionando normal', 'cond' => 'up', 'val' => 0, 'on' => 'all'],
        ['id' => 'unk', 'name' => 'Sem monitoramento', 'color' => '#5b6575', 'desc' => 'Sem leitura', 'cond' => 'unk', 'val' => 0, 'on' => 'all'],
    ];

    /** Legenda limpa: cor #rrggbb, condição conhecida, valor numérico. Ausente = a padrão. */
    public static function cleanLegend(mixed $raw): array
    {
        if (! is_array($raw)) {
            return self::DEFAULT_LEGEND;
        }
        $txt = fn ($v, $n) => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/u', '', (string) $v)), 0, $n);
        $out = [];
        foreach (array_slice(array_values($raw), 0, self::LEGEND_MAX) as $i => $e) {
            if (! is_array($e) || ! self::color($e['color'] ?? null)) {
                continue;
            }
            $id = preg_match('/^[A-Za-z0-9_\-]{1,30}$/', (string) ($e['id'] ?? '')) ? (string) $e['id'] : 'c'.$i;
            if (isset($out[$id])) {
                $id .= '_'.$i;
            }
            $cond = in_array($e['cond'] ?? null, self::CONDS, true) ? $e['cond'] : 'none';
            $out[$id] = ['id' => $id, 'name' => $txt($e['name'] ?? '', 40) ?: 'Cor', 'color' => strtolower($e['color']),
                'desc' => $txt($e['desc'] ?? '', 80), 'cond' => $cond,
                'val' => is_numeric($e['val'] ?? null) ? max(0, min(1e7, round((float) $e['val'], 2))) : 0,
                'on' => in_array($e['on'] ?? null, ['all', 'links', 'hosts'], true) ? $e['on'] : 'all'];
        }

        return array_values($out);
    }

    private static function color(mixed $c): ?string
    {
        return is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : null;
    }

    /** Limpa o que veio do navegador: só campos conhecidos, tamanhos limitados, linhas só entre hosts que existem. */
    public static function clean(array $raw): array
    {
        $txt = fn ($v, $n) => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/u', '', (string) $v)), 0, $n);
        $w = max(600, min(6000, (int) ($raw['w'] ?? 1600)));
        $h = max(400, min(6000, (int) ($raw['h'] ?? 900)));
        $nodes = [];
        foreach (array_slice((array) ($raw['nodes'] ?? []), 0, self::NODE_MAX) as $n) {
            if (! is_array($n) || ! preg_match('/^[A-Za-z0-9_\-]{1,40}$/', (string) ($n['id'] ?? '')) || isset($nodes[$n['id']])) {
                continue;
            }
            $icon = in_array($n['icon'] ?? null, Device::ICONS, true) ? $n['icon'] : 'roteador';
            $ref = $txt($n['ref'] ?? '', 120);
            if ($ref !== '' && ! preg_match('/^(rb|wan|olt|link:.+|port:.+|equip:.+|host:\d+|ping:.+)$/u', $ref)) {
                $ref = '';
            }
            $nodes[$n['id']] = array_filter([
                'id' => (string) $n['id'],
                'x' => max(0, min($w, (int) round((float) ($n['x'] ?? 0)))),
                'y' => max(0, min($h, (int) round((float) ($n['y'] ?? 0)))),
                'icon' => $icon,
                'label' => $txt($n['label'] ?? '', 40),
                'ref' => $ref,
                'ip' => $txt($n['ip'] ?? '', 80),
                'port' => $txt($n['port'] ?? '', 60),
                'color' => self::color($n['color'] ?? null) ?? '',
            ], fn ($v) => $v !== '');
        }
        $links = [];
        $seen = [];
        foreach (array_slice((array) ($raw['links'] ?? []), 0, self::LINK_MAX) as $l) {
            $a = (string) ($l['a'] ?? '');
            $b = (string) ($l['b'] ?? '');
            $pair = $a < $b ? "$a|$b" : "$b|$a";
            if (! is_array($l) || $a === $b || ! isset($nodes[$a], $nodes[$b]) || isset($seen[$pair])) {
                continue;
            }
            $seen[$pair] = true;
            // dobras da linha (como no Zabbix) e tráfego mostrado nela
            $pts = [];
            foreach (array_slice(array_values((array) ($l['pts'] ?? [])), 0, self::PTS_MAX) as $p) {
                if (is_array($p) && isset($p[0], $p[1]) && is_numeric($p[0]) && is_numeric($p[1])) {
                    $pts[] = [max(-$w, min(2 * $w, (int) round($p[0]))), max(-$h, min(2 * $h, (int) round($p[1])))];
                }
            }
            $traffic = $txt($l['traffic'] ?? '', 100);
            if (! preg_match('/^(wan|olt|link:.+|port:.+|equip:.+)$/u', $traffic)) {
                $traffic = '';
            }
            // quadro do tráfego: o que mostra, largura, tamanho do texto e deslocamento do meio da linha
            $show = isset($l['show']) && is_array($l['show']) ? array_values(array_intersect(self::BOX_FIELDS, $l['show'])) : null;
            $bw = (int) ($l['bw'] ?? 0);
            $bs = (int) ($l['bs'] ?? 100);
            $bo = isset($l['bo'][0], $l['bo'][1]) && is_numeric($l['bo'][0]) && is_numeric($l['bo'][1])
                ? [max(-3000, min(3000, (int) round($l['bo'][0]))), max(-3000, min(3000, (int) round($l['bo'][1])))] : [];
            $links[] = array_filter(['id' => 'l'.count($links), 'a' => $a, 'b' => $b, 'label' => $txt($l['label'] ?? '', 40),
                'pts' => $pts, 'traffic' => $traffic, 'speed' => $txt($l['speed'] ?? '', 20),
                'bw' => $bw >= 40 ? min(600, $bw) : '', 'bs' => $bs !== 100 ? max(60, min(250, $bs)) : '',
                'bo' => $bo === [0, 0] ? [] : $bo, 'color' => self::color($l['color'] ?? null) ?? '',
                'cap' => is_numeric($l['cap'] ?? null) && $l['cap'] > 0 ? min(10000000, round((float) $l['cap'], 2)) : ''], fn ($v) => $v !== '' && $v !== []);
            if ($show !== null && $traffic !== '') {
                $links[count($links) - 1]['show'] = $show;
            }
        }

        return ['w' => $w, 'h' => $h, 'nodes' => array_values($nodes), 'links' => $links, 'legend' => self::cleanLegend($raw['legend'] ?? null)];
    }
}
