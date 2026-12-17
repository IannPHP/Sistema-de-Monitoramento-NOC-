<?php

namespace Tests\Feature;

use App\Models\Alarm;
use App\Models\Device;
use App\Models\User;
use App\Services\Noc\Alarms;
use App\Services\Noc\Monitor;
use App\Services\Noc\Runner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlarmesTest extends TestCase
{
    use RefreshDatabase;

    private function alert(string $key, string $msg = 'Porta do link (ether2) CAIU', string $level = 'desastre'): array
    {
        return ['device_id' => 1, 'key' => $key, 'level' => $level, 'source' => 'RB DW', 'message' => $msg, 'category' => 'link'];
    }

    public function test_alerta_abre_alarme_e_fecha_quando_volta(): void
    {
        $t = 1_800_000_000;
        Alarms::sync([$this->alert('wan_down')], $t, $t - 3600);
        Alarms::sync([$this->alert('wan_down')], $t + 15, $t - 3600);
        $this->assertSame(1, Alarm::count());
        $a = Alarm::first();
        $this->assertTrue($a->isOpen());
        $this->assertSame('link', $a->category);

        Alarms::sync([], $t + 60, $t - 3600);
        $a->refresh();
        $this->assertSame($t + 60, $a->resolved_at);
        $this->assertSame('1m 0s', Alarm::duration($a->seconds()));

        // voltou a cair: é um alarme novo, como no Zabbix
        Alarms::sync([$this->alert('wan_down')], $t + 120, $t - 3600);
        $this->assertSame(2, Alarm::count());
    }

    public function test_logo_depois_de_reiniciar_nao_fecha_alarme_antigo(): void
    {
        $t = 1_800_000_000;
        Alarms::sync([$this->alert('pon_1', 'PON 1 sem ONU online')], $t, $t - 3600);
        // o coletor reiniciou agora e ainda não sabe do alerta
        Alarms::sync([], $t + 30, $t + 20);
        $this->assertTrue(Alarm::first()->isOpen());
        // depois de 5 minutos rodando, se o alerta não voltou, o alarme é fechado
        Alarms::sync([], $t + 330, $t + 20);
        $this->assertFalse(Alarm::first()->isOpen());
    }

    public function test_monitor_grava_alarme_dos_alertas_do_equipamento(): void
    {
        $d = Device::create(['name' => 'Host POP', 'type' => 'host', 'host' => '10.0.0.9', 'port' => 161]);
        $monitor = new Monitor;
        $runner = new class($d, $monitor) extends Runner {
            public function tick(int $now): void {}
            public function liga(): void { $this->flag('c7_down', true, 'host_falha', 'Ping: sem resposta', 'Ping ok', 'porta'); }
        };
        $runner->liga();
        $alerts = $runner->alerts();
        $this->assertSame('c7_down', $alerts[0]['key']);
        $this->assertSame('porta', $alerts[0]['category']);
        Alarms::sync($alerts, time());
        $this->assertDatabaseHas('noc_alarms', ['device_id' => $d->id, 'key' => 'c7_down', 'source' => 'Host POP', 'resolved_at' => null]);
    }

    public function test_tecnico_reconhece_e_comenta(): void
    {
        $tec = User::factory()->create(['name' => 'Jose Ian', 'role' => 'tecnico']);
        Alarms::sync([$this->alert('wan_down')], time() - 600);
        $a = Alarm::first();

        $this->actingAs($tec)->get('/alarmes')->assertOk()
            ->assertSee('Porta do link (ether2) CAIU')->assertSee('PROBLEMA')->assertSee('Atualizar')->assertSee('Reconhecer este alarme');

        $this->actingAs($tec)->from('/alarmes')->post("/alarmes/{$a->id}", ['acao' => 'reconhecer', 'mensagem' => 'Operadora abriu chamado'])
            ->assertRedirect('/alarmes');
        $a->refresh();
        $this->assertTrue($a->isAcked());
        $this->assertSame('Jose Ian', $a->acked_by_name);
        $this->assertDatabaseHas('noc_alarm_notes', ['alarm_id' => $a->id, 'action' => 'reconheceu', 'message' => 'Operadora abriu chamado']);

        $this->actingAs($tec)->post("/alarmes/{$a->id}", ['acao' => 'comentar', 'mensagem' => 'Técnico a caminho']);
        $this->assertSame(2, $a->notes()->count());
        // comentário vazio não vale
        $this->actingAs($tec)->post("/alarmes/{$a->id}", ['acao' => 'comentar', 'mensagem' => ' '])->assertSessionHasErrors('mensagem');

        $page = $this->actingAs($tec)->get('/alarmes')->assertOk();
        $page->assertSee('Desfazer o reconhecimento')->assertSee('Técnico a caminho')->assertSee('ackpill', false);

        $this->actingAs($tec)->post("/alarmes/{$a->id}", ['acao' => 'desfazer']);
        $this->assertFalse($a->refresh()->isAcked());

        // filtro: só sem reconhecimento
        $this->actingAs($tec)->get('/alarmes?pendentes=1')->assertSee('Porta do link (ether2) CAIU');
    }

    public function test_visualizador_ve_mas_nao_reconhece(): void
    {
        $v = User::factory()->create(['role' => 'visualizador']);
        Alarms::sync([$this->alert('wan_down')], time());
        $a = Alarm::first();
        $this->actingAs($v)->get('/alarmes')->assertOk()->assertSee('Detalhes')->assertDontSee('Reconhecer este alarme');
        $this->actingAs($v)->post("/alarmes/{$a->id}", ['acao' => 'reconhecer'])->assertForbidden();
        $this->assertFalse($a->refresh()->isAcked());
    }

    public function test_resolvidos_e_lista_vazia(): void
    {
        $u = User::factory()->create(['role' => 'admin']);
        $this->actingAs($u)->get('/alarmes')->assertOk()->assertSee('Nenhum alarme ativo');
        $t = time() - 7200;
        Alarms::sync([$this->alert('wan_full', 'Link acima de 90% da capacidade', 'atencao')], $t, $t - 3600);
        Alarms::sync([], $t + 900, $t - 3600);
        $this->actingAs($u)->get('/alarmes')->assertSee('Nenhum alarme ativo');
        $this->actingAs($u)->get('/alarmes?status=resolvidos')->assertSee('Link acima de 90% da capacidade')->assertSee('RESOLVIDO')->assertSee('15m 0s');
    }

    public function test_menu_lateral_em_todas_as_telas(): void
    {
        $u = User::factory()->create(['role' => 'admin']);
        Alarms::sync([$this->alert('wan_down')], time());
        foreach (['/', '/alarmes', '/relatorios', '/admin/equipamentos', '/admin/usuarios'] as $url) {
            $this->actingAs($u)->get($url)->assertOk()->assertSee('sidemenu', false)->assertSee('Alarmes')->assertSee('sm-badge crit', false);
        }
        $v = User::factory()->create(['role' => 'visualizador']);
        $this->actingAs($v)->get('/')->assertOk()->assertSee('sidemenu', false)->assertDontSee('/admin/equipamentos', false);
    }

    public function test_sino_do_painel_conta_alarmes_sem_reconhecimento(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/overview')->assertJsonPath('alarms.count', 0);

        $t = 1_800_000_000;
        Alarms::sync([$this->alert('wan_down'), $this->alert('ppp_x', 'Cliente PPPoE x caiu', 'atencao')], $t, $t - 3600);
        $this->actingAs($user)->getJson('/api/overview')->assertJsonPath('alarms.count', 2)->assertJsonPath('alarms.crit', true);
        $this->actingAs($user)->get('/')->assertSee('id="bell"', false)->assertDontSee('id="alert"', false);
    }
}
