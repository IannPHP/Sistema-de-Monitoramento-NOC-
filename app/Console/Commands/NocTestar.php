<?php

namespace App\Console\Commands;

use App\Services\Noc\HiosoOlt;
use App\Services\Noc\MikrotikSsh;
use Illuminate\Console\Command;
use Throwable;

/**
 * Testa o acesso aos equipamentos e mostra a saída bruta e o que o sistema entendeu.
 * Use na instalação e quando algo aparecer errado no painel.
 */
class NocTestar extends Command
{
    protected $signature = 'noc:testar {equipamento : rb ou olt} {--bruto : Mostra a saída completa do equipamento}';

    protected $description = 'Testa a conexão com a RB (SSH) ou a OLT (Telnet)';

    public function handle(): int
    {
        return match ($this->argument('equipamento')) {
            'rb' => $this->rb(),
            'olt' => $this->olt(),
            default => $this->fail('Use: php artisan noc:testar rb  ou  php artisan noc:testar olt'),
        };
    }

    private function rb(): int
    {
        $cfg = config('noc.rb');
        $this->line("Conectando em {$cfg['user']}@{$cfg['host']}:{$cfg['port']} por SSH...");
        try {
            $rb = new MikrotikSsh($cfg);
            $raw = $rb->raw();
        } catch (Throwable $e) {
            $this->error('Falhou: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($this->option('bruto')) {
            $this->line($raw);
        }
        $d = MikrotikSsh::parse($raw);
        $this->info('Conectou!');
        $this->table(['Item', 'Valor'], [
            ['Identidade', $d['ident']],
            ['Placa / versão', ($d['res']['board'] ?? '?').' / '.($d['res']['version'] ?? '?')],
            ['CPU', ($d['res']['cpu'] ?? '?').'%'],
            ['Interfaces lidas', count($d['ifaces'])],
            ["Porta do link ({$cfg['wan_interface']})", isset($d['ifaces'][$cfg['wan_interface']])
                ? ($d['ifaces'][$cfg['wan_interface']]['running'] ? 'no ar' : 'SEM LINK') : 'NÃO ENCONTRADA'],
            ['Velocidade negociada', $d['link']['rate'] ?? '-'],
            ['Sessões PPPoE ativas', count($d['ppp'])],
        ]);
        // ajuda a achar a porta do link: interfaces físicas com mais tráfego acumulado
        $fis = array_filter($d['ifaces'], fn ($i, $n) => ! str_starts_with($n, '<'), ARRAY_FILTER_USE_BOTH);
        uasort($fis, fn ($a, $b) => ($b['rx'] + $b['tx']) <=> ($a['rx'] + $a['tx']));
        $this->line('Interfaces com mais tráfego (a do link costuma ser a primeira):');
        $this->table(['Interface', 'Recebido', 'Enviado', 'Status'], array_map(fn ($n) => [
            $n, round($fis[$n]['rx'] / 1e9, 1).' GB', round($fis[$n]['tx'] / 1e9, 1).' GB', $fis[$n]['running'] ? 'ativa' : 'parada',
        ], array_slice(array_keys($fis), 0, 8)));
        foreach (array_slice($d['ppp'], 0, 5) as $p) {
            $this->line("  {$p['user']}  {$p['address']}  {$p['mac']}  {$p['uptime']}");
        }

        return self::SUCCESS;
    }

    private function olt(): int
    {
        $cfg = config('noc.olt');
        $this->line("Conectando em {$cfg['host']}:{$cfg['port']} por Telnet (PONs: ".implode(',', $cfg['pons']).')...');
        $olt = new HiosoOlt($cfg);
        try {
            $raw = $olt->fetch();
        } catch (Throwable $e) {
            $this->error('Falhou: '.$e->getMessage());
            $this->line("--- o que a OLT respondeu ---\n".HiosoOlt::clean($olt->lastRaw));

            return self::FAILURE;
        }
        if ($this->option('bruto')) {
            $this->line(HiosoOlt::clean($olt->lastRaw));
        }
        $p = HiosoOlt::parse($raw);
        $s = HiosoOlt::summary($p['onus'], $cfg['weak_dbm']);
        $this->info("Conectou! ONUs: {$s['onu_online']} online de {$s['onu_total']} · sinal fraco: {$s['onu_weak']} · temperatura: ".($p['temp_c'] ?? '-'));
        $this->table(['PON', 'Online', 'Offline', 'Sinal médio', 'Pior sinal'], array_map(fn ($x) => [
            $x['pon'], $x['online'], $x['offline'],
            $x['avg_rx'] === null ? '-' : round($x['avg_rx'], 1), $x['worst_rx'] ?? '-',
        ], $s['pons']));
        if (! $s['onu_total']) {
            $this->warn('Nenhuma ONU reconhecida. Rode com --bruto e ajuste OLT_CMD_* no .env (ou me mande a saída).');
        }

        return self::SUCCESS;
    }
}
