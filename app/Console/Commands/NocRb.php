<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\Noc\MikrotikSsh;
use Illuminate\Console\Command;

/**
 * Cadastra (ou atualiza) uma RB MikroTik pelo terminal, com link, pings e equipamentos de uma vez.
 * A senha é pedida na hora (não aparece na tela nem no histórico do terminal).
 */
class NocRb extends Command
{
    protected $signature = 'noc:rb {nome : nome da RB no painel}
        {--host= : IP ou endereço da RB}
        {--porta=22 : porta do SSH}
        {--usuario=noc : usuário só leitura da RB}
        {--wan=ether1 : interface do link principal, como aparece na RB}
        {--capacidade=1000 : velocidade contratada do link, em Mbps}
        {--pings= : sites para ping/perda, "Nome=endereço, ..." (até 8)}
        {--equipamentos= : equipamentos da rede, "Nome=IP, ..." (até 30)}';

    protected $description = 'Cadastra ou atualiza uma RB MikroTik (pede a senha do SSH na hora)';

    public function handle(): int
    {
        $host = trim((string) $this->option('host'));
        $wan = trim((string) $this->option('wan'));
        $pings = Device::labeled((string) $this->option('pings'));
        $equip = Device::labeled((string) $this->option('equipamentos'));
        try {
            if (! preg_match('/^[A-Za-z0-9.\-:]+$/', $host)) {
                throw new \RuntimeException('Informe --host com o IP ou endereço da RB.');
            }
            MikrotikSsh::quoteName($wan);
            if (count($pings) > Device::PING_MAX || count($equip) > Device::EQUIP_MAX) {
                throw new \RuntimeException('No máximo '.Device::PING_MAX.' sites e '.Device::EQUIP_MAX.' equipamentos.');
            }
            foreach (array_merge($pings, $equip) as [$label, $t]) {
                MikrotikSsh::safeTarget($t);
                if (! preg_match('/^[\pL\pN ._\-]{1,30}$/u', $label)) {
                    throw new \RuntimeException("Nome inválido: {$label} (use só letras, números e espaço).");
                }
            }
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $d = Device::firstOrNew(['type' => 'mikrotik', 'name' => $this->argument('nome')]);
        $senha = (string) $this->secret($d->exists ? 'Senha do SSH da RB (Enter mantém a atual)' : 'Senha do SSH da RB');
        if ($senha === '' && ! $d->exists) {
            $this->error('A senha é obrigatória no primeiro cadastro.');

            return self::FAILURE;
        }
        $join = fn (array $l) => implode(', ', array_map(fn ($x) => $x[0] === $x[1] ? $x[1] : "{$x[0]}={$x[1]}", $l));
        $d->fill(['host' => $host, 'port' => (int) $this->option('porta') ?: 22, 'username' => $this->option('usuario'), 'active' => true]);
        if ($senha !== '') {
            $d->password = $senha;
        }
        $d->options = array_merge($d->options ?? [], [
            'wan_interface' => $wan,
            'wan_capacity_mbps' => (float) $this->option('capacidade') ?: 1000,
            'ping_targets' => $join($pings),
            'equip_targets' => $join($equip) ?: null,
        ]);
        $d->save();

        $this->info(($d->wasRecentlyCreated ? 'RB cadastrada' : 'RB atualizada')." (id {$d->id}): {$d->name}, link {$wan}, ".count($pings).' sites, '.count($equip).' equipamentos.');
        $this->line("Teste a conexão com: php artisan noc:testar {$d->id}");

        return self::SUCCESS;
    }
}
