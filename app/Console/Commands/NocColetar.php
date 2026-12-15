<?php

namespace App\Console\Commands;

use App\Services\Noc\Monitor;
use Illuminate\Console\Command;

class NocColetar extends Command
{
    protected $signature = 'noc:coletar {--uma-vez : Faz só uma coleta e sai}';

    protected $description = 'Coleta contínua da RB (SSH) e da OLT Hioso (Telnet)';

    public function handle(): int
    {
        $m = new Monitor;
        if ($this->option('uma-vez')) {
            $m->tick();
            $this->info('Coleta feita.');

            return self::SUCCESS;
        }
        $this->info('Coletor iniciado'.(config('noc.demo') ? ' em MODO DEMONSTRAÇÃO' : '').'. Intervalo: '.config('noc.poll_seconds').'s');
        $m->run();
    }
}
