<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\Noc\DeviceTester;
use App\Services\Noc\Monitor;
use Illuminate\Console\Command;

/**
 * Testa o acesso a um equipamento cadastrado e mostra o que foi lido.
 */
class NocTestar extends Command
{
    protected $signature = 'noc:testar {equipamento? : id, nome, "rb" ou "olt"} {--bruto : Mostra a resposta completa do equipamento}';

    protected $description = 'Testa a conexão com um equipamento (RB por SSH, OLT por Telnet)';

    public function handle(): int
    {
        Monitor::seedFromEnv();
        $arg = $this->argument('equipamento');
        $q = Device::query();
        $d = match (true) {
            $arg === null => null,
            ctype_digit((string) $arg) => $q->find($arg),
            $arg === 'rb' => $q->where('type', 'mikrotik')->orderBy('id')->first(),
            $arg === 'olt' => $q->where('type', 'hioso')->orderBy('id')->first(),
            default => $q->where('name', $arg)->first(),
        };
        if (! $d) {
            $this->line('Equipamentos cadastrados:');
            $this->table(['Id', 'Nome', 'Tipo', 'Endereço', 'Ativo'], Device::orderBy('id')->get()
                ->map(fn ($x) => [$x->id, $x->name, $x->typeName(), "{$x->host}:{$x->port}", $x->active ? 'sim' : 'não'])->all());
            $this->line('Use: php artisan noc:testar <id>');

            return $arg === null ? self::SUCCESS : self::FAILURE;
        }
        $this->line("Testando {$d->name} ({$d->host}:{$d->port})...");
        $r = DeviceTester::test($d);
        $r['ok'] ? $this->info($r['message']) : $this->error($r['message']);
        if ($r['rows']) {
            $this->table(['Item', 'Valor'], $r['rows']);
        }
        if (! empty($r['table']['rows'])) {
            $this->line($r['table']['title'].':');
            $this->table($r['table']['head'], $r['table']['rows']);
        }
        if ($this->option('bruto') || (! $r['ok'] && $r['raw'])) {
            $this->line("--- resposta do equipamento ---\n".$r['raw']);
        }

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
