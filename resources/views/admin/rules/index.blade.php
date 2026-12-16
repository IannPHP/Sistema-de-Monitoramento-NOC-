@extends('admin.layout')
@section('title', 'Regras de alarme')
@section('content')
@php use App\Models\Alarm; use App\Models\AlarmRule; @endphp
<h1>Regras de alarme</h1>
<p class="lead">Escolha o que alarma e a classe de cada alarme. Desligado, o alerta não aparece na tela de Alarmes e não manda e-mail
  nem Telegram; ele só fica no registro de eventos do painel.</p>

<div class="lv-legend">
  @foreach (Alarm::LEVELS as $k => $v)
    <div class="lv-card lv-{{ $k }}"><span class="lv-tag">{{ $v }}</span><span>{{ Alarm::LEVEL_HELP[$k] }}</span></div>
  @endforeach
</div>

<form method="post" action="{{ route('admin.rules.update') }}">
  @csrf @method('PUT')
  <div class="panel">
    <table class="rules">
      <thead><tr><th>Alarme</th><th>Classe</th><th class="c">Alarmar</th></tr></thead>
      <tbody>
      @php $prev = null; @endphp
      @foreach (AlarmRule::RULES as $code => [$name, $where, $default, $help])
        @php $r = old("regras.$code", $rules[$code]); $lv = $r['level'] ?? $default; $on = (bool) ($r['active'] ?? false); @endphp
        @if ($where !== $prev)<tr class="grp"><td colspan="3">{{ $where }}</td></tr>@php $prev = $where; @endphp @endif
        <tr @class(['off' => ! $on])>
          <td><b>{{ $name }}</b><div class="muted">{{ $help }}</div></td>
          <td>
            <div class="lv-pick" role="radiogroup" aria-label="Classe de {{ $name }}">
              @foreach (Alarm::LEVELS as $k => $v)
                <label class="lv-{{ $k }}"><input type="radio" name="regras[{{ $code }}][level]" value="{{ $k }}" @checked($lv === $k)><span>{{ $v }}</span></label>
              @endforeach
            </div>
            @if ($lv !== $default)<div class="muted small">Padrão: {{ Alarm::LEVELS[$default] }}</div>@endif
          </td>
          <td class="c">
            <input type="hidden" name="regras[{{ $code }}][active]" value="0">
            <label class="switch" title="Alarmar"><input type="checkbox" name="regras[{{ $code }}][active]" value="1" @checked($on)
              onchange="this.closest('tr').classList.toggle('off', !this.checked)"><i></i></label>
          </td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </div>
  <div class="actions" style="justify-content:space-between;margin-top:14px">
    <button class="btn sec" type="submit" form="resetForm" onclick="return confirm('Voltar todas as regras para o padrão?')">Voltar ao padrão</button>
    <button class="btn" type="submit">Salvar regras</button>
  </div>
</form>
<form id="resetForm" method="post" action="{{ route('admin.rules.reset') }}">@csrf</form>

<h2 style="margin-top:28px">Verificações de host com classe própria</h2>
<p class="lead">No cadastro de um host, cada verificação pode ter a sua classe ou não alarmar. Elas não seguem as regras acima.</p>
@if ($custom->isEmpty())
  <p class="muted">Nenhuma verificação com classe própria.</p>
@else
  <div class="panel"><table class="tbl">
    <thead><tr><th>Host</th><th>Verificação</th><th>Classe</th><th></th></tr></thead>
    <tbody>
    @foreach ($custom as $c)
      <tr>
        <td>{{ $c->device?->name }}</td>
        <td>{{ $c->name }} <span class="muted">· {{ $c->typeName() }}</span></td>
        <td>@if ($c->severity === 'off')<span class="muted">Não alarma</span>@else<span class="lv-tag lv-{{ $c->severity }}">{{ Alarm::LEVELS[$c->severity] ?? $c->severity }}</span>@endif</td>
        <td class="actions">@if ($c->device)<a class="btn sec sm" href="{{ route('admin.devices.edit', $c->device) }}">Editar host</a>@endif</td>
      </tr>
    @endforeach
    </tbody>
  </table></div>
@endif
@endsection
