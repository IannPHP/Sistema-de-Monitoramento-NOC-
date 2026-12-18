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

    public function test_legenda_e_cores_do_mapa(): void
    {
        $u = User::factory()->create(['role' => 'tecnico']);
        $map = NetMap::create(['name' => 'POP', 'data' => ['w' => 1600, 'h' => 900, 'nodes' => [], 'links' => []]]);
        // mapa antigo, sem legenda: recebe a padrão
        $j = $this->actingAs($u)->getJson('/api/mapas/'.$map->id)->json();
        $this->assertSame(array_column(NetMap::DEFAULT_LEGEND, 'cond'), array_column($j['legend'], 'cond'));

        $this->actingAs($u)->putJson('/api/mapas/'.$map->id, ['name' => 'POP', 'data' => [
            'nodes' => [['id' => 'a', 'x' => 1, 'y' => 1, 'color' => '#00FF88'], ['id' => 'b', 'x' => 2, 'y' => 2, 'color' => 'red;x']],
            'links' => [['a' => 'a', 'b' => 'b', 'color' => '#123abc', 'cap' => '500']],
            'legend' => [
                ['id' => 'sat', 'name' => 'Saturado', 'color' => '#FFA500', 'desc' => 'Mais de 80%', 'cond' => 'sat', 'val' => '80', 'on' => 'links'],
                ['name' => 'Transporte', 'color' => '#00ffff', 'cond' => 'hack', 'val' => 'x', 'on' => 'tudo'],
                ['name' => 'Sem cor', 'color' => 'javascript:'],
            ],
        ]])->assertOk();
        $d = $map->refresh()->data;
        $this->assertSame('#00ff88', $d['nodes'][0]['color']);
        $this->assertArrayNotHasKey('color', $d['nodes'][1]);
        $this->assertSame('#123abc', $d['links'][0]['color']);
        $this->assertEquals(500, $d['links'][0]['cap']);
        $this->assertCount(2, $d['legend']);
        $this->assertEquals(['id' => 'sat', 'name' => 'Saturado', 'color' => '#ffa500', 'desc' => 'Mais de 80%', 'cond' => 'sat', 'val' => 80, 'on' => 'links'], $d['legend'][0]);
        $this->assertSame(['none', 0, 'all'], [$d['legend'][1]['cond'], $d['legend'][1]['val'], $d['legend'][1]['on']]);

        // gerar da RB mantém a legenda
        $a = User::factory()->create(['role' => 'admin']);
        Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22]);
        $this->actingAs($a)->post('/mapas/'.$map->id.'/gerar')->assertRedirect();
        $this->assertSame('Saturado', $map->refresh()->data['legend'][0]['name']);
    }

    public function test_hosts_do_pop_viram_equipamentos_da_rb(): void
    {
        $rb = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['equip_targets' => 'Deco Sala=10.1.1.3, Câmera=10.1.1.9']]);
        $u = User::factory()->create(['role' => 'tecnico']);
        $map = NetMap::create(['name' => 'POP', 'data' => ['w' => 1600, 'h' => 900, 'nodes' => [], 'links' => []]]);
        $pop = fn (array $kids) => ['name' => 'POP', 'data' => ['nodes' => [
            ['id' => 'p', 'x' => 10, 'y' => 10, 'icon' => 'predio', 'label' => 'POP Centro', 'kids' => $kids]]]];

        $this->actingAs($u)->putJson('/api/mapas/'.$map->id, $pop([
            ['label' => 'SW, Core=1', 'icon' => 'switch', 'ip' => '10.2.0.2', 'mon' => true],
            ['label' => 'OLT', 'icon' => 'olt', 'ip' => '10.2.0.3', 'mon' => true],
            ['label' => 'Câmera do POP', 'icon' => 'camera', 'ip' => '10.1.1.9', 'mon' => true], // já estava na RB
            ['label' => 'Sem IP', 'icon' => 'onu', 'ip' => 'abc', 'mon' => true],
            ['label' => '', 'ip' => ''],
        ]))->assertOk();
        $kids = $map->refresh()->data['nodes'][0]['kids'];
        $this->assertCount(4, $kids);
        $this->assertSame('SW  Core 1', $kids[0]['label']);
        $this->assertArrayNotHasKey('mon', $kids[3]); // IP inválido não monitora
        $opts = $rb->refresh()->options;
        $this->assertSame('Deco Sala=10.1.1.3, Câmera=10.1.1.9, SW  Core 1=10.2.0.2, OLT=10.2.0.3', $opts['equip_targets']);
        $this->assertSame(['10.2.0.2', '10.2.0.3'], $opts['map_equip']);
        $this->assertSame('olt', $opts['item_icons']['e:10.2.0.3']);

        // tirar do POP (ou desmarcar) tira da RB, mas não mexe no que já estava cadastrado à mão
        $this->actingAs($u)->putJson('/api/mapas/'.$map->id, $pop([
            ['label' => 'OLT Nova', 'icon' => 'olt', 'ip' => '10.2.0.3', 'mon' => true],
        ]))->assertOk();
        $this->assertSame('Deco Sala=10.1.1.3, Câmera=10.1.1.9, OLT Nova=10.2.0.3', $rb->refresh()->opt('equip_targets'));
        $this->actingAs($u)->putJson('/api/mapas/'.$map->id, $pop([]))->assertOk();
        $this->assertSame('Deco Sala=10.1.1.3, Câmera=10.1.1.9', $rb->refresh()->opt('equip_targets'));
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
