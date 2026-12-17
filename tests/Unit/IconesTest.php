<?php

namespace Tests\Unit;

use App\Models\Device;
use PHPUnit\Framework\TestCase;

/** Os ícones do painel (public/noc/icons.js) são os mesmos que a Administração aceita (Device::ICONS). */
class IconesTest extends TestCase
{
    public function test_icones_do_js_iguais_aos_do_php(): void
    {
        preg_match_all('/^\s{2}(\w+): \[/m', file_get_contents(__DIR__.'/../../public/noc/icons.js'), $m);
        $this->assertSame(Device::ICONS, $m[1]);
    }
}
