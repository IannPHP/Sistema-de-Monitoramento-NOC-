<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Carrega toda classe de app/: um erro de sintaxe em arquivo sem teste próprio aparece aqui. */
class CarregaClassesTest extends TestCase
{
    public function test_todas_as_classes_de_app_carregam(): void
    {
        $base = dirname(__DIR__, 2).'/app/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base));
        $n = 0;
        foreach ($files as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($f->getPathname(), strlen($base)));
            $this->assertTrue(class_exists($class) || interface_exists($class) || trait_exists($class), "Não carregou: {$class}");
            $n++;
        }
        $this->assertGreaterThan(20, $n);
    }
}
