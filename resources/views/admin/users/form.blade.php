@extends('admin.layout')
@section('title', $user->exists ? 'Editar usuário' : 'Novo usuário')
@section('content')
<h1>{{ $user->exists ? 'Editar '.$user->name : 'Novo usuário' }}
  <span class="right"><a class="btn sec" href="{{ route('admin.users.index') }}">Voltar</a></span></h1>

<form class="form" method="post" action="{{ $user->exists ? route('admin.users.update', $user) : route('admin.users.store') }}" autocomplete="off">
  @csrf
  @if ($user->exists) @method('PUT') @endif
  <section class="fs">
    <h2>Dados</h2>
    <div class="row">
      <div class="field"><label for="name">Nome</label><input id="name" name="name" required value="{{ old('name', $user->name) }}"></div>
      <div class="field"><label for="email">E-mail (login)</label><input id="email" name="email" type="email" required value="{{ old('email', $user->email) }}"></div>
    </div>
  </section>
  <section class="fs">
    <h2>Senha <span class="hint">{{ $user->exists ? 'deixe em branco para manter a atual' : 'mínimo 8 caracteres' }}</span></h2>
    <div class="row">
      <div class="field"><label for="password">Senha</label><input id="password" name="password" type="password" autocomplete="new-password" @if(! $user->exists) required @endif></div>
      <div class="field"><label for="password_confirmation">Repita a senha</label><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password"></div>
    </div>
  </section>
  <section class="fs">
    <h2>Permissão</h2>
    <div class="roles">
      @foreach (\App\Models\User::ROLES as $k => $label)
        <label><input type="radio" name="role" value="{{ $k }}" @checked(old('role', $user->role) === $k)>
          <div><b>{{ $label }}</b><span>{{ \App\Models\User::ROLE_HELP[$k] }}</span></div></label>
      @endforeach
    </div>
    <label class="check" style="margin-top:14px"><input type="checkbox" name="active" value="1" @checked(old('active', $user->active ?? true))> Acesso liberado <span class="hint">desmarque para bloquear sem apagar</span></label>
  </section>
  <div class="actions" style="justify-content:flex-start"><button class="btn" type="submit">Salvar</button></div>
</form>
@endsection
