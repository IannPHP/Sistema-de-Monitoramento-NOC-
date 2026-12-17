<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Entrar · Painel NOC</title>
@include('partials.meta')
<link rel="stylesheet" href="/noc/style.css">
<style>
  body { min-height: 100vh; display: grid; place-items: center; }
  .card { width: min(380px, 92vw); background: var(--panel); border: 1px solid var(--line); border-radius: 14px; padding: 30px 28px; }
  .logos { display: flex; align-items: center; justify-content: center; gap: 16px; margin-bottom: 22px; }
  .logos img:first-child { height: 64px; } .logos img:last-child { height: 54px; border-radius: 8px; }
  h1 { font-size: 18px; text-align: center; margin: 0 0 4px; } p { color: var(--muted); text-align: center; margin: 0 0 20px; font-size: 13px; }
  label { display: block; font-size: 13px; color: var(--muted); margin: 12px 0 6px; }
  input { width: 100%; background: var(--panel-2); border: 1px solid var(--line); color: var(--text); border-radius: 8px; padding: 11px 12px; font: inherit; font-size: 16px; }
  input:focus { outline: none; border-color: var(--brand); }
  button { width: 100%; margin-top: 20px; background: var(--brand); color: #fff; border: 0; border-radius: 8px; padding: 12px; font: inherit; font-weight: 700; cursor: pointer; }
  button:hover { background: #4682bb; }
  .err { background: rgba(235,79,80,.12); border: 1px solid rgba(235,79,80,.5); color: #ff9c9d; border-radius: 8px; padding: 9px 12px; font-size: 13px; }
</style>
</head>
<body>
<form class="card" method="post" action="/login">
  @csrf
  <div class="logos"><img src="/noc/brand/codexbox-branco.png" alt="CODEXBOX">@if (config('noc.client_logo'))<img src="/{{ ltrim(config('noc.client_logo'), '/') }}" alt="{{ config('noc.client_name') }}">@endif</div>
  <h1>Painel NOC</h1>
  <p>{{ config('noc.client_name') }} · monitoramento 24h</p>
  @if ($errors->any())<div class="err">{{ $errors->first() }}</div>@endif
  <label for="email">E-mail</label>
  <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
  <label for="password">Senha</label>
  <input id="password" name="password" type="password" autocomplete="current-password" required>
  <button type="submit">Entrar</button>
</form>
</body>
</html>
