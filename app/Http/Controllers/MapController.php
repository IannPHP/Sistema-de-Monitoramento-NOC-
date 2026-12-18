<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\NetMap;
use App\Services\Noc\MapBuilder;
use Illuminate\Http\Request;

/** Mapas de topologia: hosts com ícone, IP ou porta, linhas entre eles e situação ao vivo (verde/vermelho). */
class MapController extends Controller
{
    /** Primeira visita: cria o mapa a partir do que a RB e os hosts já monitoram. */
    public function index()
    {
        $map = NetMap::orderBy('position')->orderBy('id')->first() ?? $this->generated('Topologia '.config('noc.client_name'));

        return redirect()->route('maps.show', $map);
    }

    public function show(Request $request, NetMap $map)
    {
        return view('maps.show', [
            'map' => $map,
            'maps' => NetMap::orderBy('position')->orderBy('id')->get(['id', 'name']),
            'canEdit' => $request->user()->canManageDevices(),
        ]);
    }

    public function data(NetMap $map)
    {
        $data = $map->data ?: ['w' => MapBuilder::W, 'h' => 900, 'nodes' => [], 'links' => []];
        // mapas de antes da legenda ganham a padrão
        $data['legend'] = NetMap::cleanLegend($data['legend'] ?? null);

        return ['id' => $map->id, 'name' => $map->name] + $data;
    }

    public function save(Request $request, NetMap $map)
    {
        $request->validate(['name' => 'required|string|max:60', 'data' => 'required|array']);
        $map->update(['name' => trim($request->input('name')), 'data' => NetMap::clean($request->input('data'))]);
        // hosts dos POPs marcados para monitorar entram (ou saem) da lista de equipamentos da RB
        $warn = NetMap::syncEquip();

        return $this->data($map) + ($warn ? ['warn' => $warn] : []);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:60', 'gerar' => 'nullable|boolean']);
        abort_if(NetMap::count() >= 50, 422, 'Limite de 50 mapas.');
        $map = ! empty($data['gerar']) ? $this->generated(trim($data['name']))
            : NetMap::create(['name' => trim($data['name']), 'position' => (int) NetMap::max('position') + 1,
                'data' => ['w' => MapBuilder::W, 'h' => 900, 'nodes' => [], 'links' => []]]);

        return redirect()->route('maps.show', $map);
    }

    /** Refaz o mapa a partir da RB (perde o que foi mexido à mão: a tela pede confirmação). */
    public function generate(NetMap $map)
    {
        // refaz hosts e linhas, mas a legenda de cores fica
        $map->update(['data' => ['legend' => NetMap::cleanLegend($map->data['legend'] ?? null)] + $this->build()]);
        NetMap::syncEquip();

        return redirect()->route('maps.show', $map)->with('ok', 'Mapa refeito a partir da RB.');
    }

    public function destroy(NetMap $map)
    {
        $map->delete();
        NetMap::syncEquip();

        return redirect()->route('maps');
    }

    private function build(): array
    {
        $rb = Device::where('type', 'mikrotik')->where('active', true)->orderBy('id')->first();
        $hosts = Device::where('type', 'host')->where('active', true)->orderBy('name')->get();

        return NetMap::clean(MapBuilder::fromRb($rb, $hosts));
    }

    private function generated(string $name): NetMap
    {
        return NetMap::create(['name' => $name, 'position' => (int) NetMap::max('position') + 1, 'data' => $this->build()]);
    }
}
