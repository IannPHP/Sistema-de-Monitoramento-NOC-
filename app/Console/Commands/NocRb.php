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
        {--host= : IP ou endereço da RB (obrigatório no primeiro cadastro)}
        {--porta= : porta do SSH (padrão 22)}
        {--usuario= : usuário só leitura da RB (padrão noc)}
        {--wan= : interface do link principal, como aparece na RB (padrão ether1)}
        {--capacidade= : velocidade contratada do link, em Mbps (padrão 1000)}
        {--pings= : sites para ping/perda, "Nome=endereço, ..." (até 8)}
        {--equipamentos= : equipamentos da rede, "Nome=IP, ..." (até 30)}
        {--portas= : portas da RB acompanhadas, "Nome=interface, ..." (até 20)}';

    protected $description = 'Cadastra ou atualiza uma RB MikroTik (pede a senha do SSH na hora). Ao atualizar, o que não for informado continua como está.';

    public function handle(): int
    {
        // ao atualizar, opção não informada mantém o valor que já estava salvo
        $d = Device::firstOrNew(['type' => 'mikrotik', 'name' => $this->argument('nome')]);
        $host = trim((string) ($this->option('host') ?? $d->host));
        $wan = trim((string) ($this->option('wan') ?? $d->opt('wan_interface', 'ether1')));
        $pings = Device::labeled((string) ($this->option('pings') ?? $d->opt('ping_targets', '')));
        $equip = Device::labeled((string) ($this->option('equipamentos') ?? $d->opt('equip_targets', '')));
        $ports = Device::labeled((string) ($this->option('portas') ?? $d->opt('port_targets', '')));
        try {
            if (! preg_match('/^[A-Za-z0-9.\-:]+$/', $host)) {
                throw new \RuntimeException('Informe --host com o IP ou endereço da RB.');
            }
            MikrotikSsh::quoteName($wan);
            if (count($ports) > Device::PORT_MAX) {
                throw new \RuntimeException('No máximo '.Device::PORT_MAX.' portas.');
            }
            foreach ($ports as [$label, $iface]) {
                MikrotikSsh::quoteName($iface);
                if (! preg_match('/^[\pL\pN ._\-|\/()+#&]{1,30}$/u', $label)) {
                    throw new \RuntimeException("Nome inválido: {$label} (use letras, números, espaço e . - _ | / ( ) + # &).");
                }
            }
            if (count($pings) > Device::PING_MAX || count($equip) > Device::EQUIP_MAX) {
                throw new \RuntimeException('No máximo '.Device::PING_MAX.' sites e '.Device::EQUIP_MAX.' equipamentos.');
            }
            foreach (array_merge($pings, $equip) as $n => [$label, $t]) {
                $n < count($pings) ? MikrotikSsh::safeTarget($t) : MikrotikSsh::safeEquipTarget($t);
                if (! preg_match('/^[\pL\pN ._\-|\/()+#&]{1,30}$/u', $label)) {
                    throw new \RuntimeException("Nome inválido: {$label} (use letras, números, espaço e . - _ | / ( ) + # &).");
                }
            }
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $senha = (string) $this->secret($d->exists ? 'Senha do SSH da RB (Enter mantém a atual)' : 'Senha do SSH da RB');
        if ($senha === '' && ! $d->exists) {
            $this->error('A senha é obrigatória no primeiro cadastro.');

            return self::FAILURE;
        }
        $join = fn (array $l) => implode(', ', array_map(fn ($x) => $x[0] === $x[1] ? $x[1] : "{$x[0]}={$x[1]}", $l));
        $d->fill(['host' => $host, 'port' => (int) ($this->option('porta') ?? $d->port) ?: 22,
            'username' => $this->option('usuario') ?? ($d->username ?: 'noc'), 'active' => true]);
        if ($senha !== '') {
            $d->password = $senha;
        }
        $d->options = array_merge($d->options ?? [], [
            'wan_interface' => $wan,
            'wan_capacity_mbps' => (float) ($this->option('capacidade') ?? $d->opt('wan_capacity_mbps', 1000)) ?: 1000,
            'ping_targets' => $join($pings),
            'equip_targets' => $join($equip) ?: null,
            'port_targets' => implode(', ', array_map(fn ($x) => "{$x[0]}={$x[1]}", $ports)) ?: null,
        ]);
        $d->save();

        $this->info(($d->wasRecentlyCreated ? 'RB cadastrada' : 'RB atualizada')." (id {$d->id}): {$d->name}, link {$wan}, ".count($pings).' sites, '.count($equip).' equipamentos, '.count($ports).' portas.');
        $this->line("Teste a conexão com: php artisan noc:testar {$d->id}");

        return self::SUCCESS;
    }
}
