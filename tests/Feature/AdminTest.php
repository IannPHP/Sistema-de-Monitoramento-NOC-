<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\Noc\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role]);
    }

    public function test_permissoes_por_papel(): void
    {
        $this->actingAs($this->user('visualizador'))->get('/admin/equipamentos')->assertForbidden();
        $this->actingAs($this->user('visualizador'))->get('/')->assertOk();
        $this->actingAs($this->user('tecnico'))->get('/admin/equipamentos')->assertOk();
        $this->actingAs($this->user('tecnico'))->get('/admin/usuarios')->assertForbidden();
        $this->actingAs($this->user('admin'))->get('/admin/usuarios')->assertOk();
    }

    public function test_usuario_bloqueado_nao_entra(): void
    {
        $u = User::factory()->create(['role' => 'admin', 'active' => false]);
        $this->post('/login', ['email' => $u->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_cadastra_equipamento_com_senha_criptografada(): void
    {
        $this->actingAs($this->user('tecnico'))->post('/admin/equipamentos', [
            'name' => 'RB Borda', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 225,
            'username' => 'noc', 'password' => 'segredo123', 'active' => '1',
            'wan_interface' => 'ether2', 'wan_capacity_mbps' => 500,
        ])->assertRedirect('/admin/equipamentos');

        $d = Device::firstOrFail();
        $this->assertSame('segredo123', $d->password);
        $this->assertStringNotContainsString('segredo123', DB::table('noc_devices')->value('password'));
        $this->assertSame('ether2', $d->opt('wan_interface'));

        // senha em branco na edição mantém a atual
        $this->put("/admin/equipamentos/{$d->id}", [
            'name' => 'RB Borda', 'type' => 'mikrotik', 'host' => '10.0.0.9', 'port' => 225, 'username' => 'noc',
            'password' => '', 'active' => '1', 'wan_interface' => 'ether2',
        ])->assertRedirect('/admin/equipamentos');
        $d->refresh();
        $this->assertSame('10.0.0.9', $d->host);
        $this->assertSame('segredo123', $d->password);

        // host inválido é recusado
        $this->post('/admin/equipamentos', ['name' => 'x', 'type' => 'hioso', 'host' => 'http://a b', 'port' => 23])
            ->assertSessionHasErrors('host');
    }

    public function test_painel_le_metricas_do_equipamento_escolhido(): void
    {
        $a = Device::create(['name' => 'RB A', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22, 'options' => ['wan_interface' => 'ether2']]);
        $b = Device::create(['name' => 'RB B', 'type' => 'mikrotik', 'host' => '10.0.0.2', 'port' => 22, 'options' => ['wan_interface' => 'sfp1']]);
        Store::writeSamples(time(), [$a->key('wan.rx_bps') => 100, $b->key('wan.rx_bps') => 200]);

        $u = $this->user('visualizador');
        $this->actingAs($u)->getJson('/api/overview')->assertJsonPath('wan.rx_bps', 100)->assertJsonPath('wan.interface', 'ether2');
        $this->actingAs($u)->getJson("/api/overview?rb={$b->id}")->assertJsonPath('wan.rx_bps', 200)->assertJsonPath('rb_device.name', 'RB B');
        $this->actingAs($u)->getJson('/api/devices')->assertJsonCount(2);
    }

    public function test_admin_nao_tira_o_proprio_acesso(): void
    {
        $admin = $this->user('admin');
        $this->actingAs($admin)->put("/admin/usuarios/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'role' => 'visualizador', 'active' => '1',
        ])->assertSessionHasErrors('role');
        $this->assertSame('admin', $admin->fresh()->role);

        $this->actingAs($admin)->post('/admin/usuarios', [
            'name' => 'Cliente DW', 'email' => 'Cliente@DW.com', 'role' => 'visualizador',
            'password' => 'senha12345', 'password_confirmation' => 'senha12345', 'active' => '1',
        ])->assertRedirect('/admin/usuarios');
        $this->assertDatabaseHas('users', ['email' => 'cliente@dw.com', 'role' => 'visualizador']);
    }
}
