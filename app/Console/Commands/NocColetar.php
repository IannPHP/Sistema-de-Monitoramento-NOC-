<?php

namespace App\Console\Commands;

use App\Services\Noc\Monitor;
use Illuminate\Console\Command;

class NocColetar extends Command
{
    protected $signature = 'noc:coletar {--uma-vez : Faz só uma coleta e sai}';

    protected $description = 'Coleta contínua dos equipamentos cadastrados (RB por SSH, OLT Hioso por Telnet)';

    public function handle(): int
    {
        $m = new Monitor;
        if ($this->option('uma-vez')) {
            Monitor::seedFromEnv();
            $m->tick();
            $this->info('Coleta feita.');

            return self::SUCCESS;
        }
        $this->info('Coletor iniciado. Intervalo: '.config('noc.poll_seconds').'s');
        $m->run();
    }
}
