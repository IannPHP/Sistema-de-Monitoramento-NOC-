<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pessoa que recebe os avisos de ocorrências.
 */
class Contact extends Model
{
    protected $table = 'noc_contacts';

    protected $fillable = ['name', 'email', 'phone', 'events', 'active'];

    protected $attributes = ['active' => true, 'events' => '["link","pppoe"]'];

    /** Tipos de ocorrência que podem ser avisados. */
    public const EVENTS = [
        'link' => 'Queda de link (inclui a RB sem resposta)',
        'pppoe' => 'Queda em massa de PPPoE',
        'pppoe_cliente' => 'Cliente PPPoE caiu (um aviso por cliente)',
        'porta' => 'Porta de outro equipamento caiu',
        'equipamento' => 'Equipamento sem resposta (OLT, ping, coleta)',
        'link_cheio' => 'Link acima do limite de uso',
        'outros' => 'Outros alertas (PON sem ONU, sinal fraco)',
    ];

    public const DEFAULT_EVENTS = ['link', 'pppoe'];

    protected function casts(): array
    {
        return ['events' => 'array', 'active' => 'boolean'];
    }

    public function wants(string $event): bool
    {
        return in_array($event, $this->events ?? [], true);
    }
}
