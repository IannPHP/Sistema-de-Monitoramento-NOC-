<?php

namespace Tests\Feature;

use App\Mail\AlarmeMail;
use App\Models\AlarmRule;
use App\Models\Contact;
use App\Models\Device;
use App\Models\User;
use App\Services\Noc\Monitor;
use App\Services\Noc\Runner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegrasAlarmeTest extends TestCase
{
    use RefreshDatabase;

    private function runner(Device $d): Runner
    {
        return new class($d, new Monitor) extends Runner {
            public function tick(int $now): void {}
            public function set(string $key, bool $on, string $rule, ?string $override = null): void
            {
                $this->flag($key, $on, $rule, "alerta {$key}", "{$key} ok", 'link', [], $override);
            }
        };
    }

    private function mailOn(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.gmail.com', 'mail.from.address' => 'noc@codexbox.test']);
    }

    public function test_classes_padrao(): void
    {
        $this->assertSame(['active' => true, 'level' => 'desastre'], AlarmRule::resolve('link_caiu'));
        $this->assertSame('atencao', AlarmRule::resolve('link_cheio')['level']);
        $this->assertSame('critico', AlarmRule::resolve('pon_sem_onu')['level']);
        // verificação de host com classe própria ou sem alarme
        $this->assertSame('desastre', AlarmRule::resolve('host_falha', 'desastre')['level']);
        $this->assertFalse(AlarmRule::resolve('host_falha', 'off')['active']);
    }

    public function test_admin_muda_classe_e_desliga_alarme(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/regras-de-alarme')->assertOk()
            ->assertSee('Queda em massa de PPPoE')->assertSee('Desastre')->assertSee('Atenção');

        $regras = [];
        foreach (AlarmRule::RULES as $code => [, , $level]) {
            $regras[$code] = ['level' => $level, 'active' => '1'];
        }
        $regras['pppoe_queda']['level'] = 'critico';
        $regras['link_cheio']['active'] = '0';
        $this->actingAs($admin)->put('/admin/regras-de-alarme', ['regras' => $regras])
            ->assertRedirect('/admin/regras-de-alarme')->assertSessionHas('ok');

        $this->assertSame(['active' => true, 'level' => 'critico'], AlarmRule::resolve('pppoe_queda'));
        $this->assertFalse(AlarmRule::resolve('link_cheio')['active']);

        $this->actingAs($admin)->put('/admin/regras-de-alarme', ['regras' => ['link_caiu' => ['level' => 'grave']]])
            ->assertSessionHasErrors('regras.link_caiu.level');

        $this->actingAs($admin)->post('/admin/regras-de-alarme/padrao')->assertRedirect();
        $this->assertSame('desastre', AlarmRule::resolve('pppoe_queda')['level']);
        $this->assertTrue(AlarmRule::resolve('link_cheio')['active']);
    }

    public function test_alarme_desligado_nao_aparece_nem_manda_email(): void
    {
        Mail::fake();
        $this->mailOn();
        Contact::create(['name' => 'Jose Ian', 'email' => 'ian@teste.local', 'events' => ['link']]);
        $d = Device::create(['name' => 'RB DW', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22]);
        AlarmRule::create(['code' => 'link_cheio', 'active' => false, 'level' => 'atencao']);
        AlarmRule::create(['code' => 'link_caiu', 'active' => true, 'level' => 'critico']);

        $r = $this->runner($d);
        $r->set('wan_full', true, 'link_cheio');
        $r->set('wan_down', true, 'link_caiu');
        Mail::assertSent(AlarmeMail::class, 1);
        Mail::assertSent(AlarmeMail::class, fn ($m) => $m->level === 'critico' && $m->text === 'alerta wan_down');

        $alerts = $r->alerts();
        $this->assertCount(1, $alerts);
        $this->assertSame(['wan_down', 'critico'], [$alerts[0]['key'], $alerts[0]['level']]);
        // o desligado fica só no registro de eventos
        $this->assertTrue(DB::table('noc_events')->where('message', 'alerta wan_full')->where('level', 'info')->exists());

        // ligou de novo na Administração: passa a aparecer no próximo ciclo
        AlarmRule::where('code', 'link_cheio')->update(['active' => true]);
        AlarmRule::forget();
        $this->assertCount(2, $r->alerts());
    }

    public function test_classe_propria_da_verificacao_de_host(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/equipamentos', [
            'name' => 'Switch POP', 'type' => 'host', 'host' => '10.0.0.20', 'active' => '1',
            'checks' => [
                ['type' => 'ping', 'name' => 'Ping', 'interval_s' => 30, 'category' => 'equipamento', 'severity' => 'desastre', 'active' => '1'],
                ['type' => 'tcp', 'name' => 'SSH', 'port' => 22, 'interval_s' => 60, 'category' => 'equipamento', 'severity' => 'off', 'active' => '1'],
                ['type' => 'tcp', 'name' => 'Web', 'port' => 80, 'interval_s' => 60, 'category' => 'equipamento', 'severity' => '', 'active' => '1'],
            ],
        ])->assertRedirect();
        $this->assertSame(['desastre', 'off', null], Device::where('name', 'Switch POP')->first()->checks()->orderBy('position')->pluck('severity')->all());
        $this->actingAs($admin)->get('/admin/regras-de-alarme')->assertSee('Não alarma')->assertSee('Switch POP');

        $d = Device::where('name', 'Switch POP')->first();
        $r = $this->runner($d);
        $r->set('c1_down', true, 'host_falha', 'desastre');
        $r->set('c2_down', true, 'host_falha', 'off');
        $r->set('c3_down', true, 'host_falha');
        $levels = collect($r->alerts())->pluck('level', 'key')->all();
        $this->assertSame(['c1_down' => 'desastre', 'c3_down' => 'critico'], $levels);
    }

    public function test_so_admin_e_tecnico_mexem_nas_regras(): void
    {
        $tec = User::factory()->create(['role' => 'tecnico']);
        $this->actingAs($tec)->get('/admin/regras-de-alarme')->assertOk();
        $v = User::factory()->create(['role' => 'visualizador']);
        $this->actingAs($v)->get('/admin/regras-de-alarme')->assertForbidden();
        $this->actingAs($v)->post('/admin/regras-de-alarme/padrao')->assertForbidden();
    }
}
