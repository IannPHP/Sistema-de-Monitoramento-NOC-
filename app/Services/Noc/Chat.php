<?php

namespace App\Services\Noc;

use App\Models\Contact;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisos no WhatsApp (WAHA, o mesmo da VPS usado pelo CODEXBOX Cloud) e no Telegram (bot).
 * Configuração em Administração → Notificações, guardada no estado "chat_cfg".
 */
class Chat
{
    public const DEFAULTS = [
        'whatsapp_chat' => '',    // grupo do WhatsApp (…@g.us)
        'telegram_chat' => '',    // grupo do Telegram (id negativo)
        'level' => 'todos',       // todos | critico (crítico e desastre)
        'pppoe_cliente' => false, // manda também a queda de cada cliente PPPoE (podem ser dezenas)
        'contacts_wa' => false,   // manda no WhatsApp privado de quem tem telefone em Notificações
    ];

    public const ICONS = ['desastre' => '🔴', 'critico' => '🟠', 'atencao' => '🟡', 'ok' => '🟢'];

    public const LABELS = ['desastre' => 'DESASTRE', 'critico' => 'CRÍTICO', 'atencao' => 'ATENÇÃO', 'ok' => 'RESOLVIDO'];

    public static function cfg(): array
    {
        $c = array_merge(self::DEFAULTS, (array) (Store::getState('chat_cfg')[1] ?? []));
        if ($c['telegram_chat'] === '' && config('noc.alerts.telegram_chat_id')) {
            $c['telegram_chat'] = (string) config('noc.alerts.telegram_chat_id'); // configuração antiga do .env
        }

        return $c;
    }

    public static function save(array $c): void
    {
        Store::setState('chat_cfg', array_intersect_key(array_merge(self::cfg(), $c), self::DEFAULTS));
    }

    public static function whatsappOn(): bool
    {
        return (bool) config('noc.chat.waha_key');
    }

    public static function telegramOn(): bool
    {
        return (bool) config('noc.alerts.telegram_token');
    }

    public static function text(string $level, string $source, string $message, bool $html): string
    {
        $b = fn ($s) => $html ? '<b>'.e($s).'</b>' : '*'.str_replace('*', '', $s).'*';
        $t = fn ($s) => $html ? e($s) : $s;
        $lines = [
            (self::ICONS[$level] ?? '•').' '.$b(self::LABELS[$level] ?? strtoupper($level)).' · '.$t(config('noc.client_name')),
            '',
            $b($source),
            $t($message),
            '',
            '🕒 '.now()->setTimezone(config('noc.timezone'))->format('d/m H:i'),
        ];
        if (config('app.url')) {
            $lines[] = '🔗 '.rtrim(config('app.url'), '/').'/alarmes';
        }

        return implode("\n", $lines);
    }

    /** Chamado pelo Monitor a cada alarme que abre ou resolve. */
    public static function alarm(string $level, string $category, string $source, string $message): void
    {
        if (! isset(self::ICONS[$level])) {
            return; // info e eventos sem alarme
        }
        $c = self::cfg();
        $group = ($category !== 'pppoe_cliente' || $c['pppoe_cliente'])
            && ! ($c['level'] === 'critico' && $level === 'atencao');
        $phones = [];
        if ($c['contacts_wa'] && self::whatsappOn()) {
            foreach (Contact::where('active', true)->whereNotNull('phone')->get() as $p) {
                if ($p->wants($category) && ($n = self::number((string) $p->phone))) {
                    $phones[] = $n;
                }
            }
        }
        if (! $group && ! $phones) {
            return;
        }
        try {
            self::send(self::text($level, $source, $message, true), self::text($level, $source, $message, false), $group, $phones);
        } catch (Throwable $e) {
            Log::warning('Falha ao enviar alerta no WhatsApp/Telegram: '.$e->getMessage());
            Store::addEvent('aviso', 'Notificações', mb_substr($e->getMessage(), 0, 200));
        }
    }

    /**
     * @param  string[]  $phones  números com 55
     * @return string[] para onde foi
     */
    public static function send(string $html, string $plain, bool $groups = true, array $phones = []): array
    {
        $c = self::cfg();
        $sent = [];
        $errors = [];
        if ($groups && self::telegramOn() && $c['telegram_chat'] !== '') {
            $r = Http::timeout(10)->asJson()->post('https://api.telegram.org/bot'.config('noc.alerts.telegram_token').'/sendMessage', [
                'chat_id' => $c['telegram_chat'], 'text' => $html, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true,
            ]);
            $r->ok() ? $sent[] = 'Telegram' : $errors[] = 'Telegram: '.($r->json('description') ?: 'HTTP '.$r->status());
        }
        if (self::whatsappOn()) {
            $targets = $groups && $c['whatsapp_chat'] !== '' ? [$c['whatsapp_chat']] : [];
            foreach (array_unique($phones) as $p) {
                $targets[] = self::numberChat($p);
            }
            foreach (array_unique($targets) as $chat) {
                try {
                    $r = self::waha()->post('/api/sendText', ['session' => config('noc.chat.waha_session'), 'chatId' => $chat, 'text' => $plain, 'linkPreview' => true, 'linkPreviewHighQuality' => true]);
                    $r->successful() ? $sent[] = 'WhatsApp '.explode('@', $chat)[0] : $errors[] = 'WhatsApp: '.mb_substr($r->json('message') ?: 'HTTP '.$r->status(), 0, 120);
                } catch (Throwable $e) {
                    $errors[] = 'WhatsApp: não achei o WAHA em '.config('noc.chat.waha_url');
                    break;
                }
            }
        }
        if ($errors) {
            throw new \RuntimeException(implode('; ', $errors));
        }

        return $sent;
    }

    /** Telefone do cadastro → só dígitos com 55; null se não der. */
    public static function number(string $raw): ?string
    {
        $d = preg_replace('/\D/', '', $raw);
        if (strlen($d) === 10 || strlen($d) === 11) {
            $d = '55'.$d;
        }

        return strlen($d) >= 12 && strlen($d) <= 15 ? $d : null;
    }

    /** Pergunta ao WAHA o id certo do número (no Brasil, números antigos ficam sem o 9). */
    public static function numberChat(string $digits): string
    {
        try {
            $r = self::waha()->get('/api/contacts/check-exists', ['phone' => $digits, 'session' => config('noc.chat.waha_session')]);
            if ($r->successful() && $r->json('numberExists') && is_string($r->json('chatId'))) {
                return $r->json('chatId');
            }
        } catch (Throwable) {
        }

        return $digits.'@c.us';
    }

    private static function waha()
    {
        return Http::baseUrl(rtrim((string) config('noc.chat.waha_url'), '/'))->timeout(15)->acceptJson()->asJson()
            ->withHeaders(['X-Api-Key' => (string) config('noc.chat.waha_key')]);
    }

    /**
     * Situação do WhatsApp para a Administração: conectado (com grupos), QR code para ler, ou erro.
     * O WAHA é o mesmo do CODEXBOX Cloud: se o número já estiver conectado lá, aqui já aparece conectado.
     */
    public static function whatsappState(): array
    {
        if (! self::whatsappOn()) {
            return ['on' => false];
        }
        $s = config('noc.chat.waha_session');
        try {
            $r = self::waha()->get('/api/sessions/'.$s);
            if ($r->status() === 404) {
                self::waha()->post('/api/sessions', ['name' => $s, 'start' => true]);
                $r = self::waha()->get('/api/sessions/'.$s);
            }
            if (! $r->successful()) {
                return ['on' => true, 'status' => 'ERRO', 'error' => 'WAHA respondeu HTTP '.$r->status().($r->status() === 401 ? ' (WAHA_API_KEY errada)' : '')];
            }
            $status = (string) $r->json('status');
            if (in_array($status, ['STOPPED', 'FAILED'], true)) {
                // FAILED = QR expirou sem ser lido: com a tela aberta, gera outro
                $ok = self::waha()->post('/api/sessions/'.$s.($status === 'FAILED' ? '/restart' : '/start'))->successful();
                if (! $ok && $status === 'FAILED') {
                    self::waha()->post('/api/sessions/'.$s.'/logout');
                    self::waha()->post('/api/sessions/'.$s.'/start');
                }
                $status = 'STARTING';
            }
            $out = ['on' => true, 'status' => $status, 'me' => $r->json('me.pushName') ?: $r->json('me.id')];
            if ($status === 'SCAN_QR_CODE') {
                $out['qr'] = self::qr($s);
            }
            if ($status === 'WORKING') {
                $g = self::waha()->get('/api/'.$s.'/groups');
                $out['groups'] = $g->successful() ? self::groups((array) $g->json()) : [];
            }

            return $out;
        } catch (Throwable) {
            return ['on' => true, 'status' => 'ERRO', 'error' => 'Não achei o WAHA em '.config('noc.chat.waha_url').'. Ele está rodando e na mesma rede (docker-compose.chat.yml)?'];
        }
    }

    public static function qr(string $s): ?string
    {
        $img = self::waha()->withHeaders(['Accept' => 'application/json'])->get('/api/'.$s.'/auth/qr', ['format' => 'image']);
        if ($img->successful() && is_string($img->json('data'))) {
            return 'data:'.($img->json('mimetype') ?: 'image/png').';base64,'.$img->json('data');
        }

        return null;
    }

    /** Lista de grupos do WAHA (lista ou mapa, conforme a versão). */
    public static function groups(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $g) {
            if (! is_array($g)) {
                continue;
            }
            $id = $g['id']['_serialized'] ?? (is_string($g['id'] ?? null) ? $g['id'] : (is_string($k) ? $k : null));
            if (! $id || ! str_ends_with($id, '@g.us')) {
                continue;
            }
            $out[] = ['id' => $id, 'name' => (string) ($g['name'] ?? $g['subject'] ?? $id)];
        }
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /** Grupos onde o bot do Telegram recebeu mensagem (getUpdates). */
    public static function telegramState(): array
    {
        if (! self::telegramOn()) {
            return ['on' => false];
        }
        try {
            $base = 'https://api.telegram.org/bot'.config('noc.alerts.telegram_token');
            $me = Http::timeout(10)->get($base.'/getMe');
            if (! $me->ok()) {
                return ['on' => true, 'error' => 'Token do Telegram recusado: '.($me->json('description') ?: 'HTTP '.$me->status())];
            }
            $chats = [];
            foreach ((array) Http::timeout(10)->get($base.'/getUpdates')->json('result') as $u) {
                $ch = $u['message']['chat'] ?? $u['my_chat_member']['chat'] ?? $u['channel_post']['chat'] ?? null;
                if ($ch && in_array($ch['type'] ?? '', ['group', 'supergroup', 'channel'], true)) {
                    $chats[(string) $ch['id']] = ['id' => (string) $ch['id'], 'name' => (string) ($ch['title'] ?? $ch['id'])];
                }
            }

            return ['on' => true, 'bot' => '@'.$me->json('result.username'), 'chats' => array_values($chats)];
        } catch (Throwable) {
            return ['on' => true, 'error' => 'Não consegui falar com o Telegram.'];
        }
    }
}
