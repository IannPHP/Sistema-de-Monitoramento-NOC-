@php
  use App\Models\Alarm;
  use App\Http\Controllers\AlarmController;
  $tz = new DateTimeZone(config('noc.timezone'));
  $now = time();
  $fmt = fn (int $ts, string $f) => (new DateTime('@'.$ts))->setTimezone($tz)->format($f);
  $today = $fmt($now, 'Y-m-d');
  $yesterday = $fmt($now - 86400, 'Y-m-d');
  // grupo de cada linha: hora (hoje), "Ontem" ou a data, para as linhas separadoras como no Zabbix
  $groupOf = function (Alarm $a) use ($fmt, $today, $yesterday) {
      $day = $fmt($a->started_at, 'Y-m-d');
      return $day === $today ? 'h'.$fmt($a->started_at, 'H') : ($day === $yesterday ? 'ontem' : 'd'.$day);
  };
  $labelOf = function (string $g, ?string $next) use ($today) {
      if ($g[0] === 'h') {
          return ($next === null || $next[0] !== 'h') ? 'Hoje' : substr($g, 1).':00';
      }
      if ($g === 'ontem') return 'Ontem';
      return implode('/', array_reverse(explode('-', substr($g, 1))));
  };
  $q = fn (array $over) => route('alarms', array_filter(array_merge(['status' => $status, 'equipamento' => $device, 'nivel' => $level, 'pendentes' => $pending ? 1 : null], $over), fn ($v) => $v !== null && $v !== ''));
  $rows = $alarms->values();
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Alarmes · Painel NOC · {{ config('noc.client_name') }}</title>
@include('partials.meta')
<link rel="stylesheet" href="/noc/style.css?v={{ filemtime(public_path('noc/style.css')) }}">
<link rel="stylesheet" href="/noc/admin.css?v={{ filemtime(public_path('noc/admin.css')) }}">
<link rel="stylesheet" href="/noc/alarms.css?v={{ filemtime(public_path('noc/alarms.css')) }}">
</head>
<body>
@include('partials.menu')
<header>
  <div class="title"><b>Alarmes</b><span>{{ config('noc.client_name') }}</span></div>
  <div class="grow"></div>
  <div class="al-sum">
    <span class="chip {{ $summary['ativos'] ? 'on' : 'ok' }}"><b class="num">{{ $summary['ativos'] }}</b> ativos</span>
    <a class="chip {{ $summary['desastre'] ? 'dis' : '' }}" href="{{ $q(['nivel' => 'desastre', 'status' => 'ativos']) }}"><i style="background:var(--lv-desastre)"></i><b class="num">{{ $summary['desastre'] }}</b> desastre</a>
    <a class="chip {{ $summary['critico'] ? 'cri' : '' }}" href="{{ $q(['nivel' => 'critico', 'status' => 'ativos']) }}"><i style="background:var(--lv-critico)"></i><b class="num">{{ $summary['critico'] }}</b> crítico</a>
    <a class="chip {{ $summary['atencao'] ? 'ate' : '' }}" href="{{ $q(['nivel' => 'atencao', 'status' => 'ativos']) }}"><i style="background:var(--lv-atencao)"></i><b class="num">{{ $summary['atencao'] }}</b> atenção</a>
    <span class="chip {{ $summary['pendentes'] ? 'warn' : '' }}"><b class="num">{{ $summary['pendentes'] }}</b> sem reconhecimento</span>
  </div>
  @if ($canAck)<a class="btn-ghost" href="{{ route('admin.rules.index') }}">Regras de alarme</a>@endif
  @if (config('noc.client_logo'))<img class="dw" src="/{{ ltrim(config('noc.client_logo'), '/') }}" alt="{{ config('noc.client_name') }}">@endif
</header>

<main class="al-main">
  @if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
  @if ($errors->any())<div class="flash err">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

  <form class="al-filters" method="get" action="{{ route('alarms') }}">
    <div class="ranges al-status">
      @foreach (AlarmController::STATUS as $k => $v)
        <a href="{{ $q(['status' => $k]) }}" @class(['on' => $status === $k])>{{ $v }}</a>
      @endforeach
    </div>
    <input type="hidden" name="status" value="{{ $status }}">
    <label>Equipamento
      <select name="equipamento" onchange="this.form.submit()">
        <option value="">Todos</option>
        @foreach ($devices as $d)<option value="{{ $d->id }}" @selected($device === $d->id)>{{ $d->name }}</option>@endforeach
      </select>
    </label>
    <label>Classe
      <select name="nivel" onchange="this.form.submit()">
        <option value="">Todas</option>
        @foreach (Alarm::LEVELS as $k => $v)<option value="{{ $k }}" @selected($level === $k)>{{ $v }}</option>@endforeach
      </select>
    </label>
    <label class="al-check"><input type="checkbox" name="pendentes" value="1" @checked($pending) onchange="this.form.submit()"> Só sem reconhecimento</label>
    <span class="grow"></span>
    <span class="al-hint">@if ($status !== 'ativos')Últimos {{ $days }} dias · @endif Atualiza sozinho a cada minuto</span>
  </form>

  <div class="al-card">
    <table class="al-table">
      <thead>
        <tr>
          <th class="c-time">Tempo ▾</th>
          <th class="c-status">Status</th>
          <th class="c-host">Equipamento</th>
          <th class="c-prob">Problema · Classe</th>
          <th class="c-dur">Duração</th>
          <th class="c-ack">Reconhecido</th>
          <th class="c-act">Ações</th>
        </tr>
      </thead>
      <tbody>
      @forelse ($rows as $i => $a)
        @php
          $g = $groupOf($a);
          $next = isset($rows[$i + 1]) ? $groupOf($rows[$i + 1]) : null;
          $comments = $a->notes->whereNotNull('message')->count();
          $isToday = $g[0] === 'h';
        @endphp
        <tr @class(['al-row', 'resolved' => ! $a->isOpen(), 'acked' => $a->isAcked()])>
          <td class="c-time num"><span class="tl"></span>{{ $fmt($a->started_at, $isToday ? 'H:i:s' : 'd/m H:i:s') }}</td>
          <td class="c-status">
            @if ($a->isOpen())<span class="st st-prob">PROBLEMA</span>
            @else<span class="st ok" title="Resolvido em {{ $fmt($a->resolved_at, 'd/m/Y H:i:s') }}">RESOLVIDO</span>@endif
          </td>
          <td class="c-host">{{ $a->source }}</td>
          <td class="c-prob">
            <div @class(['prob', 'lv-'.$a->level])>
              <span class="sev">{{ $a->levelName() }}</span>
              <span class="msg">{{ $a->message }}</span>
              @if ($a->isAcked())
                <span class="ackpill" title="Reconhecido por {{ $a->acked_by_name }} em {{ $fmt($a->acked_at, 'd/m/Y H:i') }}">
                  <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>{{ $a->acked_by_name }} · {{ $fmt($a->acked_at, $fmt($a->acked_at, 'Y-m-d') === $today ? 'H:i' : 'd/m H:i') }}
                </span>
              @endif
            </div>
          </td>
          <td class="c-dur num" data-start="{{ $a->started_at }}" @if (! $a->isOpen()) data-end="{{ $a->resolved_at }}" @endif>{{ Alarm::duration($a->seconds($now)) }}</td>
          <td class="c-ack">
            <button type="button" class="linkbtn {{ $a->isAcked() ? 'yes' : 'no' }}" data-open="{{ $a->id }}">{{ $a->isAcked() ? 'Sim' : 'Não' }}</button>
          </td>
          <td class="c-act">
            <span class="icons">
              @if ($a->isAcked())<span class="ic-ack" title="Reconhecido por {{ $a->acked_by_name }}"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>@endif
              @if ($comments)<button type="button" class="ic-msg" data-open="{{ $a->id }}" title="{{ $comments }} comentário(s)"><svg viewBox="0 0 24 24"><path d="M4 5h16v11H9l-5 4z"/></svg><b>{{ $comments }}</b></button>@endif
            </span>
            <button type="button" class="linkbtn" data-open="{{ $a->id }}">{{ $canAck ? 'Atualizar' : 'Detalhes' }}</button>
          </td>
        </tr>
        @if ($next !== $g)
          <tr class="al-sep"><td class="c-time"><span class="tl"></span><b>{{ $labelOf($g, $next) }}</b></td><td colspan="6"></td></tr>
        @endif

        <template id="al-{{ $a->id }}">
          <div class="dlg-head lv-{{ $a->level }}">
            <span class="sev">{{ $a->levelName() }}</span>
            <b>{{ $a->message }}</b>
          </div>
          <dl class="dlg-info">
            <dt>Equipamento</dt><dd>{{ $a->source }}</dd>
            <dt>Tipo</dt><dd>{{ $a->categoryName() }}</dd>
            <dt>Início</dt><dd>{{ $fmt($a->started_at, 'd/m/Y H:i:s') }}</dd>
            <dt>Situação</dt><dd>@if ($a->isOpen())<span class="st st-prob">PROBLEMA</span> há {{ Alarm::duration($a->seconds($now)) }}@else<span class="st ok">RESOLVIDO</span> em {{ $fmt($a->resolved_at, 'd/m/Y H:i:s') }} · durou {{ Alarm::duration($a->seconds()) }}@endif</dd>
            <dt>Reconhecido</dt><dd>@if ($a->isAcked())<span class="yes">Sim</span>, por {{ $a->acked_by_name }} em {{ $fmt($a->acked_at, 'd/m/Y H:i') }}@else<span class="no">Não</span>@endif</dd>
          </dl>
          <h3>Histórico</h3>
          <ul class="dlg-hist">
            <li class="sys"><time class="num">{{ $fmt($a->started_at, 'd/m H:i:s') }}</time><span>Alarme começou</span></li>
            @foreach ($a->notes as $n)
              <li @class(['act-'.$n->action])>
                <time class="num">{{ $fmt($n->ts, 'd/m H:i:s') }}</time>
                <span><b>{{ $n->user_name }}</b> {{ $n->actionName() }}@if ($n->message)<q>{{ $n->message }}</q>@endif</span>
              </li>
            @endforeach
            @if (! $a->isOpen())<li class="sys ok"><time class="num">{{ $fmt($a->resolved_at, 'd/m H:i:s') }}</time><span>Voltou ao normal</span></li>@endif
          </ul>
          @if ($canAck)
            <form method="post" action="{{ route('alarms.update', $a) }}" class="dlg-form">
              @csrf
              <input type="hidden" name="acao" value="comentar">
              <label class="field"><span>Mensagem</span>
                <textarea name="mensagem" rows="3" maxlength="1000" placeholder="Ex.: técnico a caminho do POP, operadora abriu chamado 12345"></textarea>
              </label>
              @if ($a->isAcked())
                <label class="al-check"><input type="checkbox" name="acao" value="desfazer"> Desfazer o reconhecimento</label>
              @else
                <label class="al-check strong"><input type="checkbox" name="acao" value="reconhecer"> Reconhecer este alarme <small>(a equipe sabe e está cuidando)</small></label>
              @endif
              <div class="dlg-btns">
                <button type="button" class="btn sec" data-close>Cancelar</button>
                <button type="submit" class="btn">Salvar</button>
              </div>
            </form>
          @else
            <div class="dlg-btns"><button type="button" class="btn sec" data-close>Fechar</button></div>
          @endif
        </template>
      @empty
        <tr><td colspan="7" class="al-empty">
          @if ($status === 'ativos' && ! $device && ! $level && ! $pending)
            <svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg><b>Nenhum alarme ativo.</b> Tudo funcionando.
          @else
            Nenhum alarme com esses filtros.
          @endif
        </td></tr>
      @endforelse
      </tbody>
    </table>
  </div>
</main>

<dialog id="alDlg" class="al-dlg"><div id="alDlgBody"></div></dialog>
<script src="/noc/alarms.js?v={{ filemtime(public_path('noc/alarms.js')) }}"></script>
</body>
</html>
