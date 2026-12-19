<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\Noc\MikrotikRunner;
use App\Services\Noc\MikrotikSsh;
use App\Services\Noc\Monitor;
use App\Services\Noc\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Ping feito pela RB (perda e latência) e alarmes de PPPoE (queda em massa e mínimo). */
class PingPppoeTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_as_linhas_de_ping_da_rb(): void
    {
        $raw = implode("\n", [
            'PING|8.8.8.8|12ms500us|', 'PING|8.8.8.8|13ms500us|', 'PING|8.8.8.8||timeout', 'PING|8.8.8.8|00:00:00.014|',
            'PINGN|1.1.1.1|10|7',
            'PINGE|9.9.9.9',
            'LINK|link-ok|1Gbps',
        ]);
        $p = MikrotikSsh::parse($raw);
        $r = MikrotikSsh::pingResults($p['ping'], ['8.8.8.8', '1.1.1.1', '9.9.9.9', '4.4.4.4'], 4);

        $this->assertSame(25.0, $r['8.8.8.8']['loss']);
        $this->assertSame(3, $r['8.8.8.8']['received']);
        $this->assertEqualsWithDelta(13.33, $r['8.8.8.8']['rtt'], 0.01);
        $this->assertSame(30.0, $r['1.1.1.1']['loss']);      // só a contagem (sem as-value)
        $this->assertStringContainsString('test', $r['9.9.9.9']['error']);   // sem permissão
        $this->assertNotNull($r['4.4.4.4']['error']);        // nenhuma linha
        $this->assertSame(1.0, MikrotikSsh::pingMs('1ms'));
        $this->assertSame(1020.0, MikrotikSsh::pingMs('1s20ms'));
        $this->assertEqualsWithDelta(0.345, MikrotikSsh::pingMs('345us'), 1e-9);
    }

    public function test_script_so_aceita_destino_valido(): void
    {
        $s = (new MikrotikSsh(['wan_interface' => 'ether2', 'ping_targets' => ['8.8.8.8'], 'ping_count' => 10]))->script();
        $this->assertStringContainsString('/ping 8.8.8.8 count=10 interval=150ms as-value', $s);
        $this->assertStringEndsWith('on-error={:put "LINK||"}', $s);   // LINK continua sendo a última linha

        $this->expectException(\RuntimeException::class);
        (new MikrotikSsh(['wan_interface' => 'ether2', 'ping_targets' => ['8.8.8.8;/system reboot']]))->script();
    }

    /** RB com coleta falsa: cada tick devolve o próximo resultado da fila. */
    private function runner(Device $d, array &$queue): MikrotikRunner
    {
        $runner = new MikrotikRunner($d, new Monitor);
        $fake = new class($d->mikrotikConfig(), $queue) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array &$queue)
            {
                parent::__construct($cfg);
            }

            public function poll(): array
            {
                $next = array_shift($this->queue);
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        };
        $prop = new \ReflectionProperty(MikrotikRunner::class, 'ssh');
        $prop->setValue($runner, $fake);

        return $runner;
    }

    private function coleta(int $clients, ?float $loss = 0, ?float $rtt = 10): array
    {
        $sessions = [];
        for ($i = 0; $i < $clients; $i++) {
            $sessions[] = ['user' => "cli{$i}", 'address' => '', 'mac' => '', 'uptime_s' => 1, 'service' => 'pppoe',
                'down_bps' => null, 'up_bps' => null, 'down_bytes' => null, 'up_bytes' => null];
        }

        return [
            'samples' => ['wan.up' => 1, 'wan.rx_bps' => 1e6, 'wan.tx_bps' => 1e5, 'wan.rx_bytes' => null, 'wan.tx_bytes' => null, 'pppoe.count' => $clients],
            'info' => ['wan_up' => true], 'sessions' => $sessions, 'dt' => 15,
            'ping' => ['8.8.8.8' => ['sent' => 10, 'received' => (int) round(10 - ($loss ?? 0) / 10), 'loss' => $loss, 'rtt' => $rtt, 'error' => null]],
        ];
    }

    private function active(MikrotikRunner $r): array
    {
        return array_column($r->alerts(), 'level', 'key');
    }

    public function test_perda_de_pacote_alarma_na_segunda_coleta_e_normaliza(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether2', 'ping_targets' => '8.8.8.8', 'ping_loss_pct' => 20, 'ping_max_ms' => 80]]);
        $q = [$this->coleta(60, 30), $this->coleta(60, 40), $this->coleta(60, 0), $this->coleta(60, 0),
            $this->coleta(60, 0, 120), $this->coleta(60, 0, 130)];
        $r = $this->runner($d, $q);

        $r->tick(1000);
        $this->assertArrayNotHasKey('ping_loss_8_8_8_8', $this->active($r));   // 1 coleta só não alarma
        $r->tick(1015);
        $this->assertSame('critico', $this->active($r)['ping_loss_8_8_8_8']);
        $r->tick(1030);
        $this->assertArrayHasKey('ping_loss_8_8_8_8', $this->active($r));      // 1 boa ainda não fecha
        $r->tick(1045);
        $this->assertArrayNotHasKey('ping_loss_8_8_8_8', $this->active($r));
        $r->tick(1060);
        $r->tick(1075);
        $this->assertSame('atencao', $this->active($r)['ping_rtt_8_8_8_8']);

        $last = Store::latest([$d->key('ping.8_8_8_8.rtt')], PHP_INT_MAX);
        $this->assertEquals(130, $last[$d->key('ping.8_8_8_8.rtt')]);
        $this->assertTrue(\DB::table('noc_events')->where('message', 'like', '%perda de pacotes de 40%')->exists());
    }

    public function test_queda_em_massa_de_pppoe_usa_os_limites_da_rb(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether2', 'pppoe_drop_pct' => 10, 'pppoe_drop_min' => 5, 'pppoe_min' => 40]]);
        // 67 → 66 (só 1 caiu: não alarma) → 62 → 58 (queda aos poucos: 9 de 67 em 30 s) → volta
        $q = [$this->coleta(67), $this->coleta(66), $this->coleta(62), $this->coleta(58), $this->coleta(60), $this->coleta(30)];
        $r = $this->runner($d, $q);

        $r->tick(1000);
        $r->tick(1015);
        $this->assertArrayNotHasKey('pppoe_drop', $this->active($r));
        $r->tick(1030);
        $this->assertArrayNotHasKey('pppoe_drop', $this->active($r));   // 5 de 67 = 7%: abaixo dos 10%
        $r->tick(1045);
        $this->assertSame('desastre', $this->active($r)['pppoe_drop']);
        $r->tick(1060);
        $this->assertArrayNotHasKey('pppoe_drop', $this->active($r));   // 60 ≥ 80% de 67
        $r->tick(1075);
        $this->assertSame('atencao', $this->active($r)['pppoe_low']);  // 30 abaixo do mínimo de 40
    }

    public function test_admin_salva_ping_e_limites_de_pppoe(): void
    {
        $u = User::factory()->create(['role' => 'admin']);
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22, 'options' => ['wan_interface' => 'ether2']]);
        $base = ['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 225, 'active' => 1, 'wan_interface' => 'ether2'];

        $this->actingAs($u)->put("/admin/equipamentos/{$d->id}", $base + ['ping_targets' => '8.8.8.8; reboot'])
            ->assertSessionHasErrors('ping_targets');
        $this->actingAs($u)->put("/admin/equipamentos/{$d->id}", $base + ['ping_targets' => '8.8.8.8,1.1.1.1', 'ping_loss_pct' => 15,
            'ping_max_ms' => 80, 'pppoe_drop_pct' => 8, 'pppoe_drop_min' => 4, 'pppoe_min' => 50])->assertSessionHasNoErrors();

        $cfg = $d->fresh()->mikrotikConfig();
        $this->assertSame(['8.8.8.8', '1.1.1.1'], $cfg['ping_targets']);
        $this->assertSame(15.0, $cfg['ping_loss_pct']);
        $this->assertSame(80.0, $cfg['ping_max_ms']);
        $this->assertSame(4, $cfg['pppoe_drop_min']);
        $this->assertSame(50, $cfg['pppoe_min']);
    }

    public function test_soma_as_portas_da_olt_como_uma_lag(): void
    {
        $this->assertSame([['PON1', 'ether6'], ['ether4', 'ether4']], Device::labeled('PON1=ether6, ether4'));
        $raws = [
            "IF|ether6|1000|5000|true|*6\nIF|ether4|2000|8000|true|*4\nLINK|link-ok|1Gbps",
            "IF|ether6|2000|10000|true|*6\nIF|ether4|4000|18000|true|*4\nLINK|link-ok|1Gbps",
        ];
        $ssh = new class(['wan_interface' => 'ether2', 'olt_ports' => [['PON1', 'ether6'], ['PON2', 'ether4']]], $raws) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array $raws)
            {
                parent::__construct($cfg);
            }

            public function raw(): string
            {
                return array_shift($this->raws);
            }
        };
        $ssh->poll();
        usleep(200000);
        $r = $ssh->poll();
        $s = $r['samples'];
        // download da OLT = o que sai da RB (tx): ether6 +5000 B e ether4 +10000 B
        $this->assertEqualsWithDelta($s['oltport.ether6.down_bps'] + $s['oltport.ether4.down_bps'], $s['oltport.down_bps'], 0.001);
        $this->assertEqualsWithDelta(2 * $s['oltport.ether6.down_bps'], $s['oltport.ether4.down_bps'], 0.001);
        $this->assertSame(['PON1', 'PON2'], array_column($r['info']['olt_ports'], 'label'));
    }

    public function test_guarda_os_logins_e_mostra_os_offline(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether2', 'ppp_ignore' => 'cli0', 'pppoe_offline_days' => 1]]);
        $q = [$this->coleta(5), $this->coleta(3), $this->coleta(3)];
        $r = $this->runner($d, $q);
        $r->tick(1000);
        $r->tick(1015);
        // cli0 é ignorado; cli3 e cli4 caíram
        $this->assertEquals(2, Store::latest([$d->key('pppoe.offline')], PHP_INT_MAX)[$d->key('pppoe.offline')]);
        $u = User::factory()->create(['role' => 'visualizador']);
        Store::setState($d->key('sessions'), array_slice($this->coleta(3)['sessions'], 1), time());
        $j = $this->actingAs($u)->getJson('/api/pppoe?rb='.$d->id)->json();
        $this->assertEqualsCanonicalizing(['cli3', 'cli4'], array_column($j['offline'], 'user'));
        // offline há mais de 1 dia sai da lista
        $r->tick(1015 + 86401);
        $this->assertEquals(0, Store::latest([$d->key('pppoe.offline')], PHP_INT_MAX)[$d->key('pppoe.offline')]);
    }

    public function test_rb_pinga_a_olt_e_alarma_sem_resposta(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether2', 'olt_ping_ip' => '192.168.0.88']]);
        $ssh = new MikrotikSsh($d->mikrotikConfig());
        $this->assertStringContainsString('/ping 192.168.0.88 count=', $ssh->script());
        $c = fn ($loss, $rtt) => ['olt_ping' => ['sent' => 10, 'received' => 10 - (int) ($loss / 10), 'loss' => $loss, 'rtt' => $rtt, 'error' => null]] + $this->coleta(5);
        $q = [$c(0.0, 1.4), $c(100.0, null), $c(100.0, null), $c(0.0, 1.2)];
        $r = $this->runner($d, $q);
        $r->tick(1000);
        $this->assertEquals(1.4, Store::latest([$d->key('oltping.rtt')], PHP_INT_MAX)[$d->key('oltping.rtt')]);
        $r->tick(1015);
        $this->assertArrayNotHasKey('olt_ping_down', $this->active($r));
        $r->tick(1030);
        $this->assertSame('critico', $this->active($r)['olt_ping_down']);
        $r->tick(1045);
        $this->assertArrayNotHasKey('olt_ping_down', $this->active($r));
        $this->assertSame('192.168.0.88', Store::getState($d->key('rb'))[1]['olt_ping']['target']);
    }

    public function test_alarma_cada_cliente_pppoe_que_cai(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether2', 'pppoe_client_down_min' => 5, 'pppoe_drop_min' => 100]]);
        $q = [$this->coleta(4), $this->coleta(3), $this->coleta(3), $this->coleta(4)];
        $r = $this->runner($d, $q);
        $r->tick(1000);
        $r->tick(1015);                      // cli3 caiu agora: ainda não alarma
        $this->assertArrayNotHasKey('ppp_cli3', $this->active($r));
        $r->tick(1015 + 300);                // 5 min depois
        $this->assertSame('atencao', $this->active($r)['ppp_cli3']);
        $this->assertTrue(\DB::table('noc_events')->where('message', 'Cliente PPPoE cli3 caiu')->exists());
        $r->tick(1015 + 315);                // voltou
        $this->assertArrayNotHasKey('ppp_cli3', $this->active($r));
        $this->assertTrue(\DB::table('noc_events')->where('message', 'Cliente PPPoE cli3 voltou')->exists());
    }

    public function test_rb_pinga_os_equipamentos_da_rede_e_alarma_quem_cai(): void
    {
        $d = Device::create(['name' => 'RB Casa', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether1 | LINK WEB', 'ping_targets' => 'Google=8.8.8.8',
                'equip_targets' => 'Deco Sala=10.11.12.3, Huawei=10.11.12.6, Google=8.8.8.8']]);
        $ssh = new MikrotikSsh($d->mikrotikConfig());
        $this->assertSame(['10.11.12.3', '10.11.12.6'], $ssh->equipTargets());   // 8.8.8.8 já é pingado como site
        $this->assertStringContainsString('/ping 10.11.12.3 count=2 ', $ssh->script());

        // parse: equipamentos vêm na coleta, com nome
        $raw = "IF|ether1 | LINK WEB|1|2|true|*1\nPING|10.11.12.3|1ms200us|\nPING|10.11.12.3|1ms|\nPING|10.11.12.6||timeout\nPING|10.11.12.6||timeout\nLINK|link-ok|1Gbps";
        $fake = new class($d->mikrotikConfig(), $raw) extends MikrotikSsh
        {
            public function __construct(array $cfg, private string $out)
            {
                parent::__construct($cfg);
            }

            public function raw(): string
            {
                return $this->out;
            }
        };
        $eq = array_column($fake->poll()['equip'], null, 'label');
        $this->assertSame(0.0, $eq['Deco Sala']['loss']);
        $this->assertSame(100.0, $eq['Huawei']['loss']);

        $e = fn ($deco) => ['equip' => [
            ['label' => 'Deco Sala', 'target' => '10.11.12.3', 'sent' => 2, 'received' => $deco ? 2 : 0, 'loss' => $deco ? 0.0 : 100.0, 'rtt' => $deco ? 1.1 : null, 'error' => null],
            ['label' => 'Huawei', 'target' => '10.11.12.6', 'sent' => 2, 'received' => 2, 'loss' => 0.0, 'rtt' => 2.0, 'error' => null],
        ]] + $this->coleta(0);
        $q = [$e(true), $e(false), $e(false), $e(true)];
        $r = $this->runner($d, $q);
        $r->tick(1000);
        $r->tick(1015);
        $this->assertArrayNotHasKey('equip_10_11_12_3', $this->active($r));
        $r->tick(1030);
        $this->assertSame('critico', $this->active($r)['equip_10_11_12_3']);
        $state = Store::getState($d->key('equip'))[1];
        $this->assertFalse($state[0]['up']);
        $r->tick(1045);
        $this->assertArrayNotHasKey('equip_10_11_12_3', $this->active($r));

        $q[] = $e(true);
        $r->tick(time());
        $u = \App\Models\User::factory()->create();
        $this->actingAs($u)->getJson('/api/overview')->assertJsonPath('equip.0.label', 'Deco Sala')->assertJsonPath('equip.0.up', true);
    }

    public function test_comando_cadastra_rb_com_equipamentos(): void
    {
        $this->artisan('noc:rb', ['nome' => 'RB Melazzi', '--host' => '203.0.113.10', '--porta' => 40123, '--wan' => 'ether1 | LINK WEB',
            '--pings' => 'Google=google.com, Internet=8.8.8.8', '--equipamentos' => 'Deco Sala=10.11.12.3, TP-Link Garagem=10.11.12.7'])
            ->expectsQuestion('Senha do SSH da RB', 'segredo-123')
            ->assertSuccessful();
        $d = Device::where('name', 'RB Melazzi')->firstOrFail();
        $cfg = $d->mikrotikConfig();
        $this->assertSame(40123, $d->port);
        $this->assertSame('segredo-123', $d->password);
        $this->assertSame('ether1 | LINK WEB', $cfg['wan_interface']);
        $this->assertSame(['google.com', '8.8.8.8'], $cfg['ping_targets']);
        $this->assertSame([['Deco Sala', '10.11.12.3'], ['TP-Link Garagem', '10.11.12.7']], $cfg['equip_list']);

        // atualizar só o usuário (Enter na senha) não apaga sites, equipamentos nem a porta
        $this->artisan('noc:rb', ['nome' => 'RB Melazzi', '--usuario' => 'monitor'])
            ->expectsQuestion('Senha do SSH da RB (Enter mantém a atual)', '')->assertSuccessful();
        $d->refresh();
        $cfg = $d->mikrotikConfig();
        $this->assertSame(['monitor', 40123, 'segredo-123', '203.0.113.10'], [$d->username, $d->port, $d->password, $d->host]);
        $this->assertSame(['google.com', '8.8.8.8'], $cfg['ping_targets']);
        $this->assertCount(2, $cfg['equip_list']);
        $this->assertSame('ether1 | LINK WEB', $cfg['wan_interface']);

        $this->artisan('noc:rb', ['nome' => 'X', '--host' => '1.2.3.4', '--equipamentos' => 'Mau=1.2.3.4; reboot'])->assertFailed();
    }

    public function test_porta_da_rb_acompanhada_alarma_quando_cai(): void
    {
        $d = Device::create(['name' => 'RB Casa', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether1', 'port_targets' => 'DVR=ether4 | DVR INTELBRAS, Switch=sfp1']]);
        $raw = fn ($up) => "IF|ether1|1|2|true|*1\nIF|ether4 | DVR INTELBRAS|100|200|".($up ? 'true' : 'false')."|*4\nIF|sfp1|5|5|true|*6\nLINK|link-ok|1Gbps";
        $fake = new class($d->mikrotikConfig(), [$raw(true), $raw(false)]) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array $outs)
            {
                parent::__construct($cfg);
            }

            public function raw(): string
            {
                return array_shift($this->outs);
            }
        };
        $p1 = $fake->poll();
        $this->assertSame(['DVR', 'ether4 | DVR INTELBRAS', true], [$p1['ports'][0]['label'], $p1['ports'][0]['interface'], $p1['ports'][0]['running']]);
        $this->assertContains('ether4 | DVR INTELBRAS', $p1['info']['interfaces']);
        $p2 = $fake->poll();
        $this->assertFalse($p2['ports'][0]['running']);

        $q = [['ports' => $p1['ports']] + $this->coleta(0), ['ports' => $p2['ports']] + $this->coleta(0), ['ports' => $p1['ports']] + $this->coleta(0)];
        $r = $this->runner($d, $q);
        $r->tick(time() - 30);
        $key = 'port_'.MikrotikSsh::metricKey('ether4 | DVR INTELBRAS');
        $this->assertArrayNotHasKey($key, $this->active($r));
        $r->tick(time() - 15);
        $this->assertSame('critico', $this->active($r)[$key]);
        $r->tick(time());
        $this->assertArrayNotHasKey($key, $this->active($r));

        // renomear no cadastro aparece no painel na hora
        $d->options = ['port_targets' => 'Câmeras=ether4 | DVR INTELBRAS, Switch=sfp1'] + $d->options;
        $d->save();
        $u = \App\Models\User::factory()->create();
        $this->actingAs($u)->getJson('/api/overview')->assertJsonPath('ports.0.label', 'Câmeras')->assertJsonPath('ports.0.running', true);

        $admin = \App\Models\User::factory()->create(['role' => 'admin']);
        $base = ['name' => 'RB Casa', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22, 'active' => 1, 'wan_interface' => 'ether1'];
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['port_targets' => 'X=ether4"; /system reboot'])->assertSessionHasErrors('port_targets');
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['port_targets' => 'DVR=ether4 | DVR INTELBRAS', 'equip_targets' => 'Deco Sala=10.11.12.3'])
            ->assertSessionHasNoErrors();
        $this->assertSame([['DVR', 'ether4 | DVR INTELBRAS']], $d->fresh()->mikrotikConfig()['port_list']);
        $this->actingAs($admin)->get("/admin/equipamentos/{$d->id}/editar")->assertOk()->assertSee('data-pairs="port_targets"', false);

        // ícone escolhido para a porta aparece no painel; código fora da lista é recusado
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['port_targets' => 'DVR=ether4 | DVR INTELBRAS',
            'item_icons' => json_encode(['p:ether4 | DVR INTELBRAS' => 'dvr', 'e:10.11.12.3' => 'wifi'])])->assertSessionHasNoErrors();
        $this->actingAs($u)->getJson('/api/overview')->assertJsonPath('ports.0.icon', 'dvr');
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['item_icons' => json_encode(['p:x' => '<script>'])])
            ->assertSessionHasErrors('item_icons');

        // nome livre, até emoji (ex.: "📶 Deco Sala | PRINCIPAL"): só aparece no painel, nunca vai para a RB
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['equip_targets' => '📶 Deco "Sala" | PRINCIPAL=10.11.12.3'])
            ->assertSessionHasNoErrors();
        $this->assertSame([['📶 Deco "Sala" | PRINCIPAL', '10.11.12.3']], $d->fresh()->mikrotikConfig()['equip_list']);
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['equip_targets' => str_repeat('x', 41).'=10.11.12.3'])
            ->assertSessionHasErrors('equip_targets');
    }

    public function test_consumo_por_ip_pela_fila_simples(): void
    {
        $d = Device::create(['name' => 'RB Casa', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether1', 'equip_targets' => 'Deco Sala=10.11.12.3, Rede=10.11.12.0/24']]);
        $ssh = new MikrotikSsh($d->mikrotikConfig());
        $this->assertStringContainsString('/queue simple find', $ssh->script());
        $this->assertSame(['10.11.12.3'], $ssh->equipTargets());   // faixa não é pingada
        $raw = fn ($up, $down) => "IF|ether1|1|2|true|*1\nPING|10.11.12.3|1ms|\nPING|10.11.12.3|1ms|\n"
            ."Q|10.11.12.3/32|{$up}/{$down}|false\nQ|10.11.12.0/24|5/5|false\nQ|10.99.0.0/16|1/1|true\nLINK|link-ok|1Gbps";
        $fake = new class($d->mikrotikConfig(), [$raw(1000, 5000), $raw(2000, 205000)]) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array $outs)
            {
                parent::__construct($cfg);
            }

            public function raw(): string
            {
                return array_shift($this->outs);
            }
        };
        $fake->poll();
        usleep(200000);
        $p = $fake->poll();
        $eq = array_column($p['equip'], null, 'label');
        $this->assertSame(200000, $eq['Deco Sala']['down_bytes']);
        $this->assertSame(1000, $eq['Deco Sala']['up_bytes']);
        $this->assertGreaterThan(0, $eq['Deco Sala']['down_bps']);
        $this->assertTrue($eq['Rede']['range']);
        $this->assertTrue($eq['Rede']['queue']);
        $this->assertNull($eq['Rede']['error']);

        // a coleta soma o consumo do dia e o painel mostra
        $p['dt'] = 15;
        $q = [$p + $this->coleta(0)];
        $q[0]['equip'] = $p['equip'];
        $r = $this->runner($d, $q);
        $r->tick(time());
        $u = \App\Models\User::factory()->create();
        $this->actingAs($u)->getJson('/api/overview')->assertJsonPath('equip.0.today_down', 200000)->assertJsonPath('equip.1.range', true);
    }

    public function test_rb_reiniciada_alarma_e_sem_resposta_alarma_na_primeira_coleta(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether2']]);
        $ok = fn (int $up) => array_replace_recursive($this->coleta(5), ['info' => ['uptime_s' => $up]]);
        $q = [$ok(86400), new \RuntimeException('Connection refused'), $ok(40), $ok(700)];
        $r = $this->runner($d, $q);

        $r->tick(1000);
        $this->assertSame([], $this->active($r));
        $r->tick(1015);
        $this->assertSame('desastre', $this->active($r)['erro']);          // sem resposta já na 1ª coleta
        $r->tick(1030);
        $this->assertArrayNotHasKey('erro', $this->active($r));
        $this->assertSame('critico', $this->active($r)['rb_reboot']);      // voltou ligada há 40 s
        $r->tick(1045);
        $this->assertArrayNotHasKey('rb_reboot', $this->active($r));       // passou de 10 min: fecha
        $this->assertTrue(\DB::table('noc_events')->where('message', 'like', 'RB reiniciou%')->exists());
    }

    public function test_link_extra_com_grafico_e_alarme(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'ether1', 'extra_links' => 'Link BKP=sfp1']]);
        $raw = fn ($up, $b) => "IF|ether1|1|2|true|*1\nIF|sfp1|{$b}|".($b / 2).'|'.($up ? 'true' : 'false')."|*2\nLINK|link-ok|1Gbps";
        $fake = new class($d->mikrotikConfig(), [$raw(true, 1000), $raw(false, 4750)]) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array $outs)
            {
                parent::__construct($cfg);
            }

            public function raw(): string
            {
                return array_shift($this->outs);
            }
        };
        $p1 = $fake->poll();
        $this->assertSame(['Link BKP', 'sfp1', true], [$p1['links'][0]['label'], $p1['links'][0]['interface'], $p1['links'][0]['running']]);
        $p2 = $fake->poll();
        $this->assertFalse($p2['links'][0]['running']);
        $this->assertArrayHasKey('xlink.sfp1.rx_bps', $p2['samples']);

        $q = [['links' => $p1['links']] + $this->coleta(0), ['links' => $p2['links']] + $this->coleta(0)];
        $r = $this->runner($d, $q);
        $r->tick(time() - 15);
        $this->assertArrayNotHasKey('xlink_sfp1', $this->active($r));
        Store::writeSamples(time() - 15, [$d->key('xlink.sfp1.rx_bps') => 2000, $d->key('xlink.sfp1.tx_bps') => 1000]);
        $r->tick(time());
        $this->assertSame('desastre', $this->active($r)['xlink_sfp1']);

        $u = \App\Models\User::factory()->create();
        $this->actingAs($u)->getJson('/api/overview')->assertJsonPath('links.0.label', 'Link BKP')->assertJsonPath('links.0.running', false);
        $s = $this->actingAs($u)->getJson('/api/series?group=xlink&k=sfp1&range=1h')->assertOk()->json();
        $this->assertCount(2, $s['series']);
        $this->actingAs($u)->getJson('/api/series?group=xlink&k=../x&range=1h')->assertStatus(400);

        $admin = \App\Models\User::factory()->create(['role' => 'admin']);
        $base = ['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22, 'active' => 1, 'wan_interface' => 'ether1'];
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['extra_links' => 'Link BKP=sfp1, LAN=ether2 | LAN'])->assertSessionHasNoErrors();
        $this->assertSame([['Link BKP', 'sfp1'], ['LAN', 'ether2 | LAN']], $d->fresh()->mikrotikConfig()['link_list']);
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['extra_links' => 'X=sfp1";/system reboot'])->assertSessionHasErrors('extra_links');
    }

    public function test_link_pppoe_client_e_cliente_do_pppoe_server(): void
    {
        $cfg = (new Device(['type' => 'mikrotik', 'options' => ['wan_interface' => 'PPPOE | WEB', 'extra_links' => 'BKP=pppoe-out2, POP=<pppoe-poplink>']]))->mikrotikConfig();
        $this->assertStringContainsString('/interface pppoe-client find name="PPPOE | WEB"]; :if ([:len $id] > 0)', (new MikrotikSsh($cfg))->script());
        // interface que não é PPPoE client (status vazio) não vira "PPPoE desconectado"
        $this->assertSame([], MikrotikSsh::parse("PPPC|0|||\nLINK||")['pppc']);
        $raw = fn ($b) => "IF|PPPOE | WEB|{$b}|{$b}|true|*9\nIF|pppoe-out2|{$b}|{$b}|false|*a\n"
            ."PPPC|0|connected|2h10m5s|100.64.1.20\nPPPC|1|connecting||\nLINK||";
        $fake = new class($cfg, [$raw(1000), $raw(2000)]) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array $outs)
            {
                parent::__construct($cfg);
            }

            public function raw(): string
            {
                return array_shift($this->outs);
            }
        };
        $fake->poll();
        $p = $fake->poll();
        $this->assertTrue($p['info']['wan_up']);
        $this->assertSame(['status' => 'connected', 'uptime_s' => 7805, 'address' => '100.64.1.20'], $p['info']['wan_pppoe']);
        $this->assertSame('connecting', $p['links'][0]['pppoe']['status']);
        $this->assertFalse($p['links'][0]['running']);
        $this->assertFalse($p['links'][1]['running']);   // <pppoe-poplink> sumiu = sessão caiu
        $this->assertNull($p['links'][1]['pppoe']);
    }

    public function test_ping_pela_interface_do_link_alarma_link_sem_trafego(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22,
            'options' => ['wan_interface' => 'pppoe-out1', 'wan_ping' => '8.8.8.8', 'extra_links' => 'BKP=sfp1', 'link_ping' => ['sfp1' => '1.1.1.1']]]);
        $cfg = $d->mikrotikConfig();
        $this->assertSame([['L0', 'pppoe-out1', '8.8.8.8'], ['L1', 'sfp1', '1.1.1.1']], $cfg['link_ping']);
        $script = (new MikrotikSsh($cfg))->script();
        $this->assertStringContainsString('/ping 8.8.8.8 interface="pppoe-out1" count=4', $script);
        $this->assertStringContainsString('PING|L1|', $script);

        $raw = "IF|pppoe-out1|1|1|true|*1\nIF|sfp1|1|1|true|*2\n"
            .implode("\n", array_fill(0, 4, 'PING|L0||timeout'))."\n".implode("\n", array_fill(0, 4, 'PING|L1|10ms|'))."\nLINK||";
        $fake = new class($cfg, [$raw]) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array $outs)
            {
                parent::__construct($cfg);
            }

            public function raw(): string
            {
                return array_shift($this->outs);
            }
        };
        $lp = $fake->poll()['link_ping'];
        $this->assertSame(100.0, $lp['L0']['loss']);
        $this->assertSame(0.0, $lp['L1']['loss']);

        $q = [['link_ping' => $lp] + $this->coleta(0), ['link_ping' => $lp] + $this->coleta(0)];
        $r = $this->runner($d, $q);
        $r->tick(time() - 15);
        $this->assertArrayNotHasKey('lping_dead_pppoe_out1', $this->active($r));   // 1 coleta só não alarma
        $r->tick(time());
        $this->assertSame('desastre', $this->active($r)['lping_dead_pppoe_out1']);
        $this->assertArrayNotHasKey('lping_dead_sfp1', $this->active($r));

        $u = \App\Models\User::factory()->create();
        $this->actingAs($u)->getJson('/api/overview')->assertJsonPath('wan.ping.target', '8.8.8.8');

        $admin = \App\Models\User::factory()->create(['role' => 'admin']);
        $base = ['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22, 'active' => 1, 'wan_interface' => 'pppoe-out1', 'extra_links' => 'BKP=sfp1'];
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['wan_ping' => '8.8.4.4', 'link_ping' => json_encode(['sfp1' => '9.9.9.9'])])->assertSessionHasNoErrors();
        $this->assertSame([['L0', 'pppoe-out1', '8.8.4.4'], ['L1', 'sfp1', '9.9.9.9']], $d->fresh()->mikrotikConfig()['link_ping']);
        $this->actingAs($admin)->put("/admin/equipamentos/{$d->id}", $base + ['link_ping' => json_encode(['sfp1' => '1.1.1.1;/system reboot'])])->assertSessionHasErrors('link_ping');
    }

    public function test_cpu_alta_e_queda_de_consumo_alarmam_e_normalizam(): void
    {
        $d = Device::create(['name' => 'RB', 'type' => 'mikrotik', 'host' => '10.0.0.1', 'port' => 22, 'options' => ['wan_interface' => 'ether1']]);
        $c = function (float $cpu, float $mbps) {
            $x = $this->coleta(0);
            $x['samples']['rb.cpu'] = $cpu;
            $x['samples']['wan.rx_bps'] = $mbps * 1e6;

            return $x;
        };
        $q = [];
        foreach ([[80, 300], [85, 310], [90, 290]] as $v) { $q[] = $c(...$v); }       // CPU alta 3 coletas
        foreach (range(1, 8) as $i) { $q[] = $c(30, 300); }                          // CPU normal, consumo ~300
        $q[] = $c(30, 60); $q[] = $c(30, 50);                                        // consumo despenca 2 coletas
        $q[] = $c(30, 280);                                                          // volta
        $r = $this->runner($d, $q);
        $t = 1000;
        $r->tick($t += 15); $r->tick($t += 15);
        $this->assertArrayNotHasKey('rb_cpu', $this->active($r));
        $r->tick($t += 15);
        $this->assertSame('atencao', $this->active($r)['rb_cpu']);
        $r->tick($t += 15);
        $this->assertArrayNotHasKey('rb_cpu', $this->active($r));
        foreach (range(2, 8) as $i) { $r->tick($t += 15); }
        $r->tick($t += 15);
        $this->assertArrayNotHasKey('wan_drop', $this->active($r));
        $r->tick($t += 15);
        $this->assertSame('critico', $this->active($r)['wan_drop']);
        $r->tick($t += 15);
        $this->assertArrayNotHasKey('wan_drop', $this->active($r));
        $this->assertTrue(\DB::table('noc_events')->where('message', 'like', 'Consumo do link normalizado%')->exists());
        $this->assertTrue(\DB::table('noc_events')->where('message', 'like', 'CPU da RB normalizada%')->exists());
    }
}
