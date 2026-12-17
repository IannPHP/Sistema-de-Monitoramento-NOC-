<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title') · Administração · Painel NOC</title>
@include('partials.meta')
<link rel="stylesheet" href="/noc/style.css?v={{ filemtime(public_path('noc/style.css')) }}">
<link rel="stylesheet" href="/noc/admin.css?v={{ filemtime(public_path('noc/admin.css')) }}">
</head>
<body>
@include('partials.menu')
<header>
  <div class="title"><b>Administração</b><span>@yield('title') · {{ config('noc.client_name') }}</span></div>
  <div class="grow"></div>
  @if (config('noc.client_logo'))<img class="dw" src="/{{ ltrim(config('noc.client_logo'), '/') }}" alt="{{ config('noc.client_name') }}">@endif
</header>
<main class="adm">
  @if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
  @if ($errors->any())
    <div class="flash err">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>
  @endif
  @yield('content')
</main>
<script>
// celular: as tabelas viram cartões; cada célula leva o nome da coluna
document.querySelectorAll('main.adm .panel > table:not(.rules)').forEach(function (t) {
  var h = Array.prototype.map.call(t.querySelectorAll('thead th'), function (th) { return th.textContent.trim(); });
  t.classList.add('stack');
  t.querySelectorAll('tbody tr').forEach(function (tr) {
    Array.prototype.forEach.call(tr.children, function (td, i) { if (!td.hasAttribute('data-l') && h[i]) td.setAttribute('data-l', h[i]); });
  });
});
</script>
<script src="/noc/icons.js?v={{ filemtime(public_path('noc/icons.js')) }}"></script>
@stack('scripts')
</body>
</html>
