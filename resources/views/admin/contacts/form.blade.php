@extends('admin.layout')
@section('title', $contact->exists ? 'Editar notificação' : 'Nova pessoa')
@section('content')
<h1>{{ $contact->exists ? 'Editar '.$contact->name : 'Nova pessoa nas notificações' }}
  <span class="right"><a class="btn sec" href="{{ route('admin.contacts.index') }}">Voltar</a></span></h1>

<form class="form" method="post" action="{{ $contact->exists ? route('admin.contacts.update', $contact) : route('admin.contacts.store') }}" autocomplete="off">
  @csrf
  @if ($contact->exists) @method('PUT') @endif
  <section class="fs">
    <h2>Contato</h2>
    <div class="row">
      <div class="field"><label for="name">Nome</label><input id="name" name="name" required value="{{ old('name', $contact->name) }}"></div>
      <div class="field"><label for="email">E-mail</label><input id="email" name="email" type="email" value="{{ old('email', $contact->email) }}" placeholder="nome@empresa.com"></div>
      <div class="field"><label for="phone">Telefone <span class="hint">opcional</span></label><input id="phone" name="phone" value="{{ old('phone', $contact->phone) }}" placeholder="11 91234-5678">
        <small>Recebe no WhatsApp se "WhatsApp no privado" estiver ligado em Notificações.</small></div>
    </div>
  </section>
  <section class="fs">
    <h2>Quais avisos recebe</h2>
    @php $sel = old('events', $contact->events ?? []); @endphp
    <div class="checks">
      @foreach (\App\Models\Contact::EVENTS as $k => $label)
        <label class="check"><input type="checkbox" name="events[]" value="{{ $k }}" @checked(in_array($k, $sel, true))> {{ $label }}</label>
      @endforeach
    </div>
    <p class="muted" style="font-size:12px;margin:10px 0 0">A pessoa recebe um e-mail quando a ocorrência começa e outro quando volta ao normal.</p>
    <label class="check" style="margin-top:14px"><input type="checkbox" name="active" value="1" @checked(old('active', $contact->active ?? true))> Ativo <span class="hint">desmarque para pausar os avisos sem apagar</span></label>
  </section>
  <div class="actions" style="justify-content:flex-start"><button class="btn" type="submit">Salvar</button></div>
</form>
@endsection
