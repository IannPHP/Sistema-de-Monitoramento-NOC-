<?php

namespace Tests\Unit;

use App\Services\Noc\MikrotikSsh;
use phpseclib3\Net\SSH2;
use PHPUnit\Framework\TestCase;

class MikrotikSshTest extends TestCase
{
    /** Conexão falsa: a 1ª fica "presa" (canal não fechado), as próximas respondem. */
    private function fake(array &$log): MikrotikSsh
    {
        return new class(['wan_interface' => 'ether2'], $log) extends MikrotikSsh
        {
            public function __construct(array $cfg, private array &$log)
            {
                parent::__construct($cfg);
            }

            protected function connect(): void
            {
                $n = count($this->log) + 1;
                $this->log[] = "conexao{$n}";
                $this->ssh = new class($n) extends SSH2
                {
                    public function __construct(private int $n) {}

                    public function exec($command, $callback = null)
                    {
                        if ($this->n === 1) {
                            throw new \RuntimeException('Please close the channel (1) before trying to open it again');
                        }

                        return "RES|5|1|2|1d|x|7\nLINK|link-ok|1Gbps\n";
                    }

                    public function isTimeout() { return false; }

                    public function isConnected($level = 0) { return true; }

                    public function disconnect() {}
                };
            }
        };
    }

    public function test_canal_preso_reconecta_e_coleta(): void
    {
        $log = [];
        $ssh = $this->fake($log);
        $this->assertStringContainsString('LINK|link-ok', $ssh->raw());
        $this->assertSame(['conexao1', 'conexao2'], $log);
        // a conexão nova é reaproveitada na coleta seguinte
        $ssh->raw();
        $this->assertSame(['conexao1', 'conexao2'], $log);
    }
}
