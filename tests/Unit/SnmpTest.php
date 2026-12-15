<?php

namespace Tests\Unit;

use App\Services\Noc\Snmp;
use App\Services\Noc\SnmpPort;
use PHPUnit\Framework\TestCase;

class SnmpTest extends TestCase
{
    public function test_codifica_e_decodifica_uma_resposta(): void
    {
        $values = [Snmp::tlv(0x04, 'ether5'), Snmp::int(1), Snmp::int(12345678901234, 0x46), "\x81\x00"];
        $oids = [Snmp::IF_NAME.'.7', Snmp::IF_OPER.'.7', Snmp::IF_HC_IN.'.7', Snmp::IF_HC_OUT.'.7'];
        $msg = Snmp::decodeMessage(Snmp::message('public', 0xA2, 4242, 0, 0, $oids, $values));

        $this->assertSame(4242, $msg['id']);
        $this->assertSame(0, $msg['error']);
        $this->assertSame([[$oids[0], 'ether5'], [$oids[1], 1], [$oids[2], 12345678901234], [$oids[3], null]], $msg['vars']);
    }

    public function test_oid_com_numeros_grandes(): void
    {
        $msg = Snmp::decodeMessage(Snmp::message('x', 0xA2, 1, 0, 0, ['1.3.6.1.4.1.14988.1.1.1.3.1.4.300000']));
        $this->assertSame('1.3.6.1.4.1.14988.1.1.1.3.1.4.300000', $msg['vars'][0][0]);
    }

    /** Agente SNMP falso, em outro processo, respondendo por UDP. */
    public function test_le_porta_de_um_agente_de_verdade(): void
    {
        $port = random_int(20000, 40000);
        $agent = __DIR__.'/../Support/agente-snmp.php';
        $proc = proc_open([PHP_BINARY, $agent, (string) $port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            fgets($pipes[1]);   // "pronto"
            $p = new SnmpPort(new Snmp('127.0.0.1', $port, 'public', 1.0), 'ether5');
            $first = $p->poll();
            $this->assertTrue($first['up']);
            $this->assertSame(7, $first['index']);
            $this->assertSame(1000.0, $first['speed_mbps']);
            $this->assertNull($first['rx_bps']);
            usleep(200000);
            $second = $p->poll();
            $this->assertSame(1_000_000, $second['rx_bytes']);   // o agente soma 1 MB a cada leitura
            $this->assertGreaterThan(0, $second['rx_bps']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }
}
