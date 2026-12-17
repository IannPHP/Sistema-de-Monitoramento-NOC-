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

    public function test_falha_de_coleta_do_host_avisa_na_segunda_vez_e_da_rb_na_primeira(): void
    {
        Mail::fake();
        $this->mailOn();
        Contact::create(['name' => 'Iann', 'email' => 'iann@teste.local', 'events' => ['link', 'equipamento']]);
        $h = Device::create(['name' => 'Switch', 'type' => 'host', 'host' => '10.0.0.2', 'port' => 0]);
        $host = new \App\Services\Noc\HostRunner($h, new Monitor);
        $host->failed(new \RuntimeException('timeout'));
        Mail::assertNothingSent();
        $host->failed(new \RuntimeException('timeout'));
        Mail::assertSent(AlarmeMail::class, fn ($m) => $m->category === 'equipamento');

        // a RB já tenta 2 conexões dentro da mesma coleta: avisa na 1ª
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22]);
        (new \App\Services\Noc\MikrotikRunner($d, new Monitor))->failed(new \RuntimeException('timeout'));
        Mail::assertSent(AlarmeMail::class, fn ($m) => $m->category === 'link' && $m->level === 'desastre');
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

    public function test_cadastra_host_com_verificacoes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('/admin/equipamentos/novo?tipo=host')->assertOk()->assertSee('Verificações')->assertSee('Valor SNMP (OID)');
        $this->actingAs($admin)->post('/admin/equipamentos', [
            'name' => 'Switch POP', 'type' => 'host', 'host' => '10.9.9.9', 'port' => 161, 'password' => 'comunidade', 'active' => '1',
            'checks' => [
                ['type' => 'ping', 'name' => 'Ping', 'interval_s' => 30, 'category' => 'equipamento', 'active' => '1', 'max_ms' => 50],
                ['type' => 'snmp_port', 'name' => 'Uplink', 'interval_s' => 30, 'category' => 'link', 'active' => '1', 'interface' => 'ether5'],
                ['type' => 'tcp', 'name' => 'Winbox', 'interval_s' => 60, 'category' => 'porta', 'active' => '1', 'port' => 8291],
            ],
        ])->assertRedirect('/admin/equipamentos');
        $sw = Device::where('type', 'host')->first();
        $this->assertSame(['host' => '10.9.9.9', 'port' => 161, 'community' => 'comunidade'], $sw->snmpConfig());
        $this->assertNotSame('comunidade', DB::table('noc_devices')->where('id', $sw->id)->value('password'));
        $this->assertSame(['Ping', 'Uplink', 'Winbox'], $sw->checks->pluck('name')->all());
        $this->assertSame(['interface' => 'ether5'], $sw->checks[1]->params);
        $this->assertSame('link', $sw->checks[1]->category);

        // editar: remove o ping, muda o TCP, mantém os ids
        $ids = $sw->checks->pluck('id')->all();
        $this->actingAs($admin)->put("/admin/equipamentos/{$sw->id}", [
            'name' => 'Switch POP', 'type' => 'host', 'host' => '10.9.9.9', 'port' => 161, 'active' => '1',
            'checks' => [
                ['id' => $ids[1], 'type' => 'snmp_port', 'name' => 'Uplink', 'interval_s' => 30, 'category' => 'link', 'active' => '1', 'interface' => 'ether5'],
                ['id' => $ids[2], 'type' => 'tcp', 'name' => 'SSH', 'interval_s' => 60, 'category' => 'porta', 'active' => '1', 'port' => 22],
            ],
        ])->assertRedirect('/admin/equipamentos');
        $sw->refresh();
        $this->assertSame([$ids[1], $ids[2]], $sw->checks->pluck('id')->all());
        $this->assertSame(['port' => 22], $sw->checks[1]->params);
        $this->assertSame('comunidade', $sw->snmpConfig()['community']);   // em branco = mantém

        // TCP sem porta é recusado
        $this->actingAs($admin)->post('/admin/equipamentos', ['name' => 'x', 'type' => 'host', 'host' => '10.0.0.5', 'active' => '1',
            'checks' => [['type' => 'tcp', 'name' => 'x']]])->assertSessionHasErrors('checks.0.port');

        $o = $this->actingAs($admin)->getJson('/api/overview')->assertOk()->json('others');
        $this->assertSame('Switch POP', $o[0]['name']);
        $this->assertSame(['Uplink', 'SSH'], array_column($o[0]['checks'], 'name'));
    }

    public function test_verificacao_do_host_alarma_na_segunda_falha(): void
    {
        Mail::fake();
        $this->mailOn();
        Contact::create(['name' => 'Iann', 'email' => 'iann@teste.local', 'events' => ['link']]);
        $srv = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
        fclose($srv);   // porta fechada
        $h = Device::create(['name' => 'Roteador POP', 'type' => 'host', 'host' => '127.0.0.1', 'port' => 161]);
        \App\Models\Check::create(['device_id' => $h->id, 'type' => 'tcp', 'name' => 'BGP', 'interval_s' => 10, 'category' => 'link', 'params' => ['port' => $port]]);

        $runner = new \App\Services\Noc\HostRunner($h, new Monitor);
        $runner->tick(1000);
        Mail::assertNothingSent();
        $runner->tick(1005);   // antes do intervalo: não roda
        $runner->tick(1010);
        Mail::assertSent(AlarmeMail::class, fn ($m) => $m->category === 'link' && str_contains($m->text, 'BGP'));
        $this->assertCount(1, $runner->alerts());
    }
}
