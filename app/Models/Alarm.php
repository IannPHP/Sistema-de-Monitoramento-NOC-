<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Um alarme (problema) do NOC: começa quando um alerta liga e termina quando ele volta ao normal.
 * Pode ser reconhecido por alguém da equipe e receber comentários.
 */
class Alarm extends Model
{
    protected $table = 'noc_alarms';

    public $timestamps = false;

    protected $fillable = ['device_id', 'source', 'key', 'level', 'category', 'message', 'started_at', 'resolved_at',
        'acked_at', 'acked_by', 'acked_by_name'];

    /** Classes de alarme, da mais leve para a mais grave (como no Zabbix). */
    public const LEVELS = ['atencao' => 'Atenção', 'critico' => 'Crítico', 'desastre' => 'Desastre'];

    public const LEVEL_HELP = [
        'atencao' => 'Precisa de atenção, mas o serviço continua no ar',
        'critico' => 'Parte da rede parada ou em risco',
        'desastre' => 'Muitos clientes sem serviço: agir na hora',
    ];

    protected function casts(): array
    {
        return ['started_at' => 'integer', 'resolved_at' => 'integer', 'acked_at' => 'integer'];
    }

    public function notes(): HasMany
    {
        return $this->hasMany(AlarmNote::class)->orderBy('ts')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }

    public function isAcked(): bool
    {
        return $this->acked_at !== null;
    }

    public function levelName(): string
    {
        return self::LEVELS[$this->level] ?? ucfirst($this->level);
    }

    public function categoryName(): string
    {
        return Contact::EVENTS[$this->category] ?? $this->category;
    }

    /** Duração em texto curto, como no Zabbix: 2h 5m 48s, 1d 21h 36m. */
    public static function duration(int $seconds): string
    {
        $s = max(0, $seconds);
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        $m = intdiv($s % 3600, 60);
        $sec = $s % 60;
        if ($d > 0) {
            return "{$d}d {$h}h {$m}m";
        }
        if ($h > 0) {
            return "{$h}h {$m}m {$sec}s";
        }

        return $m > 0 ? "{$m}m {$sec}s" : "{$sec}s";
    }

    public function seconds(?int $now = null): int
    {
        return ($this->resolved_at ?? $now ?? time()) - $this->started_at;
    }
}
