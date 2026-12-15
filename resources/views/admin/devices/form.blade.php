@extends('admin.layout')
@section('title', $device->exists ? 'Editar equipamento' : 'Novo equipamento')
@section('content')
@php($o = fn ($k, $d = null) => old($k, $device->opt($k, $d)))
@php($cmd = config('noc.olt.commands'))
<h1>{{ $device->exists ? 'Editar '.$device->name : 'Novo equipamento' }}
  <span class="right"><a class="btn sec" href="{{ route('admin.devices.index') }}">Voltar</a></span></h1>

<form class="form" method="post" action="{{ $device->exists ? route('admin.devices.update', $device) : route('admin.devices.store') }}" autocomplete="off">
  @csrf
  @if ($device->exists) @method('PUT') @endif

  <section class="fs">
    <h2>Equipamento</h2>
    <div class="row">
      <div class="field"><label for="name">Nome</label>
        <input id="name" name="name" required maxlength="80" value="{{ old('name', $device->name) }}" placeholder="Ex.: RB Borda DW">
      </div>
      <div class="field"><label for="type">Tipo</label>
        <select id="type" name="type">
          @foreach (\App\Models\Device::TYPES as $k => $label)
            <option value="{{ $k }}" @selected(old('type', $device->type) === $k)>{{ $label }}</option>
          @endforeach
        </select>
      </div>
      <div class="field" style="align-self:end">
        <label class="check"><input type="checkbox" name="active" value="1" @checked(old('active', $device->active ?? true))> Monitorar este equipamento</label>
      </div>
    </div>
  </section>

  <section class="fs">
    <h2>Acesso <span class="hint">IP, porta e login que o sistema usa para ler o equipamento</span></h2>
    <div class="row">
      <div class="field"><label for="host">Endereço (IP ou host)</label>
        <input id="host" name="host" required value="{{ old('host', $device->host) }}" placeholder="Ex.: 192.168.88.1">
      </div>
      <div class="field"><label for="port">Porta</label>
        <input id="port" name="port" type="number" min="1" max="65535" required value="{{ old('port', $device->port) }}">
        <small id="portHint"></small>
      </div>
      <div class="field"><label for="username">Usuário</label>
        <input id="username" name="username" value="{{ old('username', $device->username) }}" autocomplete="off">
      </div>
      <div class="field"><label for="password">Senha</label>
        <input id="password" name="password" type="password" autocomplete="new-password" @if(! $device->exists) required @endif
          placeholder="{{ $device->exists ? 'Deixe em branco para manter a atual' : '' }}">
      </div>
      <div class="field" data-type="hioso"><label for="enable_password">Senha do enable <span class="hint">se for diferente</span></label>
        <input id="enable_password" name="enable_password" type="password" autocomplete="new-password"
          placeholder="{{ $device->exists ? 'Em branco = manter' : 'Opcional' }}">
      </div>
    </div>
  </section>

  <section class="fs" data-type="mikrotik">
    <h2>Link e portas da RB</h2>
    <div class="row">
      <div class="field"><label for="wan_interface">Interface do link (WAN)</label>
        <input id="wan_interface" name="wan_interface" value="{{ $o('wan_interface', 'ether1') }}" placeholder="ether2">
        <small>Nome exato na RB. Use "Testar" para ver as interfaces com mais tráfego.</small>
      </div>
      <div class="field"><label for="wan_capacity_mbps">Capacidade contratada (Mbps)</label>
        <input id="wan_capacity_mbps" name="wan_capacity_mbps" type="number" min="1" step="any" value="{{ $o('wan_capacity_mbps', 1000) }}">
      </div>
      <div class="field"><label for="olt_interface">Porta da RB ligada na OLT <span class="hint">opcional</span></label>
        <input id="olt_interface" name="olt_interface" value="{{ $o('olt_interface') }}" placeholder="Ex.: ether3">
        <small>Mostra o tráfego da OLT no painel.</small>
      </div>
      <div class="field"><label for="ppp_ignore">Logins PPPoE que não são clientes <span class="hint">opcional</span></label>
        <input id="ppp_ignore" name="ppp_ignore" value="{{ $o('ppp_ignore') }}" placeholder="Ex.: poplink">
        <small>Separados por vírgula. Ficam fora da contagem de clientes e dos relatórios.</small>
      </div>
    </div>
  </section>

  <section class="fs" data-type="hioso">
    <h2>OLT</h2>
    <div class="row">
      <div class="field"><label for="pons">PONs ativas</label>
        <input id="pons" name="pons" value="{{ $o('pons', '1,2,3,4') }}" placeholder="1,2,3,4">
      </div>
      <div class="field"><label for="poll_seconds">Ler as ONUs a cada (segundos)</label>
        <input id="poll_seconds" name="poll_seconds" type="number" min="30" max="3600" value="{{ $o('poll_seconds', 120) }}">
      </div>
      <div class="field"><label for="weak_dbm">Sinal fraco abaixo de (dBm)</label>
        <input id="weak_dbm" name="weak_dbm" type="number" step="0.5" min="-45" max="-5" value="{{ $o('weak_dbm', -27) }}">
      </div>
    </div>
    <details>
      <summary>Comandos da OLT (avançado)</summary>
      <div class="row" style="margin-top:12px">
        <div class="field"><label for="cmd_pre">Antes de coletar <span class="hint">separe com ;</span></label>
          <input id="cmd_pre" name="cmd_pre" value="{{ $o('cmd_pre') }}" placeholder="{{ implode(';', $cmd['pre']) }}"></div>
        <div class="field"><label for="cmd_onu_info">Lista de ONUs <span class="hint">{pon} = número da PON</span></label>
          <input id="cmd_onu_info" name="cmd_onu_info" value="{{ $o('cmd_onu_info') }}" placeholder="{{ $cmd['onu_info'] }}"></div>
        <div class="field"><label for="cmd_onu_optical">Sinal das ONUs</label>
          <input id="cmd_onu_optical" name="cmd_onu_optical" value="{{ $o('cmd_onu_optical') }}" placeholder="{{ $cmd['onu_optical'] }}"></div>
        <div class="field"><label for="cmd_olt_optical">Temperatura da OLT</label>
          <input id="cmd_olt_optical" name="cmd_olt_optical" value="{{ $o('cmd_olt_optical') }}" placeholder="{{ $cmd['olt_optical'] }}"></div>
      </div>
      <small class="muted">Em branco usa o padrão mostrado no campo.</small>
    </details>
  </section>

  <div class="actions" style="justify-content:flex-start">
    <button class="btn" type="submit">Salvar</button>
    @if ($device->exists)
      <button class="btn sec" type="button" data-test="{{ route('admin.devices.test', $device) }}" data-name="{{ $device->name }}">Testar conexão (com os dados salvos)</button>
    @endif
  </div>
</form>
@if ($device->exists)
  @include('admin.devices.test')
@endif

@push('scripts')
<script>
{
  const type = document.getElementById("type"), port = document.getElementById("port");
  const defaults = { mikrotik: 22, hioso: 23 };
  let touched = port.value !== "" && Number(port.value) !== defaults[type.value];
  port.addEventListener("input", () => (touched = true));
  function sync() {
    document.querySelectorAll("[data-type]").forEach((el) => (el.style.display = el.dataset.type === type.value ? "" : "none"));
    if (!touched || port.value === "") port.value = defaults[type.value];
    document.getElementById("portHint").textContent = type.value === "mikrotik" ? "Porta do SSH na RB (padrão 22)" : "Porta do Telnet na OLT (padrão 23)";
  }
  type.addEventListener("change", sync);
  sync();
}
</script>
@endpush
@endsection
