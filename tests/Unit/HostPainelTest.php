<?php

namespace Tests\Unit;

use App\Models\Device;
use Tests\TestCase;

class HostPainelTest extends TestCase
{
    public function test_padroes_e_valores_invalidos(): void
    {
        $d = new Device(['type' => 'host', 'options' => []]);
        $this->assertSame(['place' => 'blocos', 'format' => 'lista', 'size' => 2, 'order' => 95, 'icon' => null], $d->panel());

        $d->options = ['panel_place' => 'topo', 'panel_format' => 'grafico', 'panel_size' => 4, 'panel_order' => -3, 'panel_icon' => 'switch'];
        $this->assertSame(['place' => 'topo', 'format' => 'grafico', 'size' => 4, 'order' => -3, 'icon' => 'switch'], $d->panel());

        $d->options = ['panel_place' => 'xx', 'panel_format' => 'yy', 'panel_size' => 9, 'panel_icon' => 'nada'];
        $p = $d->panel();
        $this->assertSame('blocos', $p['place']);
        $this->assertSame('lista', $p['format']);
        $this->assertSame(2, $p['size']);
        $this->assertNull($p['icon']);
    }

    public function test_posicoes_entre_os_blocos_fixos(): void
    {
        $s = Device::panelSlots();
        // blocos fixos têm ordem 10, 20, 30...: 5 = antes do primeiro, 15 = entre o 1º e o 2º, 95 = fim
        $this->assertSame([5, 15, 95], array_keys($s['equipamentos']));
        $this->assertSame('Depois de Portas da RB', $s['equipamentos'][15]);
        $this->assertSame([5, 95], array_keys($s['links']));
        $this->assertSame(95, array_key_last($s['topo']));
        $this->assertCount(8, $s['topo']);
    }
}
