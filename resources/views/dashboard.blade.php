<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Painel NOC · {{ config('noc.client_name') }}</title>
@include('partials.meta')
<link rel="stylesheet" href="/noc/uPlot.min.css">
<link rel="stylesheet" href="/noc/style.css?v={{ filemtime(public_path('noc/style.css')) }}">
</head>
<body>
@include('partials.menu')
<header>
  <div class="title"><b>Monitoramento</b><span id="client">{{ config('noc.client_name') }}</span></div>
  @if (config('noc.client_logo'))<img class="dw" src="/{{ ltrim(config('noc.client_logo'), '/') }}" alt="{{ config('noc.client_name') }}">@endif
  <div class="grow"></div>
  <div class="devsel" id="devsel">
    <select id="selRb" aria-label="RB" hidden></select>
    <select id="selOlt" aria-label="OLT" hidden></select>
  </div>
  <div class="ranges" id="ranges">
    <button data-r="1h" class="on">1h</button><button data-r="6h">6h</button><button data-r="24h">24h</button>
    <button data-r="7d">7 dias</button><button data-r="30d">30 dias</button>
  </div>
  @php($bellOpen = \App\Models\Alarm::whereNull('resolved_at')->whereNull('acked_at'))
  @php($bellCount = (clone $bellOpen)->count())
  <a class="bell" id="bell" href="{{ route('alarms') }}" title="Alarmes ativos sem reconhecimento" aria-label="Alarmes">
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
    <em id="bellcount" @class(['crit' => $bellCount && (clone $bellOpen)->whereIn('level', ['critico', 'desastre'])->exists()]) @if (!$bellCount) hidden @endif>{{ $bellCount }}</em>
  </a>
  <div class="zoomctl" id="zoomctl" title="Diminuir ou aumentar a página (como o zoom do navegador)">
    <button type="button" data-z="-1" aria-label="Diminuir">−</button><button type="button" data-z="0" id="zoomval" title="Voltar para 100%">100%</button><button type="button" data-z="1" aria-label="Aumentar">+</button>
  </div>
  <button type="button" class="nc-editbtn" id="nc-edit" hidden title="Mover, esconder e escolher as informações de cada quadro">✎ Editar layout</button>
  <div class="live"><span class="dot" id="dot"></span><span id="updated">conectando…</span></div>
</header>

<main>
  <div class="banner info" id="setup">Nenhum equipamento cadastrado ainda. @if (auth()->user()->canManageDevices())<a href="{{ route('admin.devices.create') }}">Cadastre a RB e a OLT na Administração</a>.@else Peça para um administrador cadastrar a RB e a OLT.@endif</div>

  <section class="cards" id="tiles" aria-label="Resumo"></section>
  {{-- cartões antigos: ficam escondidos (o script ainda preenche alguns campos deles) --}}
  <section class="tiles" id="legacy-tiles" hidden>
    <div class="tile wt" id="tile-link" style="order:10">
      <div class="label"><span id="wanpre">Link </span><span id="wanif">ether1</span></div>
      <div><span class="status unk" id="wanstatus">—</span></div>
      <div class="sub" id="wanlink">—</div>
    </div>
    <div class="tile wt" id="tile-dn" style="order:20">
      <div class="label"><span class="sw" style="background:var(--down)"></span>Download agora</div>
      <div class="xn" data-xn hidden></div>
      <div class="value num" id="rx">—</div>
      <div class="meter"><i id="rxbar" style="width:0"></i></div>
      <div class="sub" id="rxpct">— da capacidade</div>
    </div>
    <div class="tile wt" id="tile-up" style="order:30">
      <div class="label"><span class="sw" style="background:var(--up)"></span>Upload agora</div>
      <div class="xn" data-xn hidden></div>
      <div class="value num" id="tx">—</div>
      <div class="sub" id="peak">Pico hoje: —</div>
    </div>
    <div class="tile wt" id="tile-today" style="order:40">
      <div class="label">Consumo hoje</div>
      <div class="xn" data-xn hidden></div>
      <div class="value num" id="today">—</div>
      <div class="sub" id="todaysub">↓ — · ↑ —</div>
    </div>
    <div data-need="pppoe" class="tile" style="order:50">
      <div class="label">Clientes PPPoE</div>
      <div class="value num" id="pppoe">—</div>
      <div class="sub" id="pppoesub">clientes conectados</div>
    </div>
    <div data-need="olt" class="tile" style="order:60">
      <div class="label" id="oltlabel">OLT</div>
      <div><span class="status unk" id="oltstatus">—</span></div>
      <div class="sub" id="oltsub">—</div>
    </div>
    <div class="tile" style="order:70">
      <div class="label">RB · CPU</div>
      <div class="value num" id="cpu">—</div>
      <div class="sub" id="rbsub">—</div>
    </div>
  </section>

  <section class="tiles others" id="others" hidden></section>

  <section class="grid">
    <div class="span-12 linkgrid" id="linkgrid">
    <div class="wanrow" data-sz="l:main">
      <div class="panel lpanel">
        <h2><span class="ltag main" id="wantag">PRINCIPAL</span><span class="ltt">Tráfego do link: <b id="wanif2">—</b></span><span class="xst" id="wanst"></span>
          <span class="hint right" id="wanhint"></span></h2>
        <div class="lnow"><span class="dn">↓ Download: <b id="bigdn">—</b></span><i>•</i><span class="up">↑ Upload: <b id="bigup">—</b></span></div>
        <div class="chart" id="c-wan"></div>
      </div>
    </div>
    </div>

    <div class="panel span-12" id="equippanel" hidden>
      <h2>Equipamentos da rede <span class="hint" id="equipcount"></span><span class="hint right">portas e ping feitos pela RB a cada coleta</span></h2>
      <div class="equip" id="equip"></div>
    </div>

    <div data-need="pppoe" class="panel span-6">
      <h2>Clientes PPPoE online <span class="hint">sessões ativas na RB</span></h2>
      <div class="chart" id="c-pppoe"></div>
    </div>
    <div data-need="olt" class="panel span-6">
      <h2>Tráfego da OLT
        <span class="hint right" id="oltsrc"></span></h2>
      <div class="pingnow" id="oltports"></div>
      <div class="chart" id="c-olt"></div>
    </div>

    <div class="panel span-6 rbping" hidden>
      <h2>Perda de pacotes <span class="hint">ping feito pela RB</span></h2>
      <div class="pingnow" id="pingnow"></div>
      <div class="chart" id="c-rbloss"></div>
    </div>
    <div class="panel span-6 rbping" hidden>
      <h2>Latência <span class="hint">média dos pings da RB</span></h2>
      <div class="chart" id="c-rbrtt"></div>
    </div>

    <div class="panel span-8">
      <h2>Consumo diário do link <span class="hint">últimos 30 dias</span>
        <span class="hint right num" id="monthtotal"></span></h2>
      <div class="chart" id="c-usage"></div>
    </div>
    <div data-need="olt" class="panel span-4">
      <h2 id="oltname">OLT</h2>
      <dl class="kv" id="oltkv"><dt>Status</dt><dd>—</dd></dl>
      <table class="pons" style="margin-top:14px">
        <thead><tr><th>PON</th><th class="r">Online</th><th class="r">Offline</th><th class="r">Sinal médio</th><th class="r">Pior sinal</th></tr></thead>
        <tbody id="pons"></tbody>
      </table>
    </div>

    <div data-need="pppoe" class="panel span-8">
      <h2>Clientes PPPoE <span class="hint" id="pppoecount"></span>
        <span class="tools right"><span class="ranges small" id="pppstate"><button data-s="todos" class="on">Todos</button><button data-s="online">Online</button><button data-s="offline">Offline</button></span>
        <select id="pppfirst" class="minisel" aria-label="Ordem"><option value="online">Online primeiro</option><option value="offline">Offline primeiro</option></select>
        <input type="search" id="q" placeholder="Buscar usuário, IP ou MAC"></span></h2>
      <div class="tablewrap">
        <table>
          <thead><tr>
            <th data-k="online">Situação</th><th data-k="user">Usuário</th><th data-k="address">IP</th><th data-k="mac">MAC</th>
            <th data-k="uptime_s" class="r">Conectado há</th>
            <th data-k="down_bps" class="r sorted">Download</th><th data-k="up_bps" class="r">Upload</th>
            <th data-k="today_down_bytes" class="r">Consumo hoje</th>
          </tr></thead>
          <tbody id="tbody"></tbody>
        </table>
      </div>
      <button class="more" id="more">Mostrar todos</button>
    </div>
    <div class="panel span-4">
      <h2>Eventos e alertas <a class="hint" href="{{ route('alarms') }}">ver alarmes →</a></h2>
      <ul class="events" id="events"></ul>
    </div>

    <div data-need="olt" class="panel span-6">
      <h2>Sinal das ONUs <span class="hint">piores primeiro · alerta abaixo de <span id="weaklimit">-27</span> dBm</span>
        <span class="tools right"><input type="search" id="qonu" placeholder="Buscar ONU, MAC ou nome" style="width:190px"></span></h2>
      <div class="tablewrap" style="max-height:330px">
        <table>
          <thead><tr><th>ONU</th><th>Nome</th><th>MAC</th><th>Status</th><th class="r">Sinal RX</th></tr></thead>
          <tbody id="onus"></tbody>
        </table>
      </div>
    </div>
    <div data-need="olt" class="panel span-6">
      <h2>ONUs online na OLT</h2>
      <div class="chart" id="c-onu"></div>
    </div>

    <div data-need="olt" class="panel span-6">
      <h2>Latência até a OLT <span class="hint" id="pinghint">ping (ms)</span></h2>
      <div class="chart" id="c-ping"></div>
    </div>
    <div class="panel span-6" id="rbpanel">
      <h2>Roteador (RB) <span class="hint" id="rbname"></span>
</h2>
      <div class="chart" id="c-rb"></div>
    </div>
  </section>
  <section class="tiles others" id="others-end" hidden></section>
</main>
@include('partials.footer')
<div class="nc-editbar" id="nc-bar" hidden>
  <span><b>Editando o layout</b> · arraste os quadros para mudar a posição, ✎ escolhe as informações, ▲▼ move os blocos da página</span>
  <span class="grow"></span>
  <button type="button" class="btn sec" id="nc-reset">Restaurar padrão</button>
  <button type="button" class="btn sec" id="nc-cancel">Cancelar</button>
  <button type="button" class="btn" id="nc-save">Salvar layout</button>
</div>
<dialog class="nc-dlg" id="nc-dlg"></dialog>

<script src="/noc/uPlot.iife.min.js"></script>
<script src="/noc/icons.js?v={{ filemtime(public_path('noc/icons.js')) }}"></script>
<script src="/noc/cards.js?v={{ filemtime(public_path('noc/cards.js')) }}"></script>
<script src="/noc/app.js?v={{ filemtime(public_path('noc/app.js')) }}"></script>
</body>
</html>
