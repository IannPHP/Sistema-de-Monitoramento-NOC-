<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Noc\Chat;
use App\Services\Noc\Store;
use Illuminate\Http\Request;
use Throwable;

/**
 * Administração → Notificações → WhatsApp e Telegram.
 */
class ChatController extends Controller
{
    public function state()
    {
        $c = Chat::cfg();

        return [
            'cfg' => $c,
            'whatsapp' => Chat::whatsappState(),
            'telegram' => Chat::telegramState(),
        ];
    }

    public function save(Request $r)
    {
        $v = $r->validate([
            'whatsapp_chat' => ['nullable', 'string', 'max:120', 'regex:/^[0-9A-Za-z.\-_]+@(g\.us|c\.us|newsletter)$/'],
            'telegram_chat' => ['nullable', 'string', 'max:40', 'regex:/^(-?\d+|@[A-Za-z0-9_]{4,})$/'],
            'level' => 'required|in:todos,critico',
            'pppoe_cliente' => 'nullable|boolean',
            'contacts_wa' => 'nullable|boolean',
        ]);
        Chat::save([
            'whatsapp_chat' => (string) ($v['whatsapp_chat'] ?? ''),
            'telegram_chat' => (string) ($v['telegram_chat'] ?? ''),
            'level' => $v['level'],
            'pppoe_cliente' => $r->boolean('pppoe_cliente'),
            'contacts_wa' => $r->boolean('contacts_wa'),
        ]);
        Store::addEvent('info', 'Administração', "{$r->user()->name} alterou os avisos de WhatsApp/Telegram");

        return ['ok' => true];
    }

    public function test(Request $r)
    {
        $msg = 'Mensagem de teste: se chegou aqui, os alarmes do painel vão chegar.';
        try {
            $sent = Chat::send(Chat::text('atencao', 'Painel NOC', $msg, true), Chat::text('atencao', 'Painel NOC', $msg, false));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $sent ? ['ok' => true, 'sent' => $sent] : response()->json(['message' => 'Escolha e salve um grupo do WhatsApp ou do Telegram antes.'], 422);
    }
}
