@extends('admin.layout')
@section('title', 'Equipamentos')
@section('content')
<h1>Equipamentos monitorados <span class="right">
  <a class="btn sec" href="{{ route('admin.devices.create', ['tipo' => 'host']) }}">+ Novo host (ping, SNMP, TCP, HTTP)</a>
  <a class="btn" href="{{ route('admin.devices.create') }}">+ Novo equipamento</a></span></h1>
<p class="lead">Mudanças aqui valem no próximo ciclo de coleta, sem reiniciar nada. As senhas ficam criptografadas no banco.</p>

<div class="panel">
  <table>
    <thead><tr><th>Nome</th><th>Tipo</th><th>Endereço</th><th>Usuário</th><th>Coleta</th><th></th></tr></thead>
    <tbody>
    @forelse ($devices as $d)
      <tr>
        <td><b>{{ $d->name }}</b>
          @if ($d->type === 'mikrotik')<div class="muted" style="font-size:12px">link: {{ $d->opt('wan_interface') }} · {{ (float) $d->opt('wan_capacity_mbps') }} Mbps</div>
          @elseif ($d->type === 'hioso')<div class="muted" style="font-size:12px">PONs: {{ $d->opt('pons') ?: '1,2,3,4' }}</div>
          @elseif ($d->type === 'host')<div class="muted" style="font-size:12px">{{ $d->checks->count() }} {{ $d->checks->count() === 1 ? 'verificação' : 'verificações' }}: {{ $d->checks->map(fn ($c) => $c->name)->implode(', ') ?: 'nenhuma' }}</div>@endif
        </td>
        <td>{{ $d->typeName() }}</td>
        <td class="num">{{ $d->host }}@if ($d->port):{{ $d->port }}@endif</td>
        <td>{{ $d->type === 'host' ? '—' : ($d->username ?: '—') }}</td>
        <td>
          @if (! $d->active)<span class="st off">Desativado</span>
          @elseif ($d->last_error)<span class="st bad">Com erro</span>
          @elseif ($d->last_age !== null && $d->last_age < 300)<span class="st ok">Coletando</span>
          @else<span class="st off">Aguardando</span>@endif
          @if ($d->active && $d->last_error)<div class="err" style="color:#ff9c9d;font-size:12px;white-space:normal;max-width:300px">{{ $d->last_error }}</div>@endif
        </td>
        <td>
          <div class="actions">
            <button class="btn sec sm" type="button" data-test="{{ route('admin.devices.test', $d) }}" data-name="{{ $d->name }}">Testar</button>
            <a class="btn sec sm" href="{{ route('admin.devices.edit', $d) }}">Editar</a>
            <form method="post" action="{{ route('admin.devices.destroy', $d) }}" data-confirm="Remover {{ $d->name }}? O histórico de gráficos dele também é apagado.">
              @csrf @method('DELETE')<button class="btn danger sm" type="submit">Remover</button>
            </form>
          </div>
        </td>
      </tr>
    @empty
      <tr><td colspan="6" class="empty">Nenhum equipamento cadastrado. Clique em "Novo equipamento".</td></tr>
    @endforelse
    </tbody>
  </table>
  @include('admin.devices.test')
</div>
@endsection
