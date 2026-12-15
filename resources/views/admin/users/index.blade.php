@extends('admin.layout')
@section('title', 'Usuários')
@section('content')
<h1>Usuários e permissões <span class="right"><a class="btn" href="{{ route('admin.users.create') }}">+ Novo usuário</a></span></h1>
<p class="lead">
  @foreach (\App\Models\User::ROLES as $k => $label)<b>{{ $label }}</b>: {{ \App\Models\User::ROLE_HELP[$k] }}.@if (! $loop->last) &nbsp; @endif @endforeach
</p>
<div class="panel">
  <table>
    <thead><tr><th>Nome</th><th>E-mail</th><th>Permissão</th><th>Situação</th><th></th></tr></thead>
    <tbody>
    @foreach ($users as $u)
      <tr>
        <td><b>{{ $u->name }}</b> @if ($u->is(auth()->user()))<span class="muted">(você)</span>@endif</td>
        <td>{{ $u->email }}</td>
        <td><span class="pill role-{{ $u->role }}">{{ $u->roleName() }}</span></td>
        <td>@if ($u->active)<span class="st ok">Ativo</span>@else<span class="st off">Bloqueado</span>@endif</td>
        <td>
          <div class="actions">
            <a class="btn sec sm" href="{{ route('admin.users.edit', $u) }}">Editar</a>
            @unless ($u->is(auth()->user()))
              <form method="post" action="{{ route('admin.users.destroy', $u) }}" data-confirm="Apagar o login {{ $u->email }}?">
                @csrf @method('DELETE')<button class="btn danger sm" type="submit">Apagar</button>
              </form>
            @endunless
          </div>
        </td>
      </tr>
    @endforeach
    </tbody>
  </table>
</div>
@push('scripts')
<script>
document.querySelectorAll("form[data-confirm]").forEach((f) => f.addEventListener("submit", (e) => { if (!window.confirm(f.dataset.confirm)) e.preventDefault(); }));
</script>
@endpush
@endsection
