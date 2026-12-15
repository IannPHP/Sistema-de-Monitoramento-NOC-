<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') · Administração · Painel NOC</title>
<link rel="icon" href="/noc/brand/icone-branco.png">
<link rel="stylesheet" href="/noc/style.css?v={{ filemtime(public_path('noc/style.css')) }}">
<link rel="stylesheet" href="/noc/admin.css?v={{ filemtime(public_path('noc/admin.css')) }}">
</head>
<body>
<header>
  <img class="logo" src="/noc/brand/codexbox-branco.png" alt="CODEXBOX">
  <div class="sep"></div>
  <div class="title"><b>Administração</b><span>{{ config('noc.client_name') }}</span></div>
  <nav class="adm-nav">
    <a href="{{ route('dashboard') }}">Painel</a>
    <a href="{{ route('reports') }}">Relatórios</a>
    <a href="{{ route('admin.devices.index') }}" @class(['on' => request()->routeIs('admin.devices.*')])>Equipamentos</a>
    <a href="{{ route('admin.contacts.index') }}" @class(['on' => request()->routeIs('admin.contacts.*')])>Notificações</a>
    @if (auth()->user()->isAdmin())
      <a href="{{ route('admin.users.index') }}" @class(['on' => request()->routeIs('admin.users.*')])>Usuários</a>
    @endif
  </nav>
  <div class="grow"></div>
  <span class="who">{{ auth()->user()->name }} · {{ auth()->user()->roleName() }}</span>
  <form method="post" action="{{ route('logout') }}" style="margin:0">@csrf<button class="btn-ghost" type="submit">Sair</button></form>
</header>
<main class="adm">
  @if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
  @if ($errors->any())
    <div class="flash err">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
  @endif
  @yield('content')
</main>
@stack('scripts')
</body>
</html>
