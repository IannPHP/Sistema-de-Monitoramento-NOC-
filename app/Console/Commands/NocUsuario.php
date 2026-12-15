<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class NocUsuario extends Command
{
    protected $signature = 'noc:usuario {email} {--nome=}';

    protected $description = 'Cria um login do painel ou troca a senha de um existente';

    public function handle(): int
    {
        $email = strtolower($this->argument('email'));
        $senha = $this->secret('Senha (mínimo 8 caracteres)');
        if (strlen((string) $senha) < 8 || $senha !== $this->secret('Repita a senha')) {
            $this->error('Senha curta ou as duas não conferem.');

            return self::FAILURE;
        }
        $user = User::firstOrNew(['email' => $email]);
        $user->name = $this->option('nome') ?: ($user->name ?: $email);
        $user->password = Hash::make($senha);
        $user->save();
        $this->info(($user->wasRecentlyCreated ? 'Login criado: ' : 'Senha atualizada: ').$email);

        return self::SUCCESS;
    }
}
