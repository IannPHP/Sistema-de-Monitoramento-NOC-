@php
  use App\Services\Noc\Report as R;
  $q = array_filter(['rb' => $device?->id, 'periodo' => $periodo, 'de' => $periodo === 'personalizado' ? $de : null, 'ate' => $periodo === 'personalizado' ? $ate : null]);
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Relatório de consumo · {{ config('noc.client_name') }} · {{ $label }}</title>
@include('partials.meta')
<link rel="stylesheet" href="/noc/report.css?v={{ filemtime(public_path('noc/report.css')) }}">
</head>
<body>
@include('partials.menu')

<form class="toolbar" method="get" action="{{ route('reports') }}">
  <b class="tb-title">Relatórios</b>
  @if ($devices->count() > 1)
    <label>RB
      <select name="rb">@foreach ($devices as $d)<option value="{{ $d->id }}" @selected($device && $d->id === $device->id)>{{ $d->name }}</option>@endforeach</select>
    </label>
  @elseif ($device)
    <input type="hidden" name="rb" value="{{ $device->id }}">
  @endif
  <label>Período
    <select name="periodo" id="periodo">@foreach (R::PERIODS as $k => $v)<option value="{{ $k }}" @selected($k === $periodo)>{{ $v }}</option>@endforeach</select>
  </label>
  <span class="dates" id="dates" @if ($periodo !== 'personalizado') hidden @endif>
    <label>De <input type="date" name="de" value="{{ $de }}"></label>
    <label>Até <input type="date" name="ate" value="{{ $ate }}"></label>
  </span>
  <button type="submit" class="tb-btn">Gerar</button>
  <span class="grow"></span>
  @if ($device)
    <a class="tb-btn sec" href="{{ route('reports.csv', ['tipo' => 'link'] + $q) }}">Planilha do link</a>
    <a class="tb-btn sec" href="{{ route('reports.csv', ['tipo' => 'clientes'] + $q) }}">Planilha dos clientes</a>
    <button type="button" class="tb-btn" onclick="window.print()">Imprimir / PDF</button>
  @endif
</form>

<article class="paper">
  <header class="rep-head">
    <img class="cx" src="/noc/brand/codexbox-branco.png" alt="CODEXBOX">
    <div class="rep-title">
      <span class="kicker">Relatório de consumo</span>
      <h1>{{ config('noc.client_name') }}</h1>
      <span class="period">{{ $label }}</span>
    </div>
    @if (config('noc.client_logo'))<img class="dw" src="/{{ ltrim(config('noc.client_logo'), '/') }}" alt="{{ config('noc.client_name') }}">@endif
  </header>

  @if (! $device)
    <section class="empty">
      <h2>Nenhuma RB cadastrada</h2>
      <p>Cadastre a RB na Administração para o sistema começar a somar o consumo do link e dos clientes.</p>
    </section>
  @else
  <div class="meta">
    <span>Equipamento: <b>{{ $device->name }}</b> · link <b>{{ $link['interface'] }}</b> · contratado {{ R::bps($link['capacity_bps']) }}</span>
    <span>Período: {{ R::date($de) }} a {{ R::date($ate) }}</span>
    <span>Gerado em {{ $generated->format('d/m/Y H:i') }}</span>
  </div>

  <section>
    <h2>Resumo</h2>
    <div class="kpis">
      <div class="kpi">
        <span class="k">Consumo total do link</span>
        <span class="v">{{ R::bytes($link['total']) }}</span>
        <span class="s"><i class="sw down"></i>Download {{ R::bytes($link['down']) }} · <i class="sw up"></i>Upload {{ R::bytes($link['up']) }}</span>
      </div>
      <div class="kpi">
        <span class="k">Média de download</span>
        <span class="v">{{ R::bps($link['avg_down_bps']) }}</span>
        <span class="s">Upload médio {{ R::bps($link['avg_up_bps']) }}</span>
      </div>
      <div class="kpi">
        <span class="k">Pico de download</span>
        <span class="v">{{ R::bps($link['peak_down_bps']) }}</span>
        <span class="s">
          @if ($link['peak_down_ts']){{ \Illuminate\Support\Carbon::createFromTimestamp($link['peak_down_ts'], config('noc.timezone'))->format('d/m H:i') }}@if ($link['capacity_bps']) · {{ R::num(100 * $link['peak_down_bps'] / $link['capacity_bps'], 0) }}% do contratado @endif
          @else sem medições no período @endif
        </span>
      </div>
      <div class="kpi">
        <span class="k">Clientes PPPoE com consumo</span>
        <span class="v">{{ $clients['count'] }}</span>
        <span class="s">@if ($link['pppoe_max'] !== null)Máximo online ao mesmo tempo: {{ $link['pppoe_max'] }}@else —@endif</span>
      </div>
    </div>
    <p class="note">
      Tempo monitorado no período: <b>{{ R::num($link['coverage_pct'], 0) }}%</b>.
      @if ($link['coverage_pct'] < 95) O consumo de quando o coletor estava parado ou sem resposta da RB não entra no relatório. @endif
    </p>
  </section>

  <section class="avoid-break">
    <h2>Consumo diário do link</h2>
    <div class="legend"><span><i class="sw down"></i>Download</span><span><i class="sw up"></i>Upload</span></div>
    <svg class="chart" viewBox="0 0 {{ $chart['w'] }} {{ $chart['h'] }}" role="img" aria-label="Consumo do link por dia">
      @foreach ($chart['ticks'] as $t)
        <line class="grid" x1="{{ $chart['left'] }}" x2="{{ $chart['right'] }}" y1="{{ $t['y'] }}" y2="{{ $t['y'] }}"/>
        <text class="ax" x="{{ $chart['left'] - 8 }}" y="{{ $t['y'] + 4 }}" text-anchor="end">{{ $t['label'] }}</text>
      @endforeach
      @foreach ($chart['bars'] as $b)
        <g class="bar">
          <title>{{ $b['title'] }}</title>
          <rect class="hit" x="{{ $b['hit']['x'] }}" y="0" width="{{ $b['hit']['w'] }}" height="{{ $chart['base'] }}"/>
          @if ($b['down'])<path class="down" d="{{ $b['down'] }}"/>@endif
          @if ($b['up'])<path class="up" d="{{ $b['up'] }}"/>@endif
          @if ($b['label'])<text class="ax" x="{{ $b['cx'] }}" y="{{ $chart['h'] - 8 }}" text-anchor="middle">{{ $b['label'] }}</text>@endif
        </g>
      @endforeach
      <line class="base" x1="{{ $chart['left'] }}" x2="{{ $chart['right'] }}" y1="{{ $chart['base'] }}" y2="{{ $chart['base'] }}"/>
    </svg>

    <table class="tbl">
      <thead><tr><th>Dia</th><th class="r">Download</th><th class="r">Upload</th><th class="r">Total</th><th class="r">Tempo monitorado</th></tr></thead>
      <tbody>
        @foreach (array_reverse($link['days']) as $d)
          <tr @class(['zero' => $d['down'] + $d['up'] === 0])>
            <td>{{ R::date($d['day']) }}</td>
            <td class="r num">{{ R::bytes($d['down']) }}</td>
            <td class="r num">{{ R::bytes($d['up']) }}</td>
            <td class="r num"><b>{{ R::bytes($d['down'] + $d['up']) }}</b></td>
            <td class="r num">{{ $d['seconds'] ? R::duration($d['seconds']) : '—' }}</td>
          </tr>
        @endforeach
      </tbody>
      <tfoot><tr><td>Total</td><td class="r num">{{ R::bytes($link['down']) }}</td><td class="r num">{{ R::bytes($link['up']) }}</td><td class="r num">{{ R::bytes($link['total']) }}</td><td></td></tr></tfoot>
    </table>
  </section>

  <section class="clients-sec">
    <h2>Consumo por cliente</h2>
    @if (! $clients['count'])
      <p class="muted">Nenhum consumo de cliente PPPoE registrado neste período.</p>
    @else
      <p class="note">{{ $clients['count'] }} clientes · Download {{ R::bytes($clients['down']) }} · Upload {{ R::bytes($clients['up']) }} · do maior para o menor consumo.</p>
      <table class="tbl clients">
        <thead><tr><th class="r">#</th><th>Cliente (PPPoE)</th><th class="r">Download</th><th class="r">Upload</th><th class="r">Total</th><th>% do total</th><th class="r">Dias com uso</th><th class="r">Tempo online</th></tr></thead>
        <tbody>
          @php $maxShare = max(1e-9, $clients['list'][0]['share'] ?? 0); @endphp
          @foreach ($clients['list'] as $i => $c)
            <tr>
              <td class="r num muted">{{ $i + 1 }}</td>
              <td>{{ $c['name'] }}</td>
              <td class="r num">{{ R::bytes($c['down']) }}</td>
              <td class="r num">{{ R::bytes($c['up']) }}</td>
              <td class="r num"><b>{{ R::bytes($c['total']) }}</b></td>
              <td class="share"><span class="meter"><span style="width: {{ max(2, round(100 * $c['share'] / $maxShare, 1)) }}%"></span></span><span class="num">{{ R::num($c['share'], 1) }}%</span></td>
              <td class="r num">{{ $c['days'] }}</td>
              <td class="r num">{{ $c['seconds'] ? R::duration($c['seconds']) : '—' }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    @endif
  </section>
  @endif

  <footer class="rep-foot">
    <img src="/noc/brand/icone-branco.png" alt="">
    <span>Relatório gerado pelo Painel NOC da <b>CODEXBOX</b> para a {{ config('noc.client_name') }}. Consumo medido nas interfaces da RB: porta do link e uma interface por cliente PPPoE. 1 GB = 1.000.000.000 bytes.</span>
  </footer>
</article>

<script>
  document.getElementById("periodo").addEventListener("change", (e) => {
    const custom = e.target.value === "personalizado";
    document.getElementById("dates").hidden = !custom;
    if (!custom) e.target.form.submit();
  });
</script>
</body>
</html>
