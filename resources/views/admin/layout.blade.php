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
@include('partials.menu')
<header>
  <div class="title"><b>Administração</b><span>@yield('title') · {{ config('noc.client_name') }}</span></div>
  <div class="grow"></div>
  <img class="dw" src="/noc/brand/dw-telecom.jpg" alt="DW Telecom">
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
