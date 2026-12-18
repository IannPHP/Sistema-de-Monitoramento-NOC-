<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $map->name }} · Mapas · Painel NOC · {{ config('noc.client_name') }}</title>
@include('partials.meta')
<link rel="stylesheet" href="/noc/style.css?v={{ filemtime(public_path('noc/style.css')) }}">
<link rel="stylesheet" href="/noc/admin.css?v={{ filemtime(public_path('noc/admin.css')) }}">
<link rel="stylesheet" href="/noc/map.css?v={{ filemtime(public_path('noc/map.css')) }}">
</head>
<body>
@include('partials.menu')
<header>
  <div class="title"><b>Mapas</b><span>{{ config('noc.client_name') }}</span></div>
  <div class="grow"></div>
  @if (config('noc.client_logo'))<img class="dw" src="/{{ ltrim(config('noc.client_logo'), '/') }}" alt="{{ config('noc.client_name') }}">@endif
</header>

<main class="mp-main">
  @if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
  @if ($errors->any())<div class="flash err">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

  <div class="mp-bar">
    <nav class="mp-tabs" aria-label="Mapas">
      @foreach ($maps as $m)
        <a href="{{ route('maps.show', $m) }}" @class(['on' => $m->id === $map->id])>{{ $m->name }}</a>
      @endforeach
      @if ($canEdit)<button type="button" class="mp-new" onclick="document.getElementById('mpNew').showModal()">+ Novo mapa</button>@endif
    </nav>
    <div class="grow"></div>
    <span class="mp-age" id="mpAge"></span>
    @if ($canEdit)<button type="button" class="btn sec sm mp-edit-btn" id="mpEdit">✎ Editar mapa</button>@endif
  </div>

  @if ($canEdit)
  <div class="mp-tools" id="mpTools" hidden>
    <label class="mp-name">Nome do mapa <input id="mpName" maxlength="60" value="{{ $map->name }}"></label>
    <div class="mp-addwrap">
      <button type="button" class="btn sm" id="mpAdd">+ Host</button>
      <div class="mp-palette" id="mpPalette" hidden></div>
    </div>
    <button type="button" class="btn sec sm" id="mpLegend" title="Cores com nome, significado e o que cada uma marca (caiu, perda, latência, saturação...)">🎨 Legenda de cores</button>
    <button type="button" class="btn sec sm" id="mpLinkMode" title="Clique em um host e depois no outro para ligar os dois">⟷ Ligar hosts</button>
    <span class="mp-hint" id="mpHint">Arraste os hosts para mudar de lugar. Clique para editar.</span>
    <div class="grow"></div>
    <button type="button" class="btn sec sm" id="mpGen" title="Refaz o mapa com o que a RB e os hosts monitoram hoje">↻ Gerar da RB</button>
    <button type="button" class="btn danger sm" id="mpDel">Apagar mapa</button>
    <button type="button" class="btn sec sm" id="mpCancel">Cancelar</button>
    <button type="button" class="btn sm" id="mpSave">Salvar</button>
  </div>
  @endif

  <div class="mp-wrap">
    <div class="mp-stage" id="mpStage">
      <img class="mp-brand" src="/noc/brand/codexbox-branco.png" alt="CODEXBOX">
      <svg id="mpSvg" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Mapa de topologia da rede"></svg>
      <div class="mp-key" id="mpKey"></div>
      <div class="mp-zoom">
        <button type="button" id="mpZin" title="Aproximar">+</button>
        <button type="button" id="mpZout" title="Afastar">−</button>
        <button type="button" id="mpZfit" title="Mostrar o mapa inteiro">⤢</button>
      </div>
      <div class="mp-empty" id="mpEmpty" hidden>Mapa vazio. @if ($canEdit)Clique em <b>✎ Editar mapa</b> e depois em <b>+ Host</b>.@endif</div>
    </div>
    <aside class="mp-side" id="mpSide" hidden></aside>
    <div class="mp-side mp-pop" id="mpPop" hidden></div>
  </div>
</main>

@if ($canEdit)
<dialog id="mpNew" class="mp-dlg">
  <form method="post" action="{{ route('maps.store') }}">
    @csrf
    <h3>Novo mapa</h3>
    <label>Nome<input name="name" maxlength="60" required placeholder="Ex.: POP Centro"></label>
    <label class="ck"><input type="checkbox" name="gerar" value="1"> Começar com a topologia da RB (links, portas, OLT, equipamentos e hosts)</label>
    <div class="mp-dlg-b">
      <button type="button" class="btn sec sm" onclick="this.closest('dialog').close()">Cancelar</button>
      <button class="btn sm">Criar</button>
    </div>
  </form>
</dialog>
<form id="mpGenForm" method="post" action="{{ route('maps.generate', $map) }}" hidden>@csrf</form>
<form id="mpDelForm" method="post" action="{{ route('maps.destroy', $map) }}" hidden>@csrf @method('DELETE')</form>
@endif

@php($mapCfg = ['id' => $map->id, 'url' => route('maps.data', $map), 'save' => route('maps.save', $map), 'canEdit' => $canEdit])
<script>window.NOC_MAP = {!! json_encode($mapCfg, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) !!};</script>
<script src="/noc/icons.js?v={{ filemtime(public_path('noc/icons.js')) }}"></script>
<script src="/noc/map.js?v={{ filemtime(public_path('noc/map.js')) }}"></script>
</body>
</html>
