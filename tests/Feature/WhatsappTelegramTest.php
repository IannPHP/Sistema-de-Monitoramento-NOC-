<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use App\Services\Noc\Chat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappTelegramTest extends TestCase
{
    use RefreshDatabase;

    private function on(): void
    {
        config(['noc.alerts.telegram_token' => 'TOKEN', 'noc.chat.waha_key' => 'KEY', 'noc.chat.waha_url' => 'http://waha:3000', 'noc.client_name' => 'DW Telecom']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true]), 'waha:3000/*' => Http::response(['id' => 'x'], 201)]);
    }

    public function test_alarme_vai_para_os_grupos(): void
    {
        $this->on();
        Chat::save(['whatsapp_chat' => '120363@g.us', 'telegram_chat' => '-100777']);
        Chat::alarm('critico', 'link', 'RB DW', 'Link <principal> caiu');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'botTOKEN/sendMessage') && $r['chat_id'] === '-100777' && str_contains($r['text'], '&lt;principal&gt;'));
        Http::assertSent(fn ($r) => $r->url() === 'http://waha:3000/api/sendText' && $r->hasHeader('X-Api-Key', 'KEY')
            && $r['chatId'] === '120363@g.us' && str_contains($r['text'], '*CRÍTICO*') && str_contains($r['text'], 'DW Telecom'));
    }

    public function test_filtros_criticos_pppoe_e_info(): void
    {
        $this->on();
        Chat::save(['whatsapp_chat' => '120363@g.us', 'level' => 'critico']);
        Chat::alarm('atencao', 'link', 'RB', 'x');
        Chat::alarm('info', 'link', 'RB', 'x');
        Chat::alarm('critico', 'pppoe_cliente', 'RB', 'cliente joao caiu');
        Http::assertNothingSent();
        Chat::alarm('desastre', 'link', 'RB', 'RB sem resposta');
        Http::assertSentCount(1);
    }

    public function test_whatsapp_no_privado_de_quem_escolheu(): void
    {
        $this->on();
        Chat::save(['contacts_wa' => true]);
        Contact::create(['name' => 'Jose Ian', 'phone' => '(96) 98111-2233', 'events' => ['link']]);
        Contact::create(['name' => 'Só OLT', 'phone' => '11 91234-5678', 'events' => ['equipamento']]);
        Chat::alarm('critico', 'link', 'RB', 'Link caiu');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/sendText') && $r['chatId'] === '5596981112233@c.us');
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/api/sendText') && str_starts_with($r['chatId'], '5511'));
    }

    public function test_tela_salva_e_testa(): void
    {
        $this->on();
        $this->actingAs(User::create(['name' => 'Jose Ian', 'email' => 'ian@teste.local', 'password' => 'senha-forte-123', 'role' => 'admin']));
        $this->get('/admin/notificacoes')->assertOk()->assertSee('WhatsApp e Telegram');
        $this->postJson('/admin/notificacoes/chat/teste')->assertStatus(422);
        $this->postJson('/admin/notificacoes/chat', ['whatsapp_chat' => '120363@g.us', 'telegram_chat' => '-100777', 'level' => 'todos', 'pppoe_cliente' => false, 'contacts_wa' => true])->assertOk();
        $this->assertTrue(Chat::cfg()['contacts_wa']);
        $this->postJson('/admin/notificacoes/chat', ['whatsapp_chat' => 'rm -rf /', 'level' => 'todos'])->assertStatus(422);
        $this->postJson('/admin/notificacoes/chat/teste')->assertOk()->assertJsonPath('ok', true);
        $this->getJson('/admin/notificacoes/chat')->assertOk()->assertJsonPath('telegram.on', true);
    }
}
