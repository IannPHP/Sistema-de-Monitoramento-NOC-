<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\NetMap;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MapasTest extends TestCase
{
    use RefreshDatabase;

    public function test_primeira_visita_cria_mapa_com_o_que_a_rb_monitora(): void
    {
        Device::create(['name' => 'RB Casa', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22, 'options' => [
            'wan_interface' => 'ether1', 'wan_name' => 'Link Interline', 'extra_links' => 'Starlink=ether5',
            'port_targets' => 'DVR=ether4', 'equip_targets' => 'Câmera Portão=10.1.1.20, Rede=10.1.1.0/24',
        ]]);
        Device::create(['name' => 'Servidor SGP', 'type' => 'host', 'host' => '10.0.0.50', 'port' => 0]);
        $u = User::factory()->create(['role' => 'visualizador']);

        $this->actingAs($u)->get('/mapas')->assertRedirect();
        $map = NetMap::firstOrFail();
        $this->actingAs($u)->get('/mapas/'.$map->id)->assertOk()->assertSee('Mapas')->assertDontSee('Editar mapa');

        $j = $this->actingAs($u)->getJson('/api/mapas/'.$map->id)->assertOk()->json();
        $refs = array_column($j['nodes'], 'ref', 'label');
        $this->assertSame('rb', $refs['RB Casa']);
        $this->assertSame('wan', $refs['Link Interline']);
        $this->assertSame('link:ether5', $refs['Starlink']);
        $this->assertSame('port:ether4', $refs['DVR']);
        $this->assertSame('equip:10.1.1.20', $refs['Câmera Portão']);
        $this->assertArrayNotHasKey('Rede', $refs); // faixa CIDR é só consumo
        $this->assertStringStartsWith('host:', $refs['Servidor SGP']);
        $icons = array_column($j['nodes'], 'icon', 'label');
        $this->assertSame('starlink', $icons['Starlink']);
        $this->assertSame('camera', $icons['Câmera Portão']);
        $this->assertCount(count($j['nodes']) - 1, $j['links']); // tudo ligado na RB
        $traffic = array_filter(array_column($j['links'], 'traffic'));
        $this->assertEqualsCanonicalizing(['wan', 'link:ether5', 'port:ether4'], array_values($traffic));
    }

    public function test_salvar_limpa_o_que_vem_do_navegador(): void
    {
        $u = User::factory()->create(['role' => 'tecnico']);
        $map = NetMap::create(['name' => 'POP', 'data' => ['w' => 1600, 'h' => 900, 'nodes' => [], 'links' => []]]);
        $this->actingAs($u)->putJson('/api/mapas/'.$map->id, ['name' => 'POP Centro', 'data' => [
            'nodes' => [
                ['id' => 'a', 'x' => 100, 'y' => 99999, 'icon' => 'starlink', 'label' => 'Starlink', 'ip' => '192.168.100.1'],
                ['id' => 'b', 'x' => 300, 'y' => 200, 'icon' => '<script>', 'label' => 'Switch', 'ref' => 'drop table'],
                ['id' => 'a', 'x' => 1, 'y' => 1],
                ['id' => 'ruim id!', 'x' => 1, 'y' => 1],
            ],
            'links' => [['a' => 'a', 'b' => 'b', 'label' => 'fibra', 'pts' => [[200, 100], ['x', 1], [210.4, 150]], 'traffic' => 'port:ether4', 'speed' => '10 Gbps', 'show' => ['down', 'up', 'hack'], 'bw' => 9999, 'bs' => 140, 'bo' => [30, -20]],
                ['a' => 'b', 'b' => 'a', 'traffic' => 'rm -rf'], ['a' => 'b', 'b' => 'a'], ['a' => 'a', 'b' => 'zzz'], ['a' => 'a', 'b' => 'a']],
        ]])->assertOk();

        $map->refresh();
        $this->assertSame('POP Centro', $map->name);
        $this->assertCount(2, $map->data['nodes']);
        $this->assertSame('roteador', $map->data['nodes'][1]['icon']);
        $this->assertArrayNotHasKey('ref', $map->data['nodes'][1]);
        $this->assertSame($map->data['h'], $map->data['nodes'][0]['y']);
        $this->assertCount(1, $map->data['links']);
        $this->assertSame('fibra', $map->data['links'][0]['label']);
        $this->assertSame([[200, 100], [210, 150]], $map->data['links'][0]['pts']);
        $this->assertSame('port:ether4', $map->data['links'][0]['traffic']);
        $this->assertSame('10 Gbps', $map->data['links'][0]['speed']);
        $this->assertSame(['down', 'up'], $map->data['links'][0]['show']);
        $this->assertSame(600, $map->data['links'][0]['bw']);
        $this->assertSame(140, $map->data['links'][0]['bs']);
        $this->assertSame([30, -20], $map->data['links'][0]['bo']);
    }

    public function test_visualizador_nao_altera_mapas(): void
    {
        $v = User::factory()->create(['role' => 'visualizador']);
        $map = NetMap::create(['name' => 'POP', 'data' => ['w' => 1600, 'h' => 900, 'nodes' => [], 'links' => []]]);
        $this->actingAs($v)->putJson('/api/mapas/'.$map->id, ['name' => 'x', 'data' => ['nodes' => []]])->assertForbidden();
        $this->actingAs($v)->post('/mapas', ['name' => 'Novo'])->assertForbidden();
        $this->actingAs($v)->delete('/mapas/'.$map->id)->assertForbidden();
        $this->assertSame(1, NetMap::count());
    }

    public function test_admin_cria_refaz_e_apaga(): void
    {
        $a = User::factory()->create(['role' => 'admin']);
        $this->actingAs($a)->post('/mapas', ['name' => 'Vazio'])->assertRedirect();
        $map = NetMap::where('name', 'Vazio')->firstOrFail();
        $this->assertSame([], $map->data['nodes']);
        Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22]);
        $this->actingAs($a)->post('/mapas/'.$map->id.'/gerar')->assertRedirect();
        $this->assertNotEmpty($map->refresh()->data['nodes']);
        $this->actingAs($a)->delete('/mapas/'.$map->id)->assertRedirect('/mapas');
        $this->assertSame(0, NetMap::count());
    }
}
