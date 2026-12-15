<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcessoTest extends TestCase
{
    use RefreshDatabase;

    public function test_sem_login_vai_para_a_tela_de_login(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->getJson('/api/overview')->assertUnauthorized();
    }

    public function test_logado_ve_o_painel_e_a_api(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertOk()->assertSee('Painel NOC');
        $this->actingAs($user)->getJson('/api/overview')->assertOk()->assertJsonStructure(['wan', 'pppoe', 'alerts']);
        $this->actingAs($user)->getJson('/api/series?group=wan&range=24h')->assertOk()->assertJsonStructure(['ts', 'series']);
    }
}
