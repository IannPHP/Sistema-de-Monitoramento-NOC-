<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Apaga métricas, eventos e estado (por exemplo, os dados do modo demonstração).
 * Os logins do painel continuam.
 */
class NocLimpar extends Command
{
    protected $signature = 'noc:limpar {--forcar : Não pede confirmação}';

    protected $description = 'Apaga o histórico de coleta (mantém os logins)';

    public function handle(): int
    {
        if (! $this->option('forcar') && ! $this->confirm('Apagar todo o histórico de gráficos e eventos?')) {
            return self::SUCCESS;
        }
        DB::table('noc_samples')->delete();
        DB::table('noc_events')->delete();
        DB::table('noc_state')->where('name', '!=', 'dados_reais_desde')->delete();
        $this->info('Histórico apagado. Reinicie o coletor: docker compose restart coletor');

        return self::SUCCESS;
    }
}
