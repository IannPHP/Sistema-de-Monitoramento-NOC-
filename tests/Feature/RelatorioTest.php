<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\Noc\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RelatorioTest extends TestCase
{
    use RefreshDatabase;

    private function rb(): Device
    {
        return Device::create(['name' => 'RB Borda', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether2', 'wan_capacity_mbps' => 1000]]);
    }

    public function test_consumo_soma_no_mesmo_dia(): void
    {
        $rb = $this->rb();
        Store::addUsage($rb->id, '2026-12-10', [['kind' => 'cliente', 'name' => 'joao', 'down' => 100, 'up' => 10, 'seconds' => 15]]);
        Store::addUsage($rb->id, '2026-12-10', [['kind' => 'cliente', 'name' => 'joao', 'down' => 50, 'up' => 5, 'seconds' => 15],
            ['kind' => 'cliente', 'name' => 'zerado', 'down' => 0, 'up' => 0]]);
        $row = DB::table('noc_usage')->where('name', 'joao')->first();
        $this->assertSame([150, 15, 30], [(int) $row->down, (int) $row->up, (int) $row->seconds]);
        $this->assertSame(1, DB::table('noc_usage')->count());
    }

    public function test_relatorio_mostra_link_e_clientes_com_as_logos(): void
    {
        $rb = $this->rb();
        Store::addUsage($rb->id, '2026-12-01', [
            ['kind' => 'link', 'name' => 'ether2', 'down' => 2_000_000_000_000, 'up' => 300_000_000_000, 'seconds' => 86400],
            ['kind' => 'cliente', 'name' => 'maria', 'down' => 40_000_000_000, 'up' => 2_000_000_000],
            ['kind' => 'cliente', 'name' => '=cmd', 'down' => 1_000_000_000, 'up' => 0],
        ]);
        $u = User::factory()->create(['role' => 'visualizador']);
        $q = '?periodo=personalizado&de=2026-12-01&ate=2026-12-02';

        $this->actingAs($u)->get('/relatorios'.$q)->assertOk()
            ->assertSee('codexbox-branco.png')->assertSee('dw-telecom.jpg')
            ->assertSee('2,00 TB')       // download do link
            ->assertSee('maria')->assertSee('42,0 GB')
            ->assertSee('01/12/2026 a 02/12/2026');

        $csv = $this->actingAs($u)->get('/relatorios/clientes.csv'.$q)->assertOk()->streamedContent();
        $this->assertStringContainsString("maria;40,000;2,000;42,000", $csv);
        $this->assertStringContainsString("'=cmd", $csv);
        $this->actingAs($u)->get('/relatorios/link.csv'.$q)->assertOk();
    }

    public function test_login_que_nao_e_cliente_fica_fora(): void
    {
        $rb = $this->rb();
        $rb->update(['options' => $rb->options + ['ppp_ignore' => 'poplink']]);
        Store::addUsage($rb->id, '2026-12-01', [
            ['kind' => 'cliente', 'name' => 'poplink', 'down' => 900_000_000_000, 'up' => 1],
            ['kind' => 'cliente', 'name' => 'maria', 'down' => 1_000_000_000, 'up' => 0],
        ]);
        $this->actingAs(User::factory()->create())->get('/relatorios?periodo=personalizado&de=2026-12-01&ate=2026-12-01')
            ->assertOk()->assertSee('maria')->assertDontSee('poplink');
    }

    public function test_admin_salva_logins_ignorados(): void
    {
        $rb = $this->rb();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->put("/admin/equipamentos/{$rb->id}", [
            'name' => 'RB Borda', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 225, 'active' => '1',
            'wan_interface' => 'ether2', 'wan_capacity_mbps' => 1000, 'ppp_ignore' => ' poplink ,outro',
        ])->assertRedirect();
        $this->assertSame(['poplink', 'outro'], $rb->fresh()->mikrotikConfig()['ppp_ignore']);
    }

    public function test_sem_login_nao_ve_relatorio(): void
    {
        $this->get('/relatorios')->assertRedirect('/login');
    }

    public function test_sem_rb_mostra_aviso(): void
    {
        $this->actingAs(User::factory()->create())->get('/relatorios')->assertOk()->assertSee('Nenhuma RB cadastrada');
    }
}
