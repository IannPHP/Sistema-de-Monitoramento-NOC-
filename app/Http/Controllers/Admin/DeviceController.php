<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Noc\DeviceTester;
use App\Services\Noc\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Administração dos equipamentos monitorados (Administrador e Técnico).
 */
class DeviceController extends Controller
{
    public function index()
    {
        $now = time();
        $devices = Device::orderBy('type')->orderBy('name')->get()->map(function (Device $d) use ($now) {
            [$ts] = Store::getState($d->key(['mikrotik' => 'rb', 'hioso' => 'olt', 'snmp' => 'port', 'ping' => 'ping'][$d->type] ?? 'rb'));
            [, $erro] = Store::getState($d->key('erro'));
            $d->setAttribute('last_age', $ts ? $now - $ts : null);
            $d->setAttribute('last_error', $erro);

            return $d;
        });

        return view('admin.devices.index', ['devices' => $devices]);
    }

    public function create()
    {
        return view('admin.devices.form', ['device' => new Device(['type' => 'mikrotik', 'port' => 22, 'active' => true,
            'options' => ['wan_interface' => 'ether1', 'wan_capacity_mbps' => 1000]])]);
    }

    public function edit(Device $device)
    {
        return view('admin.devices.form', ['device' => $device]);
    }

    public function store(Request $r)
    {
        $d = new Device;
        $this->fill($d, $r);
        $d->save();
        Store::addEvent('info', 'Administração', "{$r->user()->name} cadastrou o equipamento {$d->name}");

        return redirect()->route('admin.devices.index')->with('ok', "Equipamento {$d->name} cadastrado. A coleta começa no próximo ciclo.");
    }

    public function update(Request $r, Device $device)
    {
        $this->fill($device, $r);
        $device->save();
        Store::addEvent('info', 'Administração', "{$r->user()->name} alterou o equipamento {$device->name}");

        return redirect()->route('admin.devices.index')->with('ok', "Equipamento {$device->name} atualizado.");
    }

    public function destroy(Request $r, Device $device)
    {
        $name = $device->name;
        DB::table('noc_samples')->where('key', 'like', $device->key().'%')->delete();
        DB::table('noc_state')->where('name', 'like', $device->key().'%')->delete();
        DB::table('noc_usage')->where('device_id', $device->id)->delete();
        $device->delete();
        Store::addEvent('info', 'Administração', "{$r->user()->name} removeu o equipamento {$name}");

        return redirect()->route('admin.devices.index')->with('ok', "Equipamento {$name} removido.");
    }

    /** Testa a conexão com o equipamento já salvo. */
    public function test(Device $device)
    {
        return response()->json(DeviceTester::test($device));
    }

    private function fill(Device $d, Request $r): void
    {
        $iface = ['nullable', 'regex:/^[A-Za-z0-9._\-]+$/', 'max:60'];
        $v = $r->validate([
            'name' => 'required|string|max:80',
            'type' => 'required|in:'.implode(',', array_keys(Device::TYPES)),
            'host' => ['required', 'max:255', 'regex:/^[A-Za-z0-9.\-:]+$/'],
            'port' => 'required_unless:type,ping|nullable|integer|between:1,65535',
            'interface' => ['required_if:type,snmp', 'nullable', 'string', 'max:80', 'regex:/^[^|<>"\'`;]+$/'],
            'capacity_mbps' => 'nullable|numeric|min:1|max:400000',
            'is_link' => 'nullable|boolean',
            'username' => 'nullable|string|max:120',
            'password' => 'nullable|string|max:255',
            'enable_password' => 'nullable|string|max:255',
            'active' => 'nullable|boolean',
            'wan_interface' => $iface,
            'wan_capacity_mbps' => 'nullable|numeric|min:1|max:400000',
            'olt_interface' => $iface,
            'ppp_ignore' => ['nullable', 'string', 'max:500', 'regex:/^[^|<>]*$/'],
            'pons' => ['nullable', 'regex:/^[0-9\/ ,]+$/'],
            'poll_seconds' => 'nullable|integer|between:30,3600',
            'weak_dbm' => 'nullable|numeric|between:-45,-5',
            'cmd_pre' => 'nullable|string|max:200',
            'cmd_onu_info' => 'nullable|string|max:200',
            'cmd_onu_optical' => 'nullable|string|max:200',
            'cmd_olt_optical' => 'nullable|string|max:200',
        ], [
            'host.regex' => 'Use só o IP ou nome do host (ex.: 192.168.0.1), sem http:// nem espaços.',
            'wan_interface.regex' => 'Nome de interface inválido (ex.: ether2, sfp-sfpplus1).',
            'olt_interface.regex' => 'Nome de interface inválido (ex.: ether3).',
            'ppp_ignore.regex' => 'Use só os logins separados por vírgula (ex.: poplink).',
        ]);
        $d->fill([
            'name' => $v['name'], 'type' => $v['type'], 'host' => $v['host'], 'port' => $v['type'] === 'ping' ? 0 : (int) $v['port'],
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
            'snmp' => array_filter(['interface' => trim((string) $v['interface']), 'capacity_mbps' => isset($v['capacity_mbps']) ? (float) $v['capacity_mbps'] : null,
                'is_link' => $r->boolean('is_link')], fn ($x) => $x !== null && $x !== ''),
            'ping' => ['is_link' => $r->boolean('is_link')],
            default => $v['type'] === 'mikrotik'
            ? ['wan_interface' => $v['wan_interface'] ?: 'ether1', 'wan_capacity_mbps' => (float) ($v['wan_capacity_mbps'] ?? 1000),
                'olt_interface' => $v['olt_interface'] ?? null,
                'ppp_ignore' => implode(', ', Device::list((string) ($v['ppp_ignore'] ?? '')))]
            : array_filter(['pons' => $v['pons'] ?? '1,2,3,4', 'poll_seconds' => (int) ($v['poll_seconds'] ?? 120),
                'weak_dbm' => (float) ($v['weak_dbm'] ?? -27), 'cmd_pre' => $v['cmd_pre'] ?? null,
                'cmd_onu_info' => $v['cmd_onu_info'] ?? null, 'cmd_onu_optical' => $v['cmd_onu_optical'] ?? null,
                'cmd_olt_optical' => $v['cmd_olt_optical'] ?? null], fn ($x) => $x !== null && $x !== ''),
        };
    }
}
