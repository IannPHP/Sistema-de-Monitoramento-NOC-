<?php

namespace Tests\Unit;

use App\Models\Check;
use App\Models\Device;
use App\Services\Noc\CheckRunner;
use Tests\TestCase;

class HostCheckTest extends TestCase
{
    public function test_porta_tcp_aberta_e_fechada(): void
    {
        $srv = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
        $d = new Device(['host' => '127.0.0.1']);
        $exec = new CheckRunner;

        $ok = $exec->run(new Check(['type' => 'tcp', 'params' => ['port' => $port]]), $d);
        $this->assertTrue($ok['ok']);
        $this->assertStringStartsWith('aberta', $ok['text']);

        fclose($srv);
        $bad = $exec->run(new Check(['type' => 'tcp', 'params' => ['port' => $port]]), $d);
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString("Porta TCP {$port}", $bad['error']);
    }

    public function test_limite_de_valor_snmp_e_erro_vira_falha(): void
    {
        $exec = new CheckRunner;
        // sem agente SNMP: a verificação falha com mensagem, sem derrubar o coletor
        $r = $exec->run(new Check(['type' => 'snmp_oid', 'params' => ['oid' => '1.3.6.1.2.1.1.3.0']]), new Device(['host' => '127.0.0.1', 'port' => 9]));
        $this->assertFalse($r['ok']);
        $this->assertNotEmpty($r['error']);
    }
}
