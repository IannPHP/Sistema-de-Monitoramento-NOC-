<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Mapa de topologia: data = {w, h, nodes: [{id, x, y, icon, label, ref, ip, port}], links: [{id, a, b, label}]}. */
class NetMap extends Model
{
    protected $table = 'noc_maps';

    protected $fillable = ['name', 'data', 'position'];

    protected $casts = ['data' => 'array'];

    public const NODE_MAX = 300;

    public const LINK_MAX = 600;

    public const PTS_MAX = 20;

    public const BOX_FIELDS = ['speed', 'tx', 'rx', 'down', 'up'];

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
                'bo' => $bo === [0, 0] ? [] : $bo], fn ($v) => $v !== '' && $v !== []);
            if ($show !== null && $traffic !== '') {
                $links[count($links) - 1]['show'] = $show;
            }
        }

        return ['w' => $w, 'h' => $h, 'nodes' => array_values($nodes), 'links' => $links];
    }
}
