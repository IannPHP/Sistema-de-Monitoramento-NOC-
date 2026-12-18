<?php

namespace App\Services\Noc;

use App\Models\Device;
use Illuminate\Support\Collection;

/**
 * Monta o mapa de topologia a partir do que já está cadastrado: internet e links em cima, a RB no meio,
 * portas acompanhadas, OLT, equipamentos (ping) e hosts embaixo, cada um ligado ao que é monitorado.
 */
class MapBuilder
{
    public const W = 1600;

    /** Ícone pelo nome (quando não foi escolhido na Administração). */
    public static function guessIcon(string $name, string $default = 'roteador'): string
    {
        $n = mb_strtolower($name);
        $rules = [
            'starlink' => 'starlink', 'satel' => 'satelite', 'c[aâ]mera|cam\b|ipcam' => 'camera', 'dvr|nvr' => 'dvr',
            'olt' => 'olt', 'onu|ont\b|huawei|zte' => 'onu', 'cto|caixa' => 'cto', 'switch|\bsw\b' => 'switch',
            'deco|wi-?fi|mesh' => 'wifi', '\bap\b|access ?point|unifi' => 'ap', 'r[aá]dio|ptp|enlace|airfiber|litebeam|powerbeam' => 'radio',
            'torre' => 'torre', 'servidor|server' => 'servidor', 'firewall|pfsense|fortigate' => 'firewall',
            'nobreak|ups|bateria' => 'nobreak', 'rack|datacenter|pop' => 'rack', 'pr[eé]dio' => 'predio', 'tv' => 'tv', 'impressora' => 'impressora',
            'pc|computador|desktop' => 'computador', 'notebook|laptop' => 'notebook', 'celular|phone' => 'celular',
            'tp-?link|rb\d|mikrotik|roteador|gateway|router' => 'roteador', 'link|internet|operadora|interline|claro|tim|vivo|oi\b' => 'provedor',
        ];
        foreach ($rules as $re => $icon) {
            if (preg_match('/'.$re.'/u', $n)) {
                return $icon;
            }
        }

        return $default;
    }

    /** Distribui $n itens em linhas equilibradas de até $per; linhas pares deslocadas meia casa para as linhas até a RB não passarem por cima de outro host. */
    private static function row(int $n, int $y, int $per = 8, int $gapY = 150): array
    {
        $out = [];
        if ($n < 1) {
            return $out;
        }
        $rows = (int) ceil($n / $per);
        $per = (int) ceil($n / $rows);
        for ($i = 0; $i < $n; $i++) {
            $r = intdiv($i, $per);
            $inRow = min($per, $n - $r * $per);
            $col = $i % $per;
            $x = $r % 2 ? self::W * ($col + 1.5) / ($inRow + 2) : self::W * ($col + 1) / ($inRow + 1);
            $out[] = [(int) round($x), $y + $r * $gapY];
        }

        return $out;
    }

    public static function fromRb(?Device $rb, Collection $hosts): array
    {
        $nodes = [];
        $links = [];
        $link = function (string $a, string $b, string $traffic = '') use (&$links) {
            $links[] = array_filter(['id' => 'l'.count($links), 'a' => $a, 'b' => $b, 'traffic' => $traffic]);
        };
        $y = 110;
        if ($rb) {
            $icons = (array) $rb->opt('item_icons', []);
            $wan = (string) $rb->opt('wan_interface', 'ether1');
            $wanName = (string) ($rb->opt('wan_name') ?: 'Internet');
            // linha de cima: link principal e links extras (cada um vira uma "nuvem"/operadora ligada na RB)
            $extras = array_slice(Device::labeled((string) $rb->opt('extra_links', '')), 0, Device::LINK_MAX);
            $top = self::row(1 + count($extras), $y);
            $nodes[] = ['id' => 'wan', 'x' => $top[0][0], 'y' => $top[0][1], 'icon' => $icons['l:'.$wan] ?? self::guessIcon($wanName, 'nuvem'),
                'label' => $wanName, 'ref' => 'wan', 'port' => $wan];
            foreach ($extras as $i => [$name, $iface]) {
                $id = 'x'.$i;
                $nodes[] = ['id' => $id, 'x' => $top[$i + 1][0], 'y' => $top[$i + 1][1], 'icon' => $icons['l:'.$iface] ?? self::guessIcon($name, 'provedor'),
                    'label' => $name, 'ref' => 'link:'.$iface, 'port' => $iface];
            }
            $y = 370;
            $nodes[] = ['id' => 'rb', 'x' => self::W / 2, 'y' => $y, 'icon' => 'roteador', 'label' => $rb->name, 'ref' => 'rb', 'ip' => ''];
            $link('wan', 'rb', 'wan');
            foreach ($extras as $i => [, $iface]) {
                $link('x'.$i, 'rb', 'link:'.$iface);
            }
            // segunda linha: OLT e portas acompanhadas
            $mid = [];
            if ($rb->opt('olt_interface') || $rb->opt('olt_ping_ip')) {
                $mid[] = ['id' => 'olt', 'icon' => 'olt', 'label' => 'OLT', 'ref' => 'olt', 'ip' => (string) $rb->opt('olt_ping_ip', '')];
            }
            foreach (array_slice(Device::labeled((string) $rb->opt('port_targets', '')), 0, Device::PORT_MAX) as $i => [$name, $iface]) {
                $mid[] = ['id' => 'p'.$i, 'icon' => $icons['p:'.$iface] ?? self::guessIcon($name, 'porta'), 'label' => $name, 'ref' => 'port:'.$iface, 'port' => $iface];
            }
            $y = 630;
            foreach (self::row(count($mid), $y) as $i => [$x, $yy]) {
                $nodes[] = $mid[$i] + ['x' => $x, 'y' => $yy];
                $link('rb', $mid[$i]['id'], $mid[$i]['ref'] === 'olt' ? ($rb->opt('olt_interface') ? 'olt' : '') : $mid[$i]['ref']);
                $y = $yy;
            }
            // embaixo: equipamentos que a RB pinga (faixas CIDR ficam de fora, são só consumo)
            $eq = array_values(array_filter(array_slice(Device::labeled((string) $rb->opt('equip_targets', '')), 0, Device::EQUIP_MAX),
                fn ($e) => ! str_contains($e[1], '/')));
            $y += $mid ? 200 : 0;
            foreach (self::row(count($eq), $y, 9, 140) as $i => [$x, $yy]) {
                [$name, $ip] = $eq[$i];
                $nodes[] = ['id' => 'e'.$i, 'x' => $x, 'y' => $yy, 'icon' => $icons['e:'.$ip] ?? self::guessIcon($name), 'label' => $name, 'ref' => 'equip:'.$ip, 'ip' => $ip];
                $link('rb', 'e'.$i);
                $y = $yy;
            }
            $y += $eq ? 170 : 0;
        }
        // hosts (Novo host): ligados na RB
        foreach (self::row($hosts->count(), max($y, 110), 8, 140) as $i => [$x, $yy]) {
            $h = $hosts->values()[$i];
            $nodes[] = ['id' => 'h'.$h->id, 'x' => $x, 'y' => $yy, 'icon' => $h->panel()['icon'] ?? self::guessIcon($h->name, 'servidor'),
                'label' => $h->name, 'ref' => 'host:'.$h->id, 'ip' => (string) $h->host];
            if ($rb) {
                $link('rb', 'h'.$h->id);
            }
            $y = $yy;
        }
        $nodes = array_map(fn ($n) => array_filter($n, fn ($v) => $v !== '' && $v !== null), $nodes);

        return ['w' => self::W, 'h' => max(900, $y + 140), 'nodes' => $nodes, 'links' => $links];
    }
}
