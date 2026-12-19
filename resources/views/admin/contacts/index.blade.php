@extends('admin.layout')
@section('title', 'Notificações')
@section('content')
<h1>Notificações <span class="right"><a class="btn" href="{{ route('admin.contacts.create') }}">+ Nova pessoa</a></span></h1>
<p class="lead">Quem recebe por e-mail (e, se quiser, no WhatsApp) os avisos de ocorrências da rede, como queda de link e queda em massa de PPPoE. Cada pessoa escolhe os avisos que quer receber.</p>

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
<p class="muted" style="font-size:12px;margin-top:10px">Com "WhatsApp no privado" ligado abaixo, quem tem telefone também recebe no WhatsApp os avisos que escolheu.</p>

<section class="fs chatbox" id="chatPanel">
  <h2>WhatsApp e Telegram <span class="hint">os alarmes do painel também chegam no grupo escolhido</span></h2>
  <div id="chatBox"><p class="muted">Carregando…</p></div>
</section>
@push('scripts')
<script>
(function () {
  const box = document.getElementById('chatBox'); if (!box) return;
  const csrf = document.querySelector('meta[name=csrf-token]')?.content || '{{ csrf_token() }}';
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const opt = (list, cur, empty) => `<option value="">${empty}</option>` + (list || []).map((g) => `<option value="${esc(g.id)}" ${g.id === cur ? 'selected' : ''}>${esc(g.name)}</option>`).join('')
    + (cur && !(list || []).some((g) => g.id === cur) ? `<option value="${esc(cur)}" selected>${esc(cur)}</option>` : '');
  let dirty = false, timer = null;
  async function call(method, url, body) {
    const r = await fetch(url, { method, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || ('Erro ' + r.status));
    return j;
  }
  function render(d) {
    const w = d.whatsapp, t = d.telegram, c = d.cfg;
    let wa;
    if (!w.on) wa = `<p class="muted">Desligado. Coloque <code>WAHA_API_KEY</code> (a mesma do WAHA da VPS) no <code>.env</code> e suba com a rede do WhatsApp (passo a passo no README).</p>`;
    else if (w.status === 'WORKING') wa = `<p>Conectado como <b>${esc(w.me || '')}</b>.</p><div class="field"><label>Grupo que recebe os alarmes</label><select name="whatsapp_chat">${opt(w.groups, c.whatsapp_chat, '— nenhum grupo —')}</select></div>`;
    else if (w.status === 'SCAN_QR_CODE') wa = `<p>O WhatsApp ainda não está conectado. Conecte pelo <b>CODEXBOX Cloud</b> (Configurações → WhatsApp), ou leia este QR com o chip dos alertas (⋮ → Dispositivos conectados → Conectar dispositivo).</p>${w.qr ? `<div class="qrbox"><img src="${w.qr}" alt="QR code do WhatsApp"></div>` : ''}`;
    else if (w.status === 'ERRO') wa = `<p class="err-t">${esc(w.error)}</p>`;
    else wa = `<p class="muted">Iniciando a conexão com o WhatsApp…</p>`;
    let tg;
    if (!t.on) tg = `<p class="muted">Desligado. Coloque <code>TELEGRAM_BOT_TOKEN</code> no <code>.env</code> (bot criado no @BotFather) e rode <code>docker compose up -d</code>.</p>`;
    else if (t.error) tg = `<p class="err-t">${esc(t.error)}</p>`;
    else tg = `<p>Bot <b>${esc(t.bot)}</b>. Adicione o bot no grupo e mande qualquer mensagem lá; o grupo aparece aqui.</p><div class="field"><label>Grupo que recebe os alarmes</label><select name="telegram_chat">${opt(t.chats, c.telegram_chat, '— nenhum grupo —')}</select></div>`;
    const st = (on, ok, txt) => `<span class="st ${on ? (ok ? 'ok' : 'warn') : 'off'}">${txt}</span>`;
    box.innerHTML = `
      <div class="chat-grid">
        <div class="chat-card"><h3>WhatsApp ${w.on ? st(true, w.status === 'WORKING', w.status === 'WORKING' ? 'Conectado' : (w.status === 'ERRO' ? 'Erro' : 'Aguardando')) : st(false, false, 'Desligado')}</h3>${wa}</div>
        <div class="chat-card"><h3>Telegram ${t.on ? st(true, !t.error, t.error ? 'Erro' : 'Ligado') : st(false, false, 'Desligado')}</h3>${tg}</div>
      </div>
      <div class="row" style="margin-top:12px;max-width:460px">
        <div class="field"><label>Mandar</label><select name="level"><option value="todos" ${c.level === 'todos' ? 'selected' : ''}>todos (atenção, crítico e desastre)</option><option value="critico" ${c.level === 'critico' ? 'selected' : ''}>só crítico e desastre</option></select></div>
      </div>
      <label class="check" style="margin-top:12px"><input type="checkbox" name="pppoe_cliente" ${c.pppoe_cliente ? 'checked' : ''}> Mandar também a queda de cada cliente PPPoE no grupo <span class="hint">podem ser dezenas de mensagens</span></label>
      <label class="check" style="margin-top:8px"><input type="checkbox" name="contacts_wa" ${c.contacts_wa ? 'checked' : ''}> WhatsApp no privado de quem tem telefone na lista acima <span class="hint">cada um recebe os avisos que escolheu</span></label>
      <div class="actions" style="justify-content:flex-start;margin-top:14px">
        <button class="btn" type="button" id="chatSave">Salvar</button>
        <button class="btn sec" type="button" id="chatTest">Mandar mensagem de teste</button>
        <span class="muted" id="chatMsg" style="font-size:13px"></span>
      </div>`;
    box.querySelectorAll('select, input').forEach((el) => el.addEventListener('change', () => { dirty = true; }));
    const msg = (t, ok) => { const m = document.getElementById('chatMsg'); m.textContent = t; m.style.color = ok ? 'var(--good)' : '#ff9c9d'; };
    const val = (n) => box.querySelector(`[name=${n}]`);
    document.getElementById('chatSave').onclick = async () => {
      try {
        await call('POST', '{{ route('admin.chat.save') }}', {
          whatsapp_chat: val('whatsapp_chat') ? val('whatsapp_chat').value : c.whatsapp_chat,
          telegram_chat: val('telegram_chat') ? val('telegram_chat').value : c.telegram_chat,
          level: val('level').value, pppoe_cliente: val('pppoe_cliente').checked, contacts_wa: val('contacts_wa').checked });
        dirty = false; msg('Salvo.', true);
      } catch (e) { msg(e.message, false); }
    };
    document.getElementById('chatTest').onclick = async () => {
      if (dirty) { msg('Salve antes de testar.', false); return; }
      msg('Enviando…', true);
      try { const r = await call('POST', '{{ route('admin.chat.test') }}'); msg('Enviado: ' + r.sent.join(', '), true); } catch (e) { msg(e.message, false); }
    };
  }
  async function load() {
    clearTimeout(timer);
    let again = 15000;
    try { if (!dirty) { const d = await call('GET', '{{ route('admin.chat.state') }}'); render(d); if (d.whatsapp.on && d.whatsapp.status !== 'WORKING') again = 5000; } }
    catch (e) { box.innerHTML = `<p class="err-t">${esc(e.message)}</p>`; }
    timer = setTimeout(load, again);
  }
  load();
})();
document.querySelectorAll("form[data-confirm]").forEach((f) => f.addEventListener("submit", (e) => { if (!window.confirm(f.dataset.confirm)) e.preventDefault(); }));
</script>
@endpush
@endsection
