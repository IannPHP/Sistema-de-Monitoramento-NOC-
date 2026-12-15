<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Papéis e o que cada um pode fazer. */
    public const ROLES = [
        'admin' => 'Administrador',
        'tecnico' => 'Técnico',
        'visualizador' => 'Visualizador',
    ];

    public const ROLE_HELP = [
        'admin' => 'Vê o painel, gerencia equipamentos e usuários',
        'tecnico' => 'Vê o painel e gerencia equipamentos',
        'visualizador' => 'Só vê o painel',
    ];

    /** Valores padrão (iguais aos do banco), para o objeto recém-criado já tê-los. */
    protected $attributes = [
        'role' => 'visualizador',
        'active' => true,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Pode cadastrar e alterar equipamentos. */
    public function canManageDevices(): bool
    {
        return in_array($this->role, ['admin', 'tecnico'], true);
    }

    public function roleName(): string
    {
        return self::ROLES[$this->role] ?? $this->role;
    }
}
