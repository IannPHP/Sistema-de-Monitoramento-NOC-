<?php

namespace Tests\Unit;

use App\Services\Noc\HiosoOlt;
use App\Services\Noc\MikrotikSsh;
use PHPUnit\Framework\TestCase;

class ParsersTest extends TestCase
{
    public function test_le_saida_do_script_da_mikrotik(): void
    {
        $raw = "RES|12|800000000|1073741824|5w2d03:04:05|CCR2004-1G-12S+2XS|7.16.2 (stable)\r\n"
            ."ID|RB-DW\r\nIF|ether1|1000|2000|true|*1\r\nIF|<pppoe-joao>|10|20|true|*A1\r\n"
            ."PPP|joao|100.64.0.2|AA:BB:CC:DD:EE:FF|3h12m5s|pppoe\r\nLINK|link-ok|1Gbps\r\n";
        $d = MikrotikSsh::parse($raw);

        $this->assertSame(12, $d['res']['cpu']);
        $this->assertSame('RB-DW', $d['ident']);
        $this->assertTrue($d['ifaces']['ether1']['running']);
        $this->assertSame(1000, $d['ifaces']['ether1']['rx']);
        $this->assertCount(1, $d['ppp']);
        $this->assertSame('1Gbps', $d['link']['rate']);
        $this->assertSame(5 * 604800 + 2 * 86400 + 3 * 3600 + 4 * 60 + 5, MikrotikSsh::uptime('5w2d03:04:05'));
        $this->assertSame(3 * 3600 + 12 * 60 + 5, MikrotikSsh::uptime('3h12m5s'));
    }

    public function test_interface_com_espaco_e_barra_no_nome(): void
    {
        $d = MikrotikSsh::parse("ID|RTR|CASA\nIF|ether1 | LINK WEB|500|700|true|*1\nIF|BR | SW GERAL|1|2|false|*F\nLINK|link-ok|1Gbps\n");
        $this->assertSame(500, $d['ifaces']['ether1 | LINK WEB']['rx']);
        $this->assertSame(700, $d['ifaces']['ether1 | LINK WEB']['tx']);
        $this->assertFalse($d['ifaces']['BR | SW GERAL']['running']);
        $this->assertSame('RTR|CASA', $d['ident']);

        $script = (new MikrotikSsh(['wan_interface' => 'ether1 | LINK WEB', 'ping_targets' => [], 'ping_list' => []]))->script();
        $this->assertStringContainsString('monitor [/interface ethernet find name="ether1 | LINK WEB"] once', $script);
    }

    public function test_nome_de_interface_perigoso_e_recusado(): void
    {
        $this->expectException(\RuntimeException::class);
        MikrotikSsh::quoteName('ether1"; /system reboot; "');
    }

    public function test_le_onus_e_sinal_da_hioso(): void
    {
        $info = " OnuId  MacAddress         Status  Firmware ChipId Ge Fe Pots CtcStatus Uptime  Name\n"
            ." 0/1:1  E0:67:B3:12:34:56  Up      V1.0  6301 1 0 0 Auth 2d  joao.silva\n"
            ." 0/1:2  e067.b312.3457  Down  - - - - - - - maria\n"
            ."--More--\x08\x08\x08\x08\x08\x08\x08\x08 0/1:3  E0:67:B3:12:34:58  Up  V1 x 1 0 0 Auth 1d  mercado\n"
            .'EPON(epon_0/1)#';
        $optical = "OnuId  Temperature  Voltage  TxBias  TxPower  RxPower\n0/1:1  45.2  3.30  12.1  2.15  -21.45\n"
            ."0/1:3  44.0  3.29  11.0  2.01  -28.30\nEPON#";
        $p = HiosoOlt::parse([
            'onu_info' => ['1' => HiosoOlt::clean($info)],
            'onu_optical' => ['1' => $optical],
            'olt_optical' => "Temperature  : 34.00 C\nVoltage : 3.00 V",
        ]);
        $onus = array_column($p['onus'], null, 'id');

        $this->assertCount(3, $onus);
        $this->assertTrue($onus['0/1:1']['online']);
        $this->assertFalse($onus['0/1:2']['online']);
        $this->assertSame('joao.silva', $onus['0/1:1']['name']);
        $this->assertSame(-21.45, $onus['0/1:1']['rx_dbm']);
        $this->assertSame(34.0, $p['temp_c']);

        $s = HiosoOlt::summary($p['onus'], -27);
        $this->assertSame(2, $s['onu_online']);
        $this->assertSame(1, $s['onu_weak']);
        $this->assertSame(-28.3, $s['pons'][0]['worst_rx']);
    }
}
