<?php

namespace App\Http\Controllers;

use App\Models\Alarm;
use App\Models\Device;
use App\Services\Noc\MikrotikRunner;
use App\Services\Noc\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * API JSON consumida pelo painel (public/noc/app.js).
 * ?rb=<id> escolhe a RB e ?olt=<id> a OLT; sem eles, usa a primeira ativa de cada tipo.
 */
class NocApiController extends Controller
{
    private const RANGES = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '30d' => 2592000];

    /** grupo do gráfico => [tipo de equipamento, métricas] */
    private const GROUPS = [
        'wan' => ['mikrotik', ['wan.rx_bps', 'wan.tx_bps']],
        'pppoe' => ['mikrotik', ['pppoe.count']],
        'olt' => ['mikrotik', ['oltport.down_bps', 'oltport.up_bps']],
        'onu' => ['hioso', ['olt.onu_online']],
        'ping' => ['hioso', ['olt.ping_ms']],
        'rb' => ['mikrotik', ['rb.cpu', 'rb.mem_pct']],
    ];

    private function device(Request $r, string $type): ?Device
    {
        $param = $type === 'mikrotik' ? 'rb' : 'olt';
        $q = Device::where('type', $type)->where('active', true);
        if ($id = $r->integer($param)) {
            return (clone $q)->find($id) ?? $q->orderBy('id')->first();
        }

        return $q->orderBy('id')->first();
    }

    public function devices()
    {
        return Device::where('active', true)->orderBy('type')->orderBy('name')->get(['id', 'name', 'type']);
    }

    /** Contagem do sino do topo: igual ao menu (alarmes ativos sem reconhecimento). */
    private function alarmBadge(): array
    {
        $open = Alarm::whereNull('resolved_at')->whereNull('acked_at');
        $count = (clone $open)->count();

        return ['count' => $count, 'crit' => $count > 0 && (clone $open)->whereIn('level', ['critico', 'desastre'])->exists()];
    }

    public function overview(Request $r)
    {
        $now = time();
        $poll = config('noc.poll_seconds');
        $rbDev = $this->device($r, 'mikrotik');
        $oltDev = $this->device($r, 'hioso');
        [, $alerts] = Store::getState('alerts');
        $others = Device::where('type', 'host')->where('active', true)->with('checks')->orderBy('name')->get()
            ->sortBy(fn (Device $d) => sprintf('%05d', $d->panel()['order'] + 1000))->values();
        $ids = array_merge([$rbDev?->id, $oltDev?->id], $others->pluck('id')->all());
        $alerts = array_values(array_filter($alerts ?: [], fn ($a) => in_array($a['device_id'] ?? null, $ids)));

        $out = [
            'client' => config('noc.client_name'),
            'now' => $now,
            'poll_seconds' => $poll,
            'age' => null,
            'wan' => ['interface' => null, 'up' => null],
            'rb' => null,
            'rb_device' => $rbDev?->only(['id', 'name']),
            'olt' => null,
            'olt_device' => $oltDev?->only(['id', 'name']),
            'olt_traffic' => ['source' => null],
            'pppoe' => ['count' => null],
            // o que existe nesta rede: numa casa ou empresa sem OLT nem servidor PPPoE, essas partes somem do painel
            'features' => ['olt' => (bool) $oltDev, 'pppoe' => false],
            'alerts' => $alerts,
            'alarms' => $this->alarmBadge(),
            'others' => $others->map(fn (Device $d) => $this->other($d, $now, $poll))->all(),
            // layout do painel (Editar layout): ordem, informações de cada quadro e blocos escondidos
            'layout' => Store::getState('ui.layout')[1],
            'colors' => (object) (Store::getState('ui.colors')[1] ?: []),
            'can_edit' => (bool) $r->user()?->canManageDevices(),
        ];

        if ($rbDev) {
            $k = fn ($n) => $rbDev->key($n);
            [$rbTs, $rb] = Store::getState($k('rb'));
            [, $sessions] = Store::getState($k('sessions'));
            $keys = ['wan.rx_bps', 'wan.tx_bps', 'oltport.down_bps', 'oltport.up_bps', 'pppoe.count', 'pppoe.offline'];
            $last = Store::latest(array_map($k, $keys), $poll * 4);
            $v = fn ($n) => $last[$k($n)] ?? null;

            $off = Store::tzOffset();
            $midnight = $now - (($now + $off) % 86400);
            $today = intdiv($now + $off, 86400);
            $sum = Store::dailySum([$k('wan.rx_bytes'), $k('wan.tx_bytes')], $midnight);
            $peak = array_filter(Store::series([$k('wan.rx_bps')], $midnight, $now, 86400 * 2, 'max')['series'][0], fn ($x) => $x !== null);
            $stale = ! $rbTs || $now - $rbTs > $poll * 4;

            $out['age'] = $rbTs ? $now - $rbTs : null;
            $out['rb'] = $rb;
            [, $lping] = Store::getState($k('link_ping'));
            $lping = $lping ?: [];
            $out['wan'] = [
                'interface' => $rbDev->opt('wan_interface', 'ether1'),
                'label' => $rbDev->opt('wan_name'),
                'tag' => $rbDev->opt('wan_tag') ?: 'PRINCIPAL',
                'icon' => $rbDev->mikrotikConfig()['icons']['l:'.$rbDev->opt('wan_interface', 'ether1')] ?? null,
                'up' => $rb && ! $stale ? (bool) ($rb['wan_up'] ?? false) : null,
                'link_rate' => $rb['link_rate'] ?? null,
                'pppoe' => $stale ? null : ($rb['wan_pppoe'] ?? null),
                'ping' => $stale ? null : ($lping['L0'] ?? null),
                'capacity_bps' => (float) $rbDev->opt('wan_capacity_mbps', 1000) * 1e6,
                'rx_bps' => $v('wan.rx_bps'), 'tx_bps' => $v('wan.tx_bps'),
                'today_rx_bytes' => $sum[$k('wan.rx_bytes')][$today] ?? null,
                'today_tx_bytes' => $sum[$k('wan.tx_bytes')][$today] ?? null,
                'peak_today_bps' => $peak ? max($peak) : null,
            ];
            $out['olt_traffic'] = ['down_bps' => $v('oltport.down_bps'), 'up_bps' => $v('oltport.up_bps'),
                'source' => $rbDev->opt('olt_interface') ? 'rb' : null,
                'ports' => $stale ? [] : ($rb['olt_ports'] ?? [])];
            [, $ping] = Store::getState($k('ping'));
            $out['rbping'] = $stale ? [] : array_values(array_filter($ping ?: [], fn ($p) => in_array($p['target'], $rbDev->mikrotikConfig()['ping_targets'], true)));
            $out['olt_ping'] = $stale ? null : ($rb['olt_ping'] ?? null);
            $out['rbping_targets'] = $rbDev->mikrotikConfig()['ping_targets'];
            $out['rbping_labels'] = array_column($rbDev->mikrotikConfig()['ping_list'], 0);
            $out['pppoe'] = ['count' => $sessions !== null && ! $stale ? count($sessions) : $v('pppoe.count'),
                'offline' => $v('pppoe.offline')];
            [, $equip] = Store::getState($k('equip'));
            $labels = array_column($rbDev->mikrotikConfig()['equip_list'], 0, 1);
            // nome sempre o do cadastro (renomear aparece na hora, sem esperar a coleta)
            $icons = $rbDev->mikrotikConfig()['icons'];
            $out['equip'] = $stale ? [] : array_values(array_map(fn ($e) => ['label' => $labels[$e['target']], 'icon' => $icons['e:'.$e['target']] ?? null] + $e,
                array_filter($equip ?: [], fn ($e) => isset($labels[$e['target']]))));
            [, $ports] = Store::getState($k('ports'));
            $plabels = array_column($rbDev->mikrotikConfig()['port_list'], 0, 1);
            $out['ports'] = $stale ? [] : array_values(array_map(fn ($p) => ['label' => $plabels[$p['interface']], 'icon' => $icons['p:'.$p['interface']] ?? null] + $p,
                array_filter($ports ?: [], fn ($p) => isset($plabels[$p['interface']]))));
            [, $links] = Store::getState($k('links'));
            $lpByIface = array_column(array_values($lping), null, 'interface');
            $llabels = array_column($rbDev->mikrotikConfig()['link_list'], 0, 1);
            // etiqueta de cada link (PRINCIPAL, BACKUP 1...): o Jose Ian escolhe na Administração; vazio = padrão pela ordem
            $tags = (array) ($rbDev->opt('link_tags') ?: []);
            $lorder = array_flip(array_keys($llabels));
            $out['links'] = array_values(array_map(fn ($l) => ['label' => $llabels[$l['interface']], 'icon' => $icons['l:'.$l['interface']] ?? null,
                'tag' => ($tags[$l['interface']] ?? '') !== '' ? $tags[$l['interface']] : 'BACKUP '.(($lorder[$l['interface']] ?? 0) + 1),
                'ping' => $stale ? null : ($lpByIface[$l['interface']] ?? null),
                'running' => $stale ? null : $l['running']] + $l,
                array_filter($links ?: [], fn ($l) => isset($llabels[$l['interface']]))));
            $out['interfaces'] = $rb['interfaces'] ?? [];
            // minigráfico dos últimos 30 min em cada linha do quadro (latência do equipamento, download da porta)
            $spark = function (array $list, string $metric) use ($k, $now) {
                if (! $list) {
                    return $list;
                }
                $s = Store::series(array_map(fn ($x) => $k(sprintf($metric, $x['key'])), $list), $now - 1800, $now, 60)['series'];
                foreach ($list as $i => &$x) {
                    $x['spark'] = array_map(fn ($v) => $v === null ? null : round($v, 2), $s[$i]);
                }

                return $list;
            };
            $out['equip'] = $spark($out['equip'], 'equip.%s.rtt');
            // consumo de hoje por equipamento (fila simples do IP na RB)
            $today = \Illuminate\Support\Facades\DB::table('noc_usage')->where('device_id', $rbDev->id)
                ->where('day', Store::localDay($now))->where('kind', 'equipamento')->get(['name', 'down', 'up'])->keyBy('name');
            foreach ($out['equip'] as &$e) {
                $u = $today[$e['target']] ?? null;
                $e['today_down'] = $u ? (int) $u->down : null;
                $e['today_up'] = $u ? (int) $u->up : null;
            }
            unset($e);
            // consumo de hoje de cada link extra
            $xl = \Illuminate\Support\Facades\DB::table('noc_usage')->where('device_id', $rbDev->id)
                ->where('day', Store::localDay($now))->where('kind', 'xlink')->get(['name', 'down', 'up'])->keyBy('name');
            foreach ($out['links'] as &$l) {
                $u = $xl[$l['interface']] ?? null;
                $l['today_rx_bytes'] = $u ? (int) $u->down : null;
                $l['today_tx_bytes'] = $u ? (int) $u->up : null;
                unset($l['rx_bytes'], $l['tx_bytes']);
            }
            unset($l);
            $out['ports'] = $spark($out['ports'], 'port.%s.tx_bps');
            [, $known] = Store::getState($k('ppp_known'));
            $out['features']['pppoe'] = ! empty($known) || ($out['pppoe']['count'] ?? 0) > 0;
            $out['features']['olt'] = $out['features']['olt'] || $rbDev->opt('olt_interface') || $rbDev->opt('olt_ping_ip');
        }

        if ($oltDev) {
            [$oltTs, $olt] = Store::getState($oltDev->key('olt'));
            $olt = $olt ?: [];
            if (! $oltTs || $now - $oltTs > max($poll * 4, 60)) {
                $olt['up'] = null;
            }
            $out['olt'] = $olt + [
                'name' => $oltDev->name, 'host' => $oltDev->host,
                'weak_dbm' => (float) $oltDev->opt('weak_dbm', -27),
                'telnet_age' => isset($olt['telnet_ts']) ? $now - $olt['telnet_ts'] : null,
            ];
        }

        return $out;
    }

    /** Situação de um host e de cada verificação dele. */
    private function other(Device $d, int $now, int $poll): array
    {
        [, $state] = Store::getState($d->key('checks'));
        $checks = [];
        foreach ($d->checks->where('active', true) as $c) {
            $st = $state[$c->id] ?? null;
            $stale = ! $st || $now - $st['ts'] > max($c->interval_s * 3, $poll * 4);
            $checks[] = [
                'id' => $c->id, 'name' => $c->name, 'type' => $c->type, 'category' => $c->category,
                // ok: true/false; null = ainda sem leitura recente
                'ok' => $stale ? null : (bool) $st['ok'],
                'text' => $stale ? ($st ? 'sem leitura recente' : 'aguardando a primeira leitura') : ($st['ok'] ? $st['text'] : ($st['error'] ?? $st['text'])),
                'limit' => $stale ? null : ($st['limit'] ?? null),
                'value' => $stale ? null : ($st['value'] ?? null), 'unit' => $st['unit'] ?? null,
            ];
        }
        $chart = self::hostChart($d);
        $known = array_filter(array_column($checks, 'ok'), fn ($x) => $x !== null);

        return [
            'id' => $d->id, 'name' => $d->name, 'type' => $d->type, 'host' => $d->host,
            // host no ar se todas as verificações com leitura passaram
            'up' => $known ? ! in_array(false, $known, true) : null,
            'checks' => $checks,
            'panel' => $d->panel(),
            'chart' => $chart ? ['kind' => $chart['kind'], 'labels' => $chart['labels']] : null,
        ];
    }

    /** Verificação do host que vira gráfico no formato "Gráfico": a primeira que grava valores. */
    private static function hostChart(Device $d): ?array
    {
        foreach ($d->checks->where('active', true) as $c) {
            $m = match ($c->type) {
                'snmp_port' => ['bps', ['rx_bps' => 'Entrada', 'tx_bps' => 'Saída']],
                'ping' => ['ms', ['ms' => $c->name.' (ms)']],
                'tcp', 'http' => ['ms', ['ms' => $c->name.' (ms)']],
                'snmp_oid' => ['num', ['value' => $c->name]],
                default => null,
            };
            if ($m) {
                return ['kind' => $m[0], 'labels' => array_values($m[1]), 'interval' => (int) $c->interval_s, 'keys' => array_map(fn ($k) => $d->key("c{$c->id}.{$k}"), array_keys($m[1]))];
            }
        }

        return null;
    }

    /** Salva o layout do painel (só admin e técnico). null = volta ao padrão. */
    public function saveLayout(Request $r)
    {
        abort_unless($r->user()?->canManageDevices(), 403);
        $raw = $r->input('layout');
        if ($raw === null) {
            DB::table('noc_state')->where('name', 'ui.layout')->delete();

            return ['ok' => true];
        }
        abort_unless(is_array($raw) && strlen((string) json_encode($raw)) <= 30000, 422, 'Layout inválido');
        $txt = fn ($v, $n) => mb_substr(trim((string) $v), 0, $n);
        $cards = [];
        foreach (array_slice((array) ($raw['cards'] ?? []), 0, 80) as $c) {
            if (! is_array($c) || ! preg_match('/^[a-z]+(:[A-Za-z0-9_\-]{1,80})?$/', (string) ($c['id'] ?? ''))) {
                continue;
            }
            $cards[] = array_filter([
                'id' => (string) $c['id'],
                'title' => isset($c['title']) ? $txt($c['title'], 60) : null,
                'hidden' => ! empty($c['hidden']) ?: null,
                'metrics' => isset($c['metrics']) ? array_values(array_filter(array_map(fn ($m) => $txt($m, 120), array_slice((array) $c['metrics'], 0, 16)),
                    fn ($m) => preg_match('/^[a-z]+(\.[^\s]{1,100})?$/u', $m))) : null,
            ], fn ($v) => $v !== null);
        }
        $sections = [];
        foreach ((array) ($raw['sections'] ?? []) as $id => $sv) {
            if (preg_match('/^[a-z0-9\-]{1,40}$/', (string) $id) && is_array($sv)) {
                $sections[$id] = ['order' => (int) ($sv['order'] ?? 0), 'hidden' => ! empty($sv['hidden'])];
            }
        }
        // tamanho de cada quadro/bloco (arrastado no canto): w = colunas, h = altura em px (do gráfico, quando tem gráfico)
        $sizes = [];
        foreach (array_slice((array) ($raw['sizes'] ?? []), 0, 200, true) as $key => $sz) {
            if (preg_match('/^[a-z]:[A-Za-z0-9_\-:]{1,80}$/', (string) $key) && is_array($sz)) {
                $w = isset($sz['w']) ? max(1, min(12, (int) $sz['w'])) : null;
                $h = isset($sz['h']) ? max(60, min(1200, (int) $sz['h'])) : null;
                if ($w || $h) {
                    $sizes[$key] = array_filter(['w' => $w, 'h' => $h]);
                }
            }
        }
        Store::setState('ui.layout', ['v' => 1, 'cards' => $cards, 'sections' => (object) $sections, 'sizes' => (object) $sizes]);

        return ['ok' => true];
    }

    // cor escolhida no painel (série de um gráfico ou etiqueta de link), igual ao Grafana: vale para todos
    public function saveColor(Request $r)
    {
        abort_unless($r->user()?->canManageDevices(), 403);
        $v = $r->validate([
            'key' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9:_\-\.]{0,90}$/i'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-f]{6}$/i'],
        ]);
        $map = Store::getState('ui.colors')[1] ?: [];
        if (empty($v['color'])) {
            unset($map[$v['key']]);
        } elseif (count($map) < 300 || isset($map[$v['key']])) {
            $map[$v['key']] = strtolower($v['color']);
        }
        Store::setState('ui.colors', $map);

        return ['ok' => true, 'colors' => (object) $map];
    }

    // nome e etiqueta (PRINCIPAL, BACKUP...) de um link, editados direto no painel: grava no cadastro da RB
    public function saveLinkMeta(Request $r)
    {
        abort_unless($r->user()?->canManageDevices(), 403);
        $v = $r->validate([
            'device' => ['required', 'integer'],
            'interface' => ['nullable', 'string', 'max:80'],
            'main' => ['boolean'],
            'name' => ['nullable', 'string', 'regex:/^[^,=\x00-\x1f\x7f]{1,40}$/u'],
            'tag' => ['nullable', 'string', 'regex:/^[^,=<>\x00-\x1f\x7f]{0,20}$/u'],
        ]);
        $d = Device::where('type', 'mikrotik')->findOrFail($v['device']);
        $opts = $d->options ?: [];
        $name = trim((string) ($v['name'] ?? ''));
        $tag = trim((string) ($v['tag'] ?? ''));
        if (! empty($v['main'])) {
            $opts['wan_name'] = $name ?: null;
            $opts['wan_tag'] = $tag ?: null;
        } else {
            $iface = (string) ($v['interface'] ?? '');
            $list = Device::labeled((string) ($opts['extra_links'] ?? ''));
            $found = false;
            foreach ($list as &$x) {
                if ($x[1] === $iface) {
                    $x[0] = $name ?: $iface;
                    $found = true;
                }
            }
            unset($x);
            abort_unless($found, 422, 'Link não encontrado no cadastro da RB.');
            $opts['extra_links'] = implode(', ', array_map(fn ($x) => "{$x[0]}={$x[1]}", $list));
            $tags = (array) ($opts['link_tags'] ?? []);
            if ($tag === '') {
                unset($tags[$iface]);
            } else {
                $tags[$iface] = $tag;
            }
            $opts['link_tags'] = $tags ?: null;
        }
        $d->options = $opts;
        $d->save();

        return ['ok' => true];
    }

    public function series(Request $r)
    {
        $group = $r->query('group');
        $range = $r->query('range', '24h');
        $pingGroup = in_array($group, ['rbloss', 'rbrtt'], true);
        if ($group === 'host') {
            // host no formato "Gráfico": a série da primeira verificação que grava valores
            $dev = Device::where('type', 'host')->with('checks')->find((int) $r->query('id'));
            abort_unless($dev && isset(self::RANGES[$range]), 400, 'Parâmetro inválido');
            $span = self::RANGES[$range];
            $now = time();
            $c = self::hostChart($dev);
            // passo pelo menos do tamanho do intervalo da verificação, para a linha não sair picotada
            $step = max(config('noc.poll_seconds'), $c['interval'] ?? 0, intdiv($span, 360));

            return ['step' => $step, 'labels' => $c['labels'] ?? []] + ($c ? Store::series($c['keys'], $now - $span, $now, $step) : ['ts' => [], 'series' => []]);
        }
        if ($group === 'xlink') {
            // link extra: entrada e saída da interface escolhida (k = chave da interface)
            $key = (string) $r->query('k');
            abort_unless(preg_match('/^[A-Za-z0-9_\-]{1,80}$/', $key) && isset(self::RANGES[$range]), 400, 'Parâmetro inválido');
            $span = self::RANGES[$range];
            $now = time();
            $step = max(config('noc.poll_seconds'), intdiv($span, 360));
            $dev = $this->device($r, 'mikrotik');

            return ['step' => $step] + ($dev ? Store::series([$dev->key("xlink.{$key}.rx_bps"), $dev->key("xlink.{$key}.tx_bps")], $now - $span, $now, $step)
                : ['ts' => [], 'series' => [[], []]]);
        }
        abort_unless(($pingGroup || isset(self::GROUPS[$group])) && isset(self::RANGES[$range]), 400, 'Parâmetro inválido');
        $span = self::RANGES[$range];
        $now = time();
        $step = max(config('noc.poll_seconds'), intdiv($span, 360));
        if ($pingGroup) {
            // ping feito pela RB: uma série por destino configurado
            $dev = $this->device($r, 'mikrotik');
            $targets = $dev ? $dev->mikrotikConfig()['ping_targets'] : [];
            $m = $group === 'rbloss' ? 'loss' : 'rtt';
            $keys = array_map(fn ($t) => $dev->key('ping.'.MikrotikRunner::pingKey($t).'.'.$m), $targets);
            // perda: o pior valor do intervalo, para um pico de perda não sumir na média
            $data = $keys ? Store::series($keys, $now - $span, $now, $step, $m === 'loss' ? 'max' : 'avg') : ['ts' => [], 'series' => []];

            return ['step' => $step, 'labels' => $targets, 'names' => $dev ? array_column($dev->mikrotikConfig()['ping_list'], 0) : []] + $data;
        }
        [$type, $keys] = self::GROUPS[$group];
        // latência até a OLT: se a RB pinga a OLT, usa o ping da RB (o servidor do painel não alcança a rede interna)
        $rb = $group === 'ping' ? $this->device($r, 'mikrotik') : null;
        if ($rb && $rb->mikrotikConfig()['olt_ping_ip']) {
            return ['step' => $step] + Store::series([$rb->key('oltping.rtt')], $now - $span, $now, $step);
        }
        $dev = $this->device($r, $type);
        if (! $dev) {
            return ['step' => $step, 'ts' => [], 'series' => array_map(fn () => [], $keys)];
        }

        return ['step' => $step] + Store::series(array_map(fn ($x) => $dev->key($x), $keys), $now - $span, $now, $step);
    }

    public function pppoe(Request $r)
    {
        $dev = $this->device($r, 'mikrotik');
        if (! $dev) {
            return ['ts' => null, 'sessions' => [], 'offline' => []];
        }
        [$ts, $sessions] = Store::getState($dev->key('sessions'));
        [, $usage] = Store::getState($dev->key('usage_today'));
        $users = $usage['users'] ?? [];
        foreach ($sessions ?? [] as $i => $s) {
            [$sessions[$i]['today_down_bytes'], $sessions[$i]['today_up_bytes']] = $users[$s['user']] ?? [0, 0];
            unset($sessions[$i]['down_bytes'], $sessions[$i]['up_bytes']);
        }

        // logins que já conectaram nesta RB e não estão conectados agora
        [, $known] = Store::getState($dev->key('ppp_known'));
        $online = array_flip(array_column($sessions ?? [], 'user'));
        $offline = [];
        foreach ($known ?: [] as $u => $k) {
            if (! isset($online[$u])) {
                $offline[] = ['user' => $u, 'address' => $k['address'], 'mac' => $k['mac'], 'last_seen' => $k['last'],
                    'offline_s' => time() - $k['last']];
            }
        }

        return ['ts' => $ts, 'sessions' => $sessions ?? [], 'offline' => $offline];
    }

    public function onus(Request $r)
    {
        $dev = $this->device($r, 'hioso');

        return $dev ? (Store::getState($dev->key('onus'))[1] ?? []) : [];
    }

    public function usage(Request $r)
    {
        $days = max(1, min(60, (int) $r->query('days', 30)));
        $now = time();
        $off = Store::tzOffset();
        $dev = $this->device($r, 'mikrotik');
        $rx = $dev ? $dev->key('wan.rx_bytes') : 'x';
        $tx = $dev ? $dev->key('wan.tx_bytes') : 'x';
        $sum = Store::dailySum([$rx, $tx], $now - $days * 86400);
        $first = intdiv($now + $off, 86400) - $days + 1;
        $out = [];
        for ($d = $first; $d < $first + $days; $d++) {
            $out[] = ['day' => gmdate('Y-m-d', $d * 86400), 'rx_bytes' => $sum[$rx][$d] ?? null, 'tx_bytes' => $sum[$tx][$d] ?? null];
        }

        return $out;
    }

    public function events(Request $r)
    {
        return Store::events(max(1, min(500, (int) $r->query('limit', 80))));
    }
}
