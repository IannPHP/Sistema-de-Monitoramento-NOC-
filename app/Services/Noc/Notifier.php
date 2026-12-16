<?php

namespace App\Services\Noc;

use App\Mail\AlarmeMail;
use App\Models\Contact;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Envia os alarmes por e-mail para as pessoas cadastradas em Administração → Notificações.
 */
class Notifier
{
    public static function mailConfigured(): bool
    {
        $m = config('mail.default');

        if ($m === 'smtp') {
            $host = (string) config('mail.mailers.smtp.host');

            return $host !== '' && $host !== '127.0.0.1' && filled(config('mail.from.address'));
        }

        return ! in_array($m, ['log', 'array', null], true);
    }

    /** @return int quantos e-mails foram enviados */
    public static function alarm(string $level, string $category, string $source, string $message, array $details = []): int
    {
        if (! in_array($level, ['atencao', 'critico', 'desastre', 'ok'], true)) {
            return 0;
        }
        $sent = 0;
        foreach (Contact::where('active', true)->whereNotNull('email')->get() as $c) {
            if (! $c->wants($category)) {
                continue;
            }
            try {
                // um e-mail por pessoa: ninguém vê o endereço dos outros
                Mail::to($c->email, $c->name)->send(new AlarmeMail($level, $category, $source, $message, $details));
                $sent++;
            } catch (Throwable $e) {
                Log::warning("Falha ao enviar alarme para {$c->email}: ".$e->getMessage());
            }
        }

        return $sent;
    }
}
