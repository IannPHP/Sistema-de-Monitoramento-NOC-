<?php

namespace App\Services\Noc;

use App\Models\Alarm;
use App\Models\AlarmNote;
use App\Models\User;

/**
 * Mantém a tabela de alarmes igual aos alertas ativos do coletor.
 * A cada ciclo: alerta novo abre um alarme; alarme cujo alerta sumiu é dado como resolvido.
 */
class Alarms
{
    /**
     * @param  array<int, array{device_id?: int, key?: string, level: string, source: string, message: string, category?: string}>  $alerts
     * @param  int  $since  quando o coletor começou: logo depois de reiniciar ele ainda não sabe de tudo,
     *                      então só fecha alarmes antigos depois de alguns minutos rodando
     */
    public static function sync(array $alerts, int $now, int $since = 0, int $grace = 300): void
    {
        $open = Alarm::whereNull('resolved_at')->get()->keyBy(fn (Alarm $a) => ($a->device_id ?? 0).'|'.$a->key);
        $active = [];
        foreach ($alerts as $a) {
            if (empty($a['key'])) {
                continue;
            }
            $id = ($a['device_id'] ?? 0).'|'.$a['key'];
            $active[$id] = true;
            $alarm = $open->get($id);
            if (! $alarm) {
                Alarm::create([
                    'device_id' => $a['device_id'] ?? null, 'key' => $a['key'], 'source' => mb_substr($a['source'], 0, 120),
                    'level' => $a['level'], 'category' => $a['category'] ?? 'outros', 'message' => $a['message'], 'started_at' => $now,
                ]);
            } elseif ($alarm->message !== $a['message'] || $alarm->level !== $a['level']) {
                $alarm->update(['message' => $a['message'], 'level' => $a['level']]);
            }
        }
        $settled = $now - $since >= $grace;
        foreach ($open as $id => $alarm) {
            if (! isset($active[$id]) && ($settled || $alarm->started_at >= $since)) {
                $alarm->update(['resolved_at' => $now]);
            }
        }
    }

    /** Comentário e/ou reconhecimento feito por alguém da equipe. */
    public static function note(Alarm $alarm, User $user, string $action, ?string $message, ?int $now = null): void
    {
        $now ??= time();
        $message = trim((string) $message) ?: null;
        if ($action === 'reconheceu' && ! $alarm->isAcked()) {
            $alarm->update(['acked_at' => $now, 'acked_by' => $user->id, 'acked_by_name' => $user->name]);
        } elseif ($action === 'desfez' && $alarm->isAcked()) {
            $alarm->update(['acked_at' => null, 'acked_by' => null, 'acked_by_name' => null]);
        } else {
            $action = 'comentario';
        }
        if ($action === 'comentario' && $message === null) {
            return;
        }
        AlarmNote::create(['alarm_id' => $alarm->id, 'user_id' => $user->id, 'user_name' => $user->name,
            'action' => $action, 'message' => $message, 'ts' => $now]);
    }

    public static function prune(int $days): void
    {
        Alarm::whereNotNull('resolved_at')->where('resolved_at', '<', time() - $days * 86400)->delete();
    }
}
