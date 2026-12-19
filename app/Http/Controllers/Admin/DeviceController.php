<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Check;
use App\Models\Contact;
use App\Models\Device;
use App\Services\Noc\MikrotikSsh;
use App\Services\Noc\DeviceTester;
use App\Services\Noc\Store;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

/**
 * Administração dos equipamentos monitorados (Administrador e Técnico).
 */
class DeviceController extends Controller
{
    public function index()
    {
        $now = time();
        $devices = Device::with('checks')->orderBy('type')->orderBy('name')->get()->map(function (Device $d) use ($now) {
            [$ts] = Store::getState($d->key(['mikrotik' => 'rb', 'hioso' => 'olt', 'host' => 'checks'][$d->type] ?? 'rb'));
            [, $erro] = Store::getState($d->key('erro'));
            $d->setAttribute('last_age', $ts ? $now - $ts : null);
            $d->setAttribute('last_error', $erro);

            return $d;
        });

        return view('admin.devices.index', ['devices' => $devices]);
    }

    public function create(Request $r)
    {
        $type = array_key_exists((string) $r->query('tipo'), Device::TYPES) ? $r->query('tipo') : 'mikrotik';
        $d = new Device(['type' => $type, 'port' => Device::PORTS[$type], 'active' => true,
            'options' => ['wan_interface' => 'ether1', 'wan_capacity_mbps' => 1000]]);
        // host novo já vem com um ping
        $d->setRelation('checks', collect($type === 'host' ? [new Check(['type' => 'ping', 'name' => 'Ping', 'interval_s' => 30, 'category' => 'equipamento'])] : []));

        return view('admin.devices.form', ['device' => $d]);
    }

    public function edit(Device $device)
    {
        $device->load('checks');

        return view('admin.devices.form', ['device' => $device]);
    }

    public function store(Request $r)
    {
        $d = new Device;
        $checks = $this->fill($d, $r);
        $d->save();
        $this->syncChecks($d, $checks);
        Store::addEvent('info', 'Administração', "{$r->user()->name} cadastrou o equipamento {$d->name}");

        return redirect()->route('admin.devices.index')->with('ok', "Equipamento {$d->name} cadastrado. A coleta começa no próximo ciclo.");
    }

    public function update(Request $r, Device $device)
    {
        $checks = $this->fill($device, $r);
        $device->save();
        $this->syncChecks($device, $checks);
        Store::addEvent('info', 'Administração', "{$r->user()->name} alterou o equipamento {$device->name}");

        return redirect()->route('admin.devices.index')->with('ok', "Equipamento {$device->name} atualizado.");
    }

    public function destroy(Request $r, Device $device)
    {
        $name = $device->name;
        DB::table('noc_samples')->where('key', 'like', $device->key().'%')->delete();
        DB::table('noc_state')->where('name', 'like', $device->key().'%')->delete();
        DB::table('noc_usage')->where('device_id', $device->id)->delete();
        Check::where('device_id', $device->id)->delete();
        $device->delete();
        Store::addEvent('info', 'Administração', "{$r->user()->name} removeu o equipamento {$name}");

        return redirect()->route('admin.devices.index')->with('ok', "Equipamento {$name} removido.");
    }

    /** Testa a conexão com o equipamento já salvo. */
    public function test(Device $device)
    {
        return response()->json(DeviceTester::test($device));
    }

    /** Grava as verificações do host: atualiza as que vieram, cria as novas e apaga as removidas. */
    private function syncChecks(Device $d, ?array $rows): void
    {
        if ($rows === null) {
            return;
        }
        $keep = [];
        foreach (array_values($rows) as $i => $row) {
            $c = isset($row['id']) ? Check::where('device_id', $d->id)->find($row['id']) : null;
            $c ??= new Check(['device_id' => $d->id]);
            $fields = Check::TYPES[$row['type']][2];
            $c->fill([
                'type' => $row['type'],
                'name' => filled($row['name'] ?? null) ? $row['name'] : Check::TYPES[$row['type']][0],
                'interval_s' => (int) ($row['interval_s'] ?? Check::TYPES[$row['type']][1]),
                'category' => $row['category'] ?? 'equipamento',
                'severity' => ($row['severity'] ?? null) ?: null,
                'active' => ! empty($row['active']),
                'position' => $i,
                'params' => array_filter(array_intersect_key($row, array_flip($fields)), fn ($x) => $x !== null && $x !== ''),
            ]);
            $c->device_id = $d->id;
            $c->save();
            $keep[] = $c->id;
        }
        Check::where('device_id', $d->id)->whereNotIn('id', $keep ?: [0])->delete();
        $d->touch();
    }

    /** @return ?array as verificações enviadas (só para host) */
    private function fill(Device $d, Request $r): ?array
    {
        // aceita nomes com espaço e "|" (ex.: "ether1 | LINK WEB"); só barra o que quebraria o script da RB
        // "<" e ">" valem: interface dinâmica de PPPoE (ex.: <pppoe-poplink>)
        $iface = ['nullable', 'regex:/^[^"\\\\$`;\r\n]+$/', 'max:60'];
        $v = $r->validate([
            'name' => 'required|string|max:80',
            'type' => 'required|in:'.implode(',', array_keys(Device::TYPES)),
            'host' => ['required', 'max:255', 'regex:/^[A-Za-z0-9.\-:]+$/'],
            'port' => 'required_unless:type,host|nullable|integer|between:1,65535',
            'checks' => 'nullable|array|max:50',
            'checks.*.id' => 'nullable|integer',
            'checks.*.type' => ['required', Rule::in(array_keys(Check::TYPES))],
            'checks.*.name' => 'nullable|string|max:80',
            'checks.*.interval_s' => 'nullable|integer|between:10,86400',
            'checks.*.category' => ['nullable', Rule::in(array_keys(Contact::EVENTS))],
            'checks.*.active' => 'nullable|boolean',
            'checks.*.severity' => ['nullable', Rule::in([...array_keys(\App\Models\Alarm::LEVELS), 'off'])],
            'checks.*.port' => 'nullable|integer|between:1,65535',
            'checks.*.url' => 'nullable|url:http,https|max:300',
            'checks.*.keyword' => 'nullable|string|max:120',
            'checks.*.insecure' => 'nullable|boolean',
            'checks.*.interface' => ['nullable', 'string', 'max:80', 'regex:/^[^|<>"\'`;]+$/'],
            'checks.*.oid' => ['nullable', 'regex:/^\.?\d+(\.\d+)+$/'],
            'checks.*.unit' => 'nullable|string|max:12',
            'checks.*.multiplier' => 'nullable|numeric',
            'checks.*.min' => 'nullable|numeric',
            'checks.*.max' => 'nullable|numeric',
            'checks.*.max_ms' => 'nullable|numeric|min:0',
            'checks.*.max_loss' => 'nullable|numeric|between:0,100',
            'checks.*.max_pct' => 'nullable|numeric|between:1,100',
            'checks.*.capacity_mbps' => 'nullable|numeric|min:0.1',
            'username' => 'nullable|string|max:120',
            'password' => 'nullable|string|max:255',
            'enable_password' => 'nullable|string|max:255',
            'active' => 'nullable|boolean',
            'panel_place' => ['nullable', 'in:'.implode(',', array_keys(Device::PANEL_PLACES))],
            'panel_format' => ['nullable', 'in:'.implode(',', array_keys(Device::PANEL_FORMATS))],
            'panel_size' => ['nullable', 'in:'.implode(',', array_keys(Device::PANEL_SIZES))],
            'panel_order' => 'nullable|integer|between:-999,999',
            'panel_icon' => ['nullable', 'in:'.implode(',', Device::ICONS)],
            'alarm' => 'nullable|boolean',
            'wan_interface' => $iface,
            'wan_name' => ['nullable', 'string', 'regex:/^[^,=\x00-\x1f\x7f]{1,40}$/u'],
            'wan_tag' => ['nullable', 'string', 'regex:/^[^,=<>\x00-\x1f\x7f]{1,20}$/u'],
            'link_tags' => ['nullable', 'string', 'max:1000', function ($attr, $val, $fail) {
                $map = json_decode((string) $val, true);
                if (! is_array($map) || count($map) > Device::LINK_MAX) {
                    $fail('Etiquetas dos links inválidas.');

                    return;
                }
                foreach ($map as $t) {
                    if (! is_string($t) || ! preg_match('/^[^,=<>\x00-\x1f\x7f]{0,20}$/u', $t)) {
                        $fail('Etiqueta do link: até 20 caracteres, sem vírgula, igual ou < >.');

                        return;
                    }
                }
            }],
            'wan_capacity_mbps' => 'nullable|numeric|min:1|max:400000',
            'olt_interface' => ['nullable', 'string', 'max:200', function ($attr, $val, $fail) {
                foreach (Device::labeled((string) $val) as [$label, $i]) {
                    if (! preg_match('/^[A-Za-z0-9._\-]+$/', $i) || ! preg_match('/^[^,=\x00-\x1f\x7f]{1,40}$/u', $label)) {
                        $fail("Porta da OLT inválida: {$i}. Use o nome da interface, com nome opcional (ex.: PON1=ether6, PON2=ether4).");
                    }
                }
            }],
            'ppp_ignore' => ['nullable', 'string', 'max:500', 'regex:/^[^|<>]*$/'],
            'ping_targets' => ['nullable', 'string', 'max:600', function ($attr, $val, $fail) {
                $list = Device::labeled((string) $val);
                if (count($list) > Device::PING_MAX) {
                    $fail('Use no máximo '.Device::PING_MAX.' destinos de ping.');
                }
                foreach ($list as [$label, $t]) {
                    try {
                        MikrotikSsh::safeTarget($t);
                    } catch (\RuntimeException) {
                        $fail("Destino de ping inválido: {$t}. Use IP ou endereço (ex.: Google=google.com, 1.1.1.1).");
                    }
                    if (! preg_match('/^[^,=\x00-\x1f\x7f]{1,40}$/u', $label)) {
                        $fail("Nome inválido no destino {$t}: até 40 caracteres, sem vírgula nem sinal de igual.");
                    }
                }
            }],
            'equip_targets' => ['nullable', 'string', 'max:2000', function ($attr, $val, $fail) {
                $list = Device::labeled((string) $val);
                if (count($list) > Device::EQUIP_MAX) {
                    $fail('Use no máximo '.Device::EQUIP_MAX.' equipamentos.');
                }
                foreach ($list as [$label, $t]) {
                    try {
                        MikrotikSsh::safeEquipTarget($t);
                    } catch (\RuntimeException) {
                        $fail("IP inválido no equipamento {$label}: {$t}. Use Nome=IP ou faixa (ex.: Deco Sala=10.11.12.3, Rede=10.11.12.0/24).");
                    }
                    if (! preg_match('/^[^,=\x00-\x1f\x7f]{1,40}$/u', $label)) {
                        $fail("Nome inválido no equipamento {$t}: até 40 caracteres, sem vírgula nem sinal de igual.");
                    }
                }
            }],
            'item_icons' => ['nullable', 'string', 'max:6000', function ($attr, $val, $fail) {
                $map = json_decode((string) $val, true);
                if (! is_array($map) || count($map) > Device::EQUIP_MAX + Device::PORT_MAX + Device::LINK_MAX + 1
                    || array_filter($map, fn ($i, $k) => ! is_string($k) || mb_strlen($k) > 70 || ! in_array($i, Device::ICONS, true), ARRAY_FILTER_USE_BOTH)) {
                    $fail('Ícone inválido.');
                }
            }],
            'wan_ping' => ['nullable', 'string', 'max:120', function ($attr, $val, $fail) {
                try {
                    MikrotikSsh::safeTarget((string) $val);
                } catch (\RuntimeException) {
                    $fail("Destino de ping inválido: {$val} (use um IP ou nome, ex.: 8.8.8.8).");
                }
            }],
            'link_ping' => ['nullable', 'string', 'max:2000', function ($attr, $val, $fail) {
                $map = json_decode((string) $val, true);
                if (! is_array($map) || count($map) > Device::LINK_MAX) {
                    $fail('Ping dos links inválido.');

                    return;
                }
                foreach ($map as $iface => $t) {
                    try {
                        MikrotikSsh::safeTarget((string) $t);
                    } catch (\RuntimeException) {
                        $fail("Destino de ping inválido no link {$iface}: {$t} (use um IP ou nome, ex.: 8.8.8.8).");
                    }
                }
            }],
            'extra_links' => ['nullable', 'string', 'max:1000', function ($attr, $val, $fail) {
                $list = Device::labeled((string) $val);
                if (count($list) > Device::LINK_MAX) {
                    $fail('Use no máximo '.Device::LINK_MAX.' links extras.');
                }
                foreach ($list as [$label, $iface]) {
                    try {
                        MikrotikSsh::quoteName($iface);
                    } catch (\RuntimeException) {
                        $fail("Interface inválida no link {$label}: {$iface}.");
                    }
                    if (! preg_match('/^[^,=\x00-\x1f\x7f]{1,40}$/u', $label)) {
                        $fail("Nome inválido no link {$iface}: até 40 caracteres, sem vírgula nem sinal de igual.");
                    }
                }
            }],
            'port_targets' => ['nullable', 'string', 'max:2000', function ($attr, $val, $fail) {
                $list = Device::labeled((string) $val);
                if (count($list) > Device::PORT_MAX) {
                    $fail('Use no máximo '.Device::PORT_MAX.' portas.');
                }
                foreach ($list as [$label, $iface]) {
                    try {
                        MikrotikSsh::quoteName($iface);
                    } catch (\RuntimeException) {
                        $fail("Interface inválida na porta {$label}: {$iface}.");
                    }
                    if (! preg_match('/^[^,=\x00-\x1f\x7f]{1,40}$/u', $label)) {
                        $fail("Nome inválido na porta {$iface}: até 40 caracteres, sem vírgula nem sinal de igual.");
                    }
                }
            }],
            'ping_count' => 'nullable|integer|between:3,20',
            'ping_loss_pct' => 'nullable|numeric|between:1,100',
            'ping_max_ms' => 'nullable|numeric|between:1,5000',
            'pppoe_drop_pct' => 'nullable|numeric|between:1,100',
            'pppoe_drop_min' => 'nullable|integer|between:1,100000',
            'pppoe_min' => 'nullable|integer|between:1,100000',
            'pppoe_offline_days' => 'nullable|integer|between:1,365',
            'pppoe_client_down_min' => 'nullable|integer|between:0,1440',
            'cpu_alert_pct' => 'nullable|numeric|between:0,100',
            'wan_drop_pct' => 'nullable|numeric|between:0,100',
            'wan_drop_min_mbps' => 'nullable|numeric|between:0,100000',
            'olt_ping_ip' => 'nullable|ipv4',
            'pons' => ['nullable', 'regex:/^[0-9\/ ,]+$/'],
            'poll_seconds' => 'nullable|integer|between:30,3600',
            'weak_dbm' => 'nullable|numeric|between:-45,-5',
            'cmd_pre' => 'nullable|string|max:200',
            'cmd_onu_info' => 'nullable|string|max:200',
            'cmd_onu_optical' => 'nullable|string|max:200',
            'cmd_olt_optical' => 'nullable|string|max:200',
        ], [
            'olt_ping_ip.ipv4' => 'Use o IP de gerência da OLT (ex.: 192.168.0.88).',
            'host.regex' => 'Use só o IP ou nome do host (ex.: 192.168.0.1), sem http:// nem espaços.',
            'wan_name.regex' => 'Nome do link principal: até 40 caracteres, sem vírgula nem sinal de igual.',
            'wan_tag.regex' => 'Etiqueta do link principal: até 20 caracteres, sem vírgula, igual ou < >.',
            'wan_interface.regex' => 'Nome de interface inválido: copie o nome como aparece na RB, sem aspas (ex.: ether2, "ether1 | LINK WEB").',
            'ppp_ignore.regex' => 'Use só os logins separados por vírgula (ex.: poplink).',
        ]);
        $d->fill([
            'name' => $v['name'], 'type' => $v['type'], 'host' => $v['host'], 'port' => (int) ($v['port'] ?? 0) ?: Device::PORTS[$v['type']],
            'username' => $v['username'] ?? null, 'active' => $r->boolean('active'),
        ]);
        // senha em branco = mantém a atual
        if (filled($v['password'] ?? null)) {
            $d->password = $v['password'];
        }
        if (filled($v['enable_password'] ?? null)) {
            $d->enable_password = $v['enable_password'];
        }
        $d->options = match ($v['type']) {
            'host' => ['panel_place' => $v['panel_place'] ?? 'blocos', 'panel_format' => $v['panel_format'] ?? 'lista',
                'panel_size' => (int) ($v['panel_size'] ?? 2), 'panel_order' => (int) ($v['panel_order'] ?? 0),
                'panel_icon' => $v['panel_icon'] ?? null, 'alarm' => (bool) ($v['alarm'] ?? false)],
            default => $v['type'] === 'mikrotik'
            ? ['wan_interface' => $v['wan_interface'] ?: 'ether1', 'wan_capacity_mbps' => (float) ($v['wan_capacity_mbps'] ?? 1000),
                'olt_interface' => implode(', ', array_map(fn ($x) => $x[0] === $x[1] ? $x[1] : "{$x[0]}={$x[1]}", Device::labeled((string) ($v['olt_interface'] ?? '')))) ?: null,
                'ppp_ignore' => implode(', ', Device::list((string) ($v['ppp_ignore'] ?? ''))),
                'ping_targets' => implode(', ', array_map(fn ($x) => $x[0] === $x[1] ? $x[1] : "{$x[0]}={$x[1]}", Device::labeled((string) ($v['ping_targets'] ?? '')))),
                'equip_targets' => implode(', ', array_map(fn ($x) => $x[0] === $x[1] ? $x[1] : "{$x[0]}={$x[1]}", Device::labeled((string) ($v['equip_targets'] ?? '')))) ?: null,
                'port_targets' => implode(', ', array_map(fn ($x) => "{$x[0]}={$x[1]}", Device::labeled((string) ($v['port_targets'] ?? '')))) ?: null,
                'wan_ping' => trim((string) ($v['wan_ping'] ?? '')) ?: null,
                'wan_name' => trim((string) ($v['wan_name'] ?? '')) ?: null,
                'wan_tag' => trim((string) ($v['wan_tag'] ?? '')) ?: null,
                'link_tags' => array_filter(array_map(fn ($t) => trim((string) $t), (array) json_decode((string) ($v['link_tags'] ?? ''), true)), fn ($t) => $t !== '') ?: null,
                'link_ping' => array_filter((array) json_decode((string) ($v['link_ping'] ?? ''), true), fn ($t) => trim((string) $t) !== '') ?: null,
                'extra_links' => implode(', ', array_map(fn ($x) => "{$x[0]}={$x[1]}", Device::labeled((string) ($v['extra_links'] ?? '')))) ?: null,
                'item_icons' => json_decode((string) ($v['item_icons'] ?? ''), true) ?: null,
                'ping_count' => (int) ($v['ping_count'] ?? 10) ?: 10,
                'ping_loss_pct' => (float) ($v['ping_loss_pct'] ?? 20) ?: 20,
                'ping_max_ms' => isset($v['ping_max_ms']) ? (float) $v['ping_max_ms'] : null,
                'pppoe_drop_pct' => (float) ($v['pppoe_drop_pct'] ?? config('noc.alerts.pppoe_drop_pct')),
                'pppoe_drop_min' => (int) ($v['pppoe_drop_min'] ?? 5),
                'pppoe_min' => isset($v['pppoe_min']) ? (int) $v['pppoe_min'] : null,
                'pppoe_offline_days' => (int) ($v['pppoe_offline_days'] ?? 30) ?: 30,
                'pppoe_client_down_min' => isset($v['pppoe_client_down_min']) ? (int) $v['pppoe_client_down_min'] : 5,
                'cpu_alert_pct' => isset($v['cpu_alert_pct']) ? (float) $v['cpu_alert_pct'] : 70,
                'wan_drop_pct' => isset($v['wan_drop_pct']) ? (float) $v['wan_drop_pct'] : 60,
                'wan_drop_min_mbps' => isset($v['wan_drop_min_mbps']) ? (float) $v['wan_drop_min_mbps'] : 20,
                'olt_ping_ip' => $v['olt_ping_ip'] ?? null]
            : array_filter(['pons' => $v['pons'] ?? '1,2,3,4', 'poll_seconds' => (int) ($v['poll_seconds'] ?? 120),
                'weak_dbm' => (float) ($v['weak_dbm'] ?? -27), 'cmd_pre' => $v['cmd_pre'] ?? null,
                'cmd_onu_info' => $v['cmd_onu_info'] ?? null, 'cmd_onu_optical' => $v['cmd_onu_optical'] ?? null,
                'cmd_olt_optical' => $v['cmd_olt_optical'] ?? null], fn ($x) => $x !== null && $x !== ''),
        };

        if ($v['type'] !== 'host') {
            return null;
        }
        $rows = $v['checks'] ?? [];
        $need = ['tcp' => ['port', 'a porta TCP'], 'snmp_port' => ['interface', 'o nome da interface'], 'snmp_oid' => ['oid', 'a OID']];
        foreach ($rows as $i => $row) {
            if (isset($need[$row['type']]) && blank($row[$need[$row['type']][0]] ?? null)) {
                throw ValidationException::withMessages(["checks.{$i}.{$need[$row['type']][0]}" => 'Verificação '.($i + 1).': informe '.$need[$row['type']][1].'.']);
            }
        }

        return $rows;
    }
}
