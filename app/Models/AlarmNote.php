<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Comentário ou mudança de reconhecimento em um alarme. */
class AlarmNote extends Model
{
    protected $table = 'noc_alarm_notes';

    public $timestamps = false;

    protected $fillable = ['alarm_id', 'user_id', 'user_name', 'action', 'message', 'ts'];

    public const ACTIONS = ['comentario' => 'comentou', 'reconheceu' => 'reconheceu', 'desfez' => 'desfez o reconhecimento'];

    public function alarm(): BelongsTo
    {
        return $this->belongsTo(Alarm::class);
    }

    public function actionName(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }
}
