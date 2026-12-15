@extends('admin.layout')
@section('title', 'Notificações')
@section('content')
<h1>Notificações <span class="right"><a class="btn" href="{{ route('admin.contacts.create') }}">+ Nova pessoa</a></span></h1>
<p class="lead">Quem recebe por e-mail os avisos de ocorrências da rede, como queda de link e queda em massa de PPPoE. Cada pessoa escolhe os avisos que quer receber.</p>

@if ($mailOk)
  <div class="flash ok" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <span>Envio de e-mail configurado. Os avisos saem de <b>{{ $from }}</b>.</span>
    <form method="post" action="{{ route('admin.contacts.test_all') }}" style="margin:0">@csrf<button class="btn sec sm" type="submit">Enviar teste para todos</button></form>
  </div>
@else
  <div class="flash err">O envio de e-mail ainda não está configurado. Preencha <code>MAIL_HOST</code>, <code>MAIL_USERNAME</code>, <code>MAIL_PASSWORD</code> e <code>MAIL_FROM_ADDRESS</code> no <code>.env</code> e rode <code>docker compose up -d</code> (passo a passo no README). Os contatos já podem ser cadastrados.</div>
@endif

<div class="panel">
  @if ($contacts->isEmpty())
    <p class="muted" style="padding:14px 16px;margin:0">Ninguém cadastrado ainda.</p>
  @else
  <table>
    <thead><tr><th>Nome</th><th>E-mail</th><th>Telefone</th><th>Recebe</th><th>Situação</th><th></th></tr></thead>
    <tbody>
    @foreach ($contacts as $c)
      <tr>
        <td><b>{{ $c->name }}</b></td>
        <td>{{ $c->email ?? '—' }}</td>
        <td>{{ $c->phone ?? '—' }}</td>
        <td style="font-size:12px">{{ collect($c->events ?? [])->map(fn ($e) => \App\Mail\AlarmeMail::TITLES[$e] ?? $e)->implode(', ') ?: 'nada' }}</td>
        <td>@if ($c->active)<span class="st ok">Ativo</span>@else<span class="st off">Pausado</span>@endif</td>
        <td>
          <div class="actions">
            @if ($c->email && $mailOk)
              <form method="post" action="{{ route('admin.contacts.test', $c) }}">@csrf<button class="btn sec sm" type="submit">Testar</button></form>
            @endif
            <a class="btn sec sm" href="{{ route('admin.contacts.edit', $c) }}">Editar</a>
            <form method="post" action="{{ route('admin.contacts.destroy', $c) }}" data-confirm="Tirar {{ $c->name }} das notificações?">
              @csrf @method('DELETE')<button class="btn danger sm" type="submit">Remover</button>
            </form>
          </div>
        </td>
      </tr>
    @endforeach
    </tbody>
  </table>
  @endif
</div>
<p class="muted" style="font-size:12px;margin-top:10px">O telefone fica guardado para avisos por WhatsApp ou SMS, que ainda não estão ativos. Hoje os avisos saem por e-mail (e pelo Telegram, se configurado).</p>
@push('scripts')
<script>
document.querySelectorAll("form[data-confirm]").forEach((f) => f.addEventListener("submit", (e) => { if (!window.confirm(f.dataset.confirm)) e.preventDefault(); }));
</script>
@endpush
@endsection
