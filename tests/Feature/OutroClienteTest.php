<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\Noc\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Uma cópia do painel para outro cliente (casa, empresa ou outro provedor). */
class OutroClienteTest extends TestCase
{
    use RefreshDatabase;

    public function test_logo_e_previa_do_cliente_vem_do_env(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertSee('noc/brand/dw-telecom.jpg', false);

        config(['noc.client_name' => 'Melazzi', 'noc.client_logo' => '', 'noc.og_image' => 'og-codexbox.png']);
        $this->actingAs($user)->get('/')->assertDontSee('dw-telecom.jpg', false)->assertSee('og-codexbox.png', false)->assertSee('Melazzi');
        $this->get('/login')->assertDontSee('dw-telecom.jpg', false);
    }

    public function test_rede_sem_olt_e_sem_pppoe_esconde_essas_partes(): void
    {
        $user = User::factory()->create();
        Device::create(['name' => 'RB Casa', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22]);
        $this->actingAs($user)->getJson('/api/overview')
            ->assertJsonPath('features.olt', false)->assertJsonPath('features.pppoe', false);

        $rb = Device::create(['name' => 'RB Provedor', 'type' => 'mikrotik', 'host' => '10.0.0.2', 'port' => 22,
            'options' => ['olt_interface' => 'PON1=ether6']]);
        Store::setState($rb->key('ppp_known'), ['cliente1' => time()], time());
        $this->actingAs($user)->getJson('/api/overview?rb='.$rb->id)
            ->assertJsonPath('features.olt', true)->assertJsonPath('features.pppoe', true);
    }
}
