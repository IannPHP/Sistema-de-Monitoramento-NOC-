<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class NocUsuario extends Command
{
    protected $signature = 'noc:usuario {email} {--nome=} {--papel=admin : admin, tecnico ou visualizador}';

    protected $description = 'Cria um login do painel ou troca a senha de um existente';

    public function handle(): int
    {
        $papel = $this->option('papel');
        if (! isset(User::ROLES[$papel])) {
            $this->error('Papel inválido. Use: '.implode(', ', array_keys(User::ROLES)));

            return self::FAILURE;
        }
        $email = strtolower($this->argument('email'));
        $senha = $this->secret('Senha (mínimo 8 caracteres)');
        if (strlen((string) $senha) < 8 || $senha !== $this->secret('Repita a senha')) {
            $this->error('Senha curta ou as duas não conferem.');

            return self::FAILURE;
        }
        $user = User::firstOrNew(['email' => $email]);
        $user->name = $this->option('nome') ?: ($user->name ?: $email);
        $user->password = $senha;
        $user->role = $papel;
        $user->active = true;
        $user->save();
        $this->info(($user->wasRecentlyCreated ? 'Login criado: ' : 'Login atualizado: ')."{$email} ({$user->roleName()})");

        return self::SUCCESS;
    }
}
