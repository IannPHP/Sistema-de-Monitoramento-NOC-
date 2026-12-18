@php
  $u = auth()->user();
  $alarmOpen = \App\Models\Alarm::whereNull('resolved_at')->whereNull('acked_at');
  $alarmCount = (clone $alarmOpen)->count();
  $alarmCrit = $alarmCount && (clone $alarmOpen)->whereIn('level', ['critico', 'desastre'])->exists();
  $inAdmin = request()->routeIs('admin.*');
  $ico = [
    'painel' => '<path d="M3 3h7v9H3zM14 3h7v5h-7zM14 12h7v9h-7zM3 16h7v5H3z"/>',
    'alarmes' => '<path d="M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
    'relatorios' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    'mapas' => '<circle cx="5" cy="6" r="2.5"/><circle cx="19" cy="6" r="2.5"/><circle cx="12" cy="18" r="2.5"/><path d="M7.5 6h9M6.3 8.2l4.4 7.6M17.7 8.2l-4.4 7.6"/>',
    'admin' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
    'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
    'sair' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
    'recolher' => '<path d="M15 18l-6-6 6-6"/>',
    'menu' => '<path d="M3 6h18M3 12h18M3 18h18"/>',
  ];
  $svg = fn ($k) => '<svg class="mi" viewBox="0 0 24 24" aria-hidden="true">'.$ico[$k].'</svg>';
@endphp
<script>if (localStorage.getItem('nocMenu') === 'mini') document.documentElement.classList.add('menu-mini');</script>
{{-- tamanho da página (− / + no topo do painel), lembrado no navegador e usado em todas as telas --}}
<script>(function(){var z=Number(localStorage.getItem('nocZoom'))||100;if(z!==100)document.documentElement.style.zoom=z/100;})();</script>
<link rel="stylesheet" href="/noc/menu.css?v={{ filemtime(public_path('noc/menu.css')) }}">
<button class="menu-open" type="button" aria-label="Abrir menu" onclick="document.documentElement.classList.add('menu-show')">{!! $svg('menu') !!}</button>
<aside class="sidemenu" aria-label="Menu principal">
  <div class="sm-top">
    <a class="sm-brand" href="{{ route('dashboard') }}" title="Painel NOC">
      <img class="sm-logo" src="/noc/brand/codexbox-branco.png" alt="CODEXBOX">
      <img class="sm-icon" src="/noc/brand/icone-branco.png" alt="CODEXBOX">
    </a>
    <button class="sm-toggle" type="button" title="Recolher ou abrir o menu" aria-label="Recolher menu"
      onclick="var h=document.documentElement;if(h.classList.contains('menu-show')){h.classList.remove('menu-show');return}h.classList.toggle('menu-mini');localStorage.setItem('nocMenu',h.classList.contains('menu-mini')?'mini':'')">{!! $svg('recolher') !!}</button>
  </div>
  <div class="sm-client"><b>Painel NOC</b><span>{{ config('noc.client_name') }}</span></div>

  <nav class="sm-nav">
    <a href="{{ route('dashboard') }}" @class(['on' => request()->routeIs('dashboard')]) title="Painel">{!! $svg('painel') !!}<span>Painel</span></a>
    <a href="{{ route('alarms') }}" @class(['on' => request()->routeIs('alarms*')]) title="Alarmes">{!! $svg('alarmes') !!}<span>Alarmes</span>
      @if ($alarmCount)<em @class(['sm-badge', 'crit' => $alarmCrit]) title="{{ $alarmCount }} alarme(s) ativo(s) sem reconhecimento">{{ $alarmCount }}</em>@endif
    </a>
    <a href="{{ route('reports') }}" @class(['on' => request()->routeIs('reports*')]) title="Relatórios">{!! $svg('relatorios') !!}<span>Relatórios</span></a>
    <a href="{{ route('maps') }}" @class(['on' => request()->routeIs('maps*')]) title="Mapas">{!! $svg('mapas') !!}<span>Mapas</span></a>
    @if ($u->canManageDevices())
      <details class="sm-group" @if ($inAdmin) open @endif>
        <summary @class(['on' => $inAdmin]) title="Administração">{!! $svg('admin') !!}<span>Administração</span><i class="sm-caret"></i></summary>
        <a href="{{ route('admin.devices.index') }}" @class(['on' => request()->routeIs('admin.devices.*')])><span>Equipamentos</span></a>
        <a href="{{ route('admin.rules.index') }}" @class(['on' => request()->routeIs('admin.rules.*')])><span>Regras de alarme</span></a>
        <a href="{{ route('admin.contacts.index') }}" @class(['on' => request()->routeIs('admin.contacts.*')])><span>Notificações</span></a>
        @if ($u->isAdmin())
          <a href="{{ route('admin.users.index') }}" @class(['on' => request()->routeIs('admin.users.*')])><span>Usuários</span></a>
        @endif
      </details>
    @endif
  </nav>

  <div class="sm-bottom">
    <div class="sm-user" title="{{ $u->email }}">{!! $svg('user') !!}<span><b>{{ $u->name }}</b><small>{{ $u->roleName() }}</small></span></div>
    <form method="post" action="{{ route('logout') }}">@csrf<button type="submit" title="Sair">{!! $svg('sair') !!}<span>Sair</span></button></form>
  </div>
</aside>
<div class="menu-shade" onclick="document.documentElement.classList.remove('menu-show')"></div>
