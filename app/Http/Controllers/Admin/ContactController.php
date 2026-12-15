<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AlarmeMail;
use App\Models\Contact;
use App\Services\Noc\Notifier;
use App\Services\Noc\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Administração → Notificações: quem recebe os avisos de ocorrências.
 */
class ContactController extends Controller
{
    public function index()
    {
        return view('admin.contacts.index', [
            'contacts' => Contact::orderBy('name')->get(),
            'mailOk' => Notifier::mailConfigured(),
            'from' => config('mail.from.address'),
        ]);
    }

    public function create()
    {
        return view('admin.contacts.form', ['contact' => new Contact(['events' => Contact::DEFAULT_EVENTS, 'active' => true])]);
    }

    public function edit(Contact $contact)
    {
        return view('admin.contacts.form', ['contact' => $contact]);
    }

    public function store(Request $r)
    {
        $c = Contact::create($this->validated($r));
        Store::addEvent('info', 'Administração', "{$r->user()->name} adicionou {$c->name} às notificações");

        return redirect()->route('admin.contacts.index')->with('ok', "{$c->name} vai receber os avisos.");
    }

    public function update(Request $r, Contact $contact)
    {
        $contact->update($this->validated($r));
        Store::addEvent('info', 'Administração', "{$r->user()->name} alterou as notificações de {$contact->name}");

        return redirect()->route('admin.contacts.index')->with('ok', "Notificações de {$contact->name} atualizadas.");
    }

    public function destroy(Request $r, Contact $contact)
    {
        $contact->delete();
        Store::addEvent('info', 'Administração', "{$r->user()->name} tirou {$contact->name} das notificações");

        return redirect()->route('admin.contacts.index')->with('ok', "{$contact->name} não recebe mais avisos.");
    }

    /** Envia o e-mail de teste para uma pessoa ou para todas as ativas. */
    public function test(Request $r, ?Contact $contact = null)
    {
        if (! Notifier::mailConfigured()) {
            return back()->withErrors(['email' => 'O envio de e-mail ainda não está configurado: preencha MAIL_HOST, MAIL_USERNAME e MAIL_PASSWORD no .env (veja o README).']);
        }
        $list = $contact ? collect([$contact]) : Contact::where('active', true)->whereNotNull('email')->get();
        $ok = [];
        $fail = [];
        foreach ($list as $c) {
            if (! $c->email) {
                continue;
            }
            try {
                Mail::to($c->email, $c->name)->send(AlarmeMail::teste($c));
                $ok[] = $c->email;
            } catch (Throwable $e) {
                $fail[] = "{$c->email} ({$e->getMessage()})";
            }
        }
        if ($fail) {
            return back()->withErrors(['email' => 'Não foi possível enviar para: '.implode('; ', $fail)])->with('ok', $ok ? 'Enviado para: '.implode(', ', $ok) : null);
        }

        return back()->with('ok', $ok ? 'E-mail de teste enviado para: '.implode(', ', $ok) : 'Nenhuma pessoa com e-mail cadastrada.');
    }

    private function validated(Request $r): array
    {
        $v = $r->validate([
            'name' => 'required|string|max:80',
            'email' => 'nullable|email|max:190|required_without:phone',
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]{8,30}$/', 'required_without:email'],
            'events' => 'nullable|array',
            'events.*' => [Rule::in(array_keys(Contact::EVENTS))],
        ], [
            'email.required_without' => 'Informe o e-mail ou o telefone.',
            'phone.required_without' => 'Informe o e-mail ou o telefone.',
            'phone.regex' => 'Telefone com DDD, só números (ex.: 11 91234-5678).',
        ]);

        return [
            'name' => $v['name'],
            'email' => filled($v['email'] ?? null) ? mb_strtolower($v['email']) : null,
            'phone' => $v['phone'] ?? null,
            'events' => array_values($v['events'] ?? []),
            'active' => $r->boolean('active'),
        ];
    }
}
