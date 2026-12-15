<?php

namespace Tests\Feature;

use App\Mail\AlarmeMail;
use App\Models\Contact;
use App\Models\Device;
use App\Models\User;
use App\Services\Noc\Monitor;
use App\Services\Noc\Notifier;
use App\Services\Noc\Runner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotificacaoTest extends TestCase
{
    use RefreshDatabase;

    private function mailOn(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.gmail.com', 'mail.from.address' => 'noc@codexbox.test']);
    }

    public function test_alarme_vai_so_para_quem_escolheu_o_aviso(): void
    {
        Mail::fake();
        Contact::create(['name' => 'Iann', 'email' => 'iann@teste.local', 'events' => ['link', 'pppoe']]);
        Contact::create(['name' => 'Só OLT', 'email' => 'olt@teste.local', 'events' => ['equipamento']]);
        Contact::create(['name' => 'Pausado', 'email' => 'p@teste.local', 'events' => ['link'], 'active' => false]);

        $this->assertSame(1, Notifier::alarm('critico', 'link', 'RB DW', 'Porta do link (ether2) CAIU', ['Interface' => 'ether2']));
        Mail::assertSent(AlarmeMail::class, fn ($m) => $m->hasTo('iann@teste.local') && $m->category === 'link');
        Mail::assertNotSent(AlarmeMail::class, fn ($m) => $m->hasTo('olt@teste.local') || $m->hasTo('p@teste.local'));
        $this->assertSame(0, Notifier::alarm('info', 'link', 'x', 'y'));
    }

    public function test_email_tem_as_duas_logos_e_os_detalhes(): void
    {
        $m = new AlarmeMail('critico', 'pppoe', 'RB DW Telecom', 'Queda em massa de PPPoE: 56 → 0 sessões (100%)', ['Antes' => '56 sessões']);
        $this->assertSame('[CRÍTICO] DW Telecom · Queda em massa de PPPoE · RB DW Telecom', $m->envelope()->subject);
        $html = $m->render();
        $this->assertStringContainsString('alt="CODEXBOX"', $html);
        $this->assertStringContainsString('alt="DW Telecom"', $html);
        $this->assertSame(2, substr_count($html, 'src="data:image') + substr_count($html, 'src="cid:'));
        $this->assertStringContainsString('56 sessões', $html);
        $this->assertStringContainsString('Queda em massa de PPPoE', $html);
    }

    public function test_falha_de_coleta_so_avisa_na_segunda_vez(): void
    {
        Mail::fake();
        $this->mailOn();
        Contact::create(['name' => 'Iann', 'email' => 'iann@teste.local', 'events' => ['link']]);
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22]);
        $runner = new \App\Services\Noc\MikrotikRunner($d, new Monitor);
        $runner->failed(new \RuntimeException('timeout'));
        Mail::assertNothingSent();
        $runner->failed(new \RuntimeException('timeout'));
        Mail::assertSent(AlarmeMail::class, fn ($m) => $m->category === 'link' && $m->level === 'critico');
    }

    public function test_admin_cadastra_contato_e_envia_teste(): void
    {
        Mail::fake();
        $this->mailOn();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/notificacoes', [
            'name' => 'Wende', 'email' => 'Wende@Teste.local', 'phone' => '11 91234-5678', 'events' => ['link', 'pppoe'], 'active' => '1',
        ])->assertRedirect('/admin/notificacoes');
        $c = Contact::first();
        $this->assertSame(['wende@teste.local', ['link', 'pppoe']], [$c->email, $c->events]);

        $this->actingAs($admin)->get('/admin/notificacoes')->assertOk()->assertSee('Wende')->assertSee('noc@codexbox.test');
        $this->actingAs($admin)->post("/admin/notificacoes/{$c->id}/teste")->assertSessionHas('ok');
        Mail::assertSent(AlarmeMail::class, fn ($m) => $m->hasTo('wende@teste.local') && $m->level === 'teste');

        $this->actingAs($admin)->post('/admin/notificacoes', ['name' => 'Sem nada'])->assertSessionHasErrors('email');
        $this->actingAs(User::factory()->create(['role' => 'visualizador']))->get('/admin/notificacoes')->assertForbidden();
    }

    public function test_sem_smtp_avisa_que_falta_configurar(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.gmail.com', 'mail.from.address' => null]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/notificacoes')->assertSee('ainda não está configurado');
        $this->actingAs($admin)->post('/admin/notificacoes/teste')->assertSessionHasErrors('email');
    }

    public function test_cadastra_porta_snmp_e_ping(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/admin/equipamentos', [
            'name' => 'Switch POP', 'type' => 'snmp', 'host' => '10.9.9.9', 'port' => 161, 'password' => 'comunidade',
            'interface' => 'ether5', 'capacity_mbps' => 1000, 'is_link' => '1', 'active' => '1',
        ])->assertRedirect('/admin/equipamentos');
        $sw = Device::where('type', 'snmp')->first();
        $this->assertSame(['host' => '10.9.9.9', 'port' => 161, 'community' => 'comunidade', 'interface' => 'ether5', 'capacity_mbps' => 1000.0, 'is_link' => true], $sw->snmpConfig());
        $this->assertNotSame('comunidade', DB::table('noc_devices')->where('id', $sw->id)->value('password'));

        $this->actingAs($admin)->post('/admin/equipamentos', ['name' => 'Roteador POP', 'type' => 'ping', 'host' => '10.9.9.1', 'active' => '1'])
            ->assertRedirect('/admin/equipamentos');
        $this->assertSame(0, Device::where('type', 'ping')->first()->port);
        $this->actingAs($admin)->post('/admin/equipamentos', ['name' => 'x', 'type' => 'snmp', 'host' => '10.9.9.9', 'port' => 161])
            ->assertSessionHasErrors('interface');

        $o = $this->actingAs($admin)->getJson('/api/overview')->assertOk()->json('others');
        $this->assertSame(['Roteador POP', 'Switch POP'], array_column($o, 'name'));
    }
}
