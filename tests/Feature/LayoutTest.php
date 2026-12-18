<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Noc\MikrotikSsh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_salva_e_restaura_layout(): void
    {
        $u = User::factory()->create(['role' => 'admin']);
        $this->actingAs($u)->postJson('/api/layout', ['layout' => [
            'cards' => [
                ['id' => 'link:main', 'title' => 'Link Interline', 'metrics' => ['link.main.dn', 'link.main.ping']],
                ['id' => 'custom:1', 'title' => 'Meu quadro', 'metrics' => ['rb.temp', 'ruim com espaço']],
                ['id' => '<script>'],
            ],
            'sections' => ['linkgrid' => ['order' => 20, 'hidden' => true], 'BAD ID!' => ['order' => 1]],
        ]])->assertOk();

        $o = $this->actingAs($u)->getJson('/api/overview')->assertOk()->json();
        $this->assertTrue($o['can_edit']);
        $this->assertCount(2, $o['layout']['cards']);
        $this->assertSame(['rb.temp'], $o['layout']['cards'][1]['metrics']);
        $this->assertSame(['linkgrid' => ['order' => 20, 'hidden' => true]], $o['layout']['sections']);

        $this->actingAs($u)->postJson('/api/layout', ['layout' => null])->assertOk();
        $this->assertNull($this->actingAs($u)->getJson('/api/overview')->json('layout'));
    }

    public function test_visualizador_nao_edita_layout(): void
    {
        $v = User::factory()->create(['role' => 'visualizador']);
        $this->actingAs($v)->postJson('/api/layout', ['layout' => null])->assertForbidden();
        $this->assertFalse($this->actingAs($v)->getJson('/api/overview')->json('can_edit'));
    }

    public function test_le_temperatura_e_voltagem_da_rb(): void
    {
        $d = MikrotikSsh::parse("RES|5|400|1024|1d|hEX S|7.16\nID|RB\nHL|voltage|24.1\nHL|temperature|38\nHL|fan-state|ok\nLINK|link-ok|1Gbps\n");
        $this->assertSame(['voltage' => 24.1, 'temperature' => 38.0], $d['health']);
    }
}
