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
      <div class="field" data-type="mikrotik hioso host"><label for="port" id="portLabel">Porta</label>
        <input id="port" name="port" type="number" min="1" max="65535" value="{{ old('port', $device->port) }}">
        <small id="portHint"></small>
      </div>
      <div class="field" data-type="mikrotik hioso"><label for="username">Usuário</label>
        <input id="username" name="username" value="{{ old('username', $device->username) }}" autocomplete="off">
      </div>
      <div class="field" data-type="mikrotik hioso host"><label for="password" id="passLabel">Senha</label>
        <input id="password" name="password" type="password" autocomplete="new-password"
          placeholder="{{ $device->exists ? 'Deixe em branco para manter a atual' : '' }}">
      </div>
      <div class="field" data-type="hioso"><label for="enable_password">Senha do enable <span class="hint">se for diferente</span></label>
        <input id="enable_password" name="enable_password" type="password" autocomplete="new-password"
          placeholder="{{ $device->exists ? 'Em branco = manter' : 'Opcional' }}">
      </div>
    </div>
  </section>

  <section class="fs" data-type="mikrotik">
    <h2>Capacidade, OLT e PPPoE</h2>
    <div class="row">
      <div class="field"><label for="wan_capacity_mbps">Capacidade contratada (Mbps)</label>
        <input id="wan_capacity_mbps" name="wan_capacity_mbps" type="number" min="1" step="any" value="{{ $o('wan_capacity_mbps', 1000) }}">
      </div>
      <div class="field"><label for="olt_interface">Portas da RB ligadas na OLT <span class="hint">opcional</span></label>
        <input id="olt_interface" name="olt_interface" value="{{ $o('olt_interface') }}" placeholder="Ex.: PON1=ether6, PON2=ether4">
        <small>Uma por PON, separadas por vírgula. O painel soma todas (como uma LAG) e mostra cada uma.</small>
      </div>
      <div class="field"><label for="olt_ping_ip">IP de gerência da OLT <span class="hint">opcional</span></label>
        <input id="olt_ping_ip" name="olt_ping_ip" value="{{ $o('olt_ping_ip') }}" placeholder="Ex.: 192.168.0.88">
        <small>A própria RB pinga a OLT: mostra a latência até a OLT no painel e alarma se ela parar de responder.</small>
      </div>
      <div class="field"><label for="ppp_ignore">Logins PPPoE que não são clientes <span class="hint">opcional</span></label>
        <input id="ppp_ignore" name="ppp_ignore" value="{{ $o('ppp_ignore') }}" placeholder="Ex.: poplink">
        <small>Separados por vírgula. Ficam fora da contagem de clientes e dos relatórios.</small>
      </div>
    </div>
  </section>

  <section class="fs" data-type="mikrotik">
    <h2>Ping feito pela RB <span class="hint">a própria RB pinga os destinos a cada coleta e o painel alarma perda de pacotes</span></h2>
    <div class="row">
      <div class="field"><label for="ping_targets">Destinos do ping <span class="hint">até {{ \App\Models\Device::PING_MAX }}, opcional</span></label>
        <input id="ping_targets" name="ping_targets" value="{{ $o('ping_targets') }}" placeholder="Ex.: Google=google.com, YouTube=youtube.com">
        <small>Nome=endereço, separados por vírgula (o nome é opcional). O usuário da RB precisa da permissão "test".
          <button type="button" class="linkbtn" onclick="document.getElementById('ping_targets').value='{{ \App\Models\Device::PING_SUGESTAO }}'">Usar os sites principais</button></small>
      </div>
      <div class="field"><label for="ping_count">Pings por coleta</label>
        <input id="ping_count" name="ping_count" type="number" min="3" max="20" value="{{ $o('ping_count', 10) }}">
        <small>Por destino. Com muitos destinos o sistema reduz sozinho (até 40 pings por coleta no total).</small>
      </div>
      <div class="field"><label for="ping_loss_pct">Alarmar perda a partir de (%)</label>
        <input id="ping_loss_pct" name="ping_loss_pct" type="number" min="1" max="100" step="any" value="{{ $o('ping_loss_pct', 20) }}">
        <small>Precisa acontecer em 2 coletas seguidas.</small>
      </div>
      <div class="field"><label for="ping_max_ms">Alarmar latência acima de (ms) <span class="hint">opcional</span></label>
        <input id="ping_max_ms" name="ping_max_ms" type="number" min="1" step="any" value="{{ $o('ping_max_ms') }}" placeholder="Ex.: 80">
      </div>
    </div>
  </section>

  @php($rbIfaces = $device->exists ? (\App\Services\Noc\Store::getState($device->key('rb'))[1]['interfaces'] ?? []) : [])
  <section class="fs" data-type="mikrotik">
    <h2>Links <span class="hint">o principal e os extras (backup, LAN, SFP...) · cada um ganha um gráfico · até {{ \App\Models\Device::LINK_MAX }} extras</span></h2>
    <div class="pair main" id="mainlink">
      <button type="button" class="icobtn"></button>
      <input name="wan_name" id="wan_name" value="{{ $o('wan_name') }}" placeholder="Nome (ex.: Link principal)" maxlength="40">
      <input name="wan_interface" id="wan_interface" value="{{ $o('wan_interface', 'ether1') }}" placeholder="Interface na RB (ex.: ether1)" list="rbIfaces" maxlength="60">
      <input class="lp" name="wan_ping" id="wan_ping" value="{{ $o('wan_ping') }}" placeholder="Ping por este link (opcional, ex.: 8.8.8.8)" maxlength="120">
      <input class="lt" name="wan_tag" id="wan_tag" value="{{ $o('wan_tag') }}" placeholder="PRINCIPAL" maxlength="20" title="Etiqueta no painel (ex.: PRINCIPAL, BACKUP 1, DEDICADO)">
    </div>
    <input type="hidden" name="extra_links" id="extra_links" value="{{ old('extra_links', $o('extra_links')) }}">
    <input type="hidden" name="link_ping" id="link_ping" value="{{ old('link_ping', json_encode($device->opt('link_ping') ?: new \stdClass)) }}">
    <input type="hidden" name="link_tags" id="link_tags" value="{{ old('link_tags', json_encode($device->opt('link_tags') ?: new \stdClass)) }}">
    <div class="pairs" data-kind="l" data-pairs="extra_links" data-a="Nome (ex.: Link BKP)" data-b="Interface na RB (ex.: sfp1)" data-list="rbIfaces" data-max="{{ \App\Models\Device::LINK_MAX }}"></div>
    <button type="button" class="btn sec sm" data-pair-add="extra_links">+ Adicionar link</button>
    <small class="pairs-help">A primeira linha é o link principal (o que vai para os cartões do topo e para os relatórios). Qualquer link pode ser PPPoE: o PPPoE client da RB (ex.: pppoe-out1) mostra também o status, o tempo conectado e o IP; um cliente do PPPoE server entra como &lt;pppoe-login&gt; e fica DOWN quando a sessão cai. Use "Testar" para ver as interfaces com mais tráfego. No gráfico de cada link extra, entrada = o que chega pela interface e saída = o que sai. Alarma ("Link extra caiu") assim que a interface fica sem link. O último campo é a etiqueta que aparece no painel antes do nome (vazio = PRINCIPAL no primeiro e BACKUP 1, 2... nos outros); escreva o que quiser, por exemplo PRINCIPAL, BACKUP, DEDICADO. Com um destino no campo "Ping" (ex.: 8.8.8.8), a RB pinga saindo por esse link e alarma "Link sem ping" quando ele está UP mas não passa tráfego.</small>
  </section>

  <section class="fs" data-type="mikrotik">
    <h2>Equipamentos da rede <span class="hint">aparecem no painel no quadro "Equipamentos da rede", com alarme quando caem</span></h2>

    <input type="hidden" name="item_icons" id="item_icons" value="{{ old('item_icons', json_encode($device->opt('item_icons') ?: new \stdClass)) }}">
    <h3 class="sub-h">Portas da RB <span class="hint">status UP/DOWN e tráfego da porta · até {{ \App\Models\Device::PORT_MAX }}</span></h3>
    <input type="hidden" name="port_targets" id="port_targets" value="{{ old('port_targets', $o('port_targets')) }}">
    <div class="pairs" data-kind="p" data-pairs="port_targets" data-a="Nome (ex.: DVR)" data-b="Interface na RB (ex.: ether4)" data-list="rbIfaces" data-max="{{ \App\Models\Device::PORT_MAX }}"></div>
    <datalist id="rbIfaces">@foreach ($rbIfaces as $if)<option value="{{ $if }}">@endforeach</datalist>
    <button type="button" class="btn sec sm" data-pair-add="port_targets">+ Adicionar porta</button>
    <small class="pairs-help">Escreva a interface exatamente como na RB.@if ($rbIfaces) Ao clicar no campo aparecem as interfaces que a RB mostrou na última coleta.@endif Alarma assim que a porta fica sem link. O botão à esquerda escolhe o ícone que aparece antes do nome no painel.</small>

    <h3 class="sub-h">Equipamentos (ping) <span class="hint">a RB pinga cada IP: online/offline e ms · até {{ \App\Models\Device::EQUIP_MAX }}</span></h3>
    <input type="hidden" name="equip_targets" id="equip_targets" value="{{ old('equip_targets', $o('equip_targets')) }}">
    <div class="pairs" data-kind="e" data-pairs="equip_targets" data-a="Nome (ex.: Deco Sala)" data-b="IP interno (ex.: 10.11.12.3)" data-max="{{ \App\Models\Device::EQUIP_MAX }}"></div>
    <button type="button" class="btn sec sm" data-pair-add="equip_targets">+ Adicionar equipamento</button>
    <small class="pairs-help">Use o IP interno: quem pinga é a RB, então funciona mesmo sem acesso de fora. Alarma quando o equipamento não responde em 2 coletas seguidas.</small>
  </section>

  <section class="fs" data-type="mikrotik">
    <h2>Alarmes de PPPoE <span class="hint">queda em massa e mínimo de clientes online</span></h2>
    <div class="row">
      <div class="field"><label for="pppoe_drop_pct">Queda em massa: caiu pelo menos (%)</label>
        <input id="pppoe_drop_pct" name="pppoe_drop_pct" type="number" min="1" max="100" step="any" value="{{ $o('pppoe_drop_pct', config('noc.alerts.pppoe_drop_pct')) }}">
        <small>Comparado com o maior número de sessões dos últimos 3 minutos.</small>
      </div>
      <div class="field"><label for="pppoe_drop_min">… e pelo menos (clientes)</label>
        <input id="pppoe_drop_min" name="pppoe_drop_min" type="number" min="1" value="{{ $o('pppoe_drop_min', 5) }}">
        <small>Os dois limites precisam ser atingidos.</small>
      </div>
      <div class="field"><label for="pppoe_min">Alarmar se ficar abaixo de (clientes online) <span class="hint">opcional</span></label>
        <input id="pppoe_min" name="pppoe_min" type="number" min="1" value="{{ $o('pppoe_min') }}" placeholder="Ex.: 50">
      </div>
      <div class="field"><label for="pppoe_client_down_min">Alarmar cliente que cair por mais de (min)</label>
        <input id="pppoe_client_down_min" name="pppoe_client_down_min" type="number" min="0" max="1440" value="{{ $o('pppoe_client_down_min', 5) }}">
        <small>Um alarme por cliente PPPoE, que fecha quando ele volta. 0 = não alarmar cliente por cliente.</small>
      </div>
      <div class="field"><label for="pppoe_offline_days">Tirar da lista de offline depois de (dias)</label>
        <input id="pppoe_offline_days" name="pppoe_offline_days" type="number" min="1" max="365" value="{{ $o('pppoe_offline_days', 30) }}">
        <small>Cliente que não conecta há mais tempo que isso conta como cancelado.</small>
      </div>
    </div>
  </section>

  <section class="fs" data-type="mikrotik">
    <h2>Alarmes de consumo e CPU <span class="hint">avisa quando acontece e quando normaliza</span></h2>
    <div class="row">
      <div class="field"><label for="wan_drop_pct">Consumo do link caiu pelo menos (%)</label>
        <input id="wan_drop_pct" name="wan_drop_pct" type="number" min="0" max="100" step="any" value="{{ $o('wan_drop_pct', 60) }}">
        <small>Download comparado com a média dos últimos 15 minutos. 0 = não alarmar.</small>
      </div>
      <div class="field"><label for="wan_drop_min_mbps">… quando a média passava de (Mbps)</label>
        <input id="wan_drop_min_mbps" name="wan_drop_min_mbps" type="number" min="0" step="any" value="{{ $o('wan_drop_min_mbps', 20) }}">
        <small>Evita alarme de madrugada, com pouco tráfego.</small>
      </div>
      <div class="field"><label for="cpu_alert_pct">CPU da RB acima de (%)</label>
        <input id="cpu_alert_pct" name="cpu_alert_pct" type="number" min="0" max="100" step="any" value="{{ $o('cpu_alert_pct', 70) }}">
        <small>Por 3 coletas seguidas. 0 = não alarmar.</small>
      </div>
    </div>
  </section>

  @php($pn = $device->panel())
  <section class="fs" data-type="host">
    <h2>No painel <span class="hint">onde este host aparece, em que formato e se ele alarma</span></h2>
    <div class="row">
      <div class="field"><label for="panel_place">Onde aparece</label>
        <select id="panel_place" name="panel_place">
          @foreach (\App\Models\Device::PANEL_PLACES as $k => $label)<option value="{{ $k }}" @selected(old('panel_place', $pn['place']) === $k)>{{ $label }}</option>@endforeach
        </select>
        <small>Topo: junto dos cartões Link, Download, Upload... Quadro "Equipamentos da rede": vira um cartão "x/y OK" ao lado das portas e equipamentos da RB.</small>
      </div>
      <div class="field" data-panel-opt><label for="panel_format">Formato</label>
        <select id="panel_format" name="panel_format">
          @foreach (\App\Models\Device::PANEL_FORMATS as $k => $label)<option value="{{ $k }}" @selected(old('panel_format', $pn['format']) === $k)>{{ $label }}</option>@endforeach
        </select>
        <small>Gráfico usa a primeira verificação que tem valor: porta SNMP (entrada e saída, igual ao link), ping, TCP, HTTP (ms) ou valor SNMP.</small>
      </div>
      <div class="field" data-panel-opt data-size-opt><label for="panel_size">Tamanho</label>
        <select id="panel_size" name="panel_size">
          @foreach (\App\Models\Device::PANEL_SIZES as $k => $label)<option value="{{ $k }}" @selected((int) old('panel_size', $pn['size']) === $k)>{{ $label }}</option>@endforeach
        </select>
        <small>Quantos cartões de largura ele ocupa. No celular ocupa a linha toda.</small>
      </div>
      @php($slots = \App\Models\Device::panelSlots(\App\Models\Device::where('type', 'mikrotik')->where('active', true)->orderBy('id')->first()))
      <div class="field"><label for="panel_order">Posição</label>
        <select id="panel_order" name="panel_order" data-slots='@json($slots)' data-cur="{{ (int) old('panel_order', $pn['order']) }}"></select>
        <small>Em que ponto do lugar escolhido ele entra: antes, entre ou depois dos blocos que já existem.</small>
      </div>
      <div class="field"><label for="panel_icon">Ícone <span class="hint">opcional</span></label>
        <select id="panel_icon" name="panel_icon">
          <option value="">Sem ícone</option>
          @foreach (\App\Models\Device::ICONS as $k)<option value="{{ $k }}" @selected(old('panel_icon', $pn['icon']) === $k)>{{ ucfirst($k) }}</option>@endforeach
        </select>
      </div>
      <div class="field"><label>Alarmes</label>
        <input type="hidden" name="alarm" value="0">
        <label class="check"><input type="checkbox" name="alarm" value="1" @checked(old('alarm', $device->opt('alarm', true)))> Alarmar quando uma verificação falhar ou passar do limite</label>
        <small>Desligado: as falhas ficam só no registro de eventos (sem alarme, e-mail ou Telegram).</small>
      </div>
    </div>
  </section>

  <section class="fs" data-type="host">
    <h2>Verificações <span class="hint">o que o sistema confere neste host, cada uma no seu intervalo</span></h2>
    <div id="checks">
      @foreach (old('checks', $device->checks->map(fn ($c) => ['id' => $c->id, 'type' => $c->type, 'name' => $c->name, 'interval_s' => $c->interval_s, 'category' => $c->category, 'severity' => $c->severity, 'active' => $c->active] + ($c->params ?? []))->all()) as $i => $c)
        @include('admin.devices.check', ['i' => $i, 'c' => $c])
      @endforeach
    </div>
    <div class="add-check">
      <span class="muted">Adicionar:</span>
      @foreach (\App\Models\Check::TYPES as $k => [$label])
        <button class="btn sec sm" type="button" data-add="{{ $k }}">+ {{ $label }}</button>
      @endforeach
    </div>
    <template id="checkTpl">@include('admin.devices.check', ['i' => '__I__', 'c' => []])</template>
    <small class="muted" style="display:block;margin-top:10px">Uma verificação só gera alarme depois de falhar 2 vezes seguidas. O campo "Avisar como" define quem recebe o alarme em Notificações; use "Queda de link" para o que for link.</small>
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
  const defaults = { mikrotik: 22, hioso: 23, host: 161 };
  const hints = { mikrotik: "Porta do SSH na RB (padrão 22)", hioso: "Porta do Telnet na OLT (padrão 23)", host: "Só para as verificações SNMP (padrão 161)" };
  let touched = port.value !== "" && Number(port.value) !== defaults[type.value];
  port.addEventListener("input", () => (touched = true));
  function sync() {
    document.querySelectorAll("[data-type]").forEach((el) => (el.style.display = el.dataset.type.split(" ").includes(type.value) ? "" : "none"));
    if (!touched || port.value === "") port.value = defaults[type.value];
    document.getElementById("portHint").textContent = hints[type.value];
    document.getElementById("passLabel").textContent = type.value === "host" ? "Community SNMP (opcional)" : "Senha";
    document.getElementById("portLabel").textContent = type.value === "host" ? "Porta SNMP" : "Porta";
  }
  type.addEventListener("change", sync);
  sync();
  // "Não mostrar" e quadro de equipamentos não usam formato nem tamanho
  const place = document.getElementById("panel_place");
  const order = document.getElementById("panel_order");
  const syncPlace = () => {
    document.querySelectorAll("[data-panel-opt]").forEach((el) => (el.style.display = ["oculto", "equipamentos"].includes(place.value) ? "none" : ""));
    document.querySelectorAll("[data-size-opt]").forEach((el) => (el.style.display = ["oculto", "equipamentos", "links"].includes(place.value) ? "none" : ""));
    // posições do lugar escolhido (antes, entre ou depois dos blocos fixos)
    const slots = JSON.parse(order.dataset.slots)[place.value] || {};
    const first = !order.options.length, cur = Number(first ? order.dataset.cur : order.value);
    order.innerHTML = Object.entries(slots).map(([v, n]) => `<option value="${v}">${n}</option>`).join("");
    if (first && slots[cur] === undefined) order.insertAdjacentHTML("beforeend", `<option value="${cur}">Posição atual (${cur})</option>`);
    order.value = String(cur);
    if (order.value !== String(cur)) order.value = "95";
  };
  place?.addEventListener("change", syncPlace); if (place) syncPlace();

  // listas Nome=valor (portas e equipamentos) editadas linha a linha; o campo escondido guarda "Nome=valor, ..."
  // o ícone de cada linha vai em item_icons (JSON): "p:<interface>" / "e:<ip>" => código do ícone
  const iconsInput = document.getElementById("item_icons");
  let pop;
  const closePop = () => { pop?.remove(); pop = null; };
  document.addEventListener("click", (e) => { if (pop && !pop.contains(e.target) && !e.target.closest(".icobtn")) closePop(); });
  const saveIcons = () => {
    const map = {};
    document.querySelectorAll("[data-pairs] .pair, .pair.main").forEach((r) => {
      const v = r.querySelectorAll("input")[1].value.replace(/[,=]/g, " ").trim();
      const kind = r.classList.contains("main") ? "l" : r.closest("[data-pairs]").dataset.kind;
      if (v && r.dataset.icon) map[kind + ":" + v] = r.dataset.icon;
    });
    iconsInput.value = JSON.stringify(map);
  };
  let linkTags = {};
  try { linkTags = JSON.parse(document.getElementById("link_tags")?.value || "{}") || {}; } catch (e) { linkTags = {}; }
  let linkPing = {};
  try { linkPing = JSON.parse(document.getElementById("link_ping")?.value || "{}") || {}; } catch (e) { linkPing = {}; }
  let icons = {};
  try { icons = JSON.parse(iconsInput.value || "{}") || {}; } catch (e) { icons = {}; }
  const paintIcon = (r) => {
    const b = r.querySelector(".icobtn");
    b.innerHTML = r.dataset.icon ? nocIcon(r.dataset.icon) : '<span class="noico">+</span>';
    b.title = r.dataset.icon ? NOC_ICONS[r.dataset.icon][0] + " (trocar ícone)" : "Escolher ícone";
  };
  const openPop = (r) => {
    closePop();
    pop = document.createElement("div");
    pop.className = "icopop";
    pop.innerHTML = `<button type="button" data-i="" title="Sem ícone"><span class="noico">∅</span></button>` +
      Object.entries(NOC_ICONS).map(([k, v]) => `<button type="button" data-i="${k}" title="${v[0]}" class="${r.dataset.icon === k ? "on" : ""}">${nocIcon(k)}</button>`).join("");
    pop.addEventListener("click", (e) => {
      const b = e.target.closest("button[data-i]");
      if (!b) return;
      r.dataset.icon = b.dataset.i;
      paintIcon(r); saveIcons(); closePop();
    });
    r.querySelector(".icobtn").after(pop);
  };
  // link principal: mesma linha (ícone, nome, interface, ping) dos links extras, sem o botão de remover
  const mainRow = document.getElementById("mainlink");
  if (mainRow) {
    mainRow.dataset.icon = icons["l:" + mainRow.querySelectorAll("input")[1].value.trim()] || "";
    paintIcon(mainRow);
    mainRow.querySelector(".icobtn").addEventListener("click", () => (pop && pop.previousElementSibling === mainRow.querySelector(".icobtn") ? closePop() : openPop(mainRow)));
    mainRow.addEventListener("input", saveIcons);
  }
  document.querySelectorAll("[data-pairs]").forEach((box) => {
    const hidden = document.getElementById(box.dataset.pairs), max = Number(box.dataset.max || 30);
    const save = () => {
      hidden.value = [...box.querySelectorAll(".pair")].map((r) => {
        const [a, b] = [...r.querySelectorAll("input")].map((i) => i.value.replace(/[,=]/g, " ").trim());
        return b ? (a ? `${a}=${b}` : b) : "";
      }).filter(Boolean).join(", ");
      saveIcons();
      if (box.dataset.kind === "l") {
        const map = {};
        box.querySelectorAll(".pair").forEach((r) => {
          const [, b, c] = [...r.querySelectorAll("input")].map((i) => i.value.trim());
          if (b && c) map[b.replace(/[,=]/g, " ").trim()] = c;
        });
        document.getElementById("link_ping").value = JSON.stringify(map);
        const tags = {};
        box.querySelectorAll(".pair").forEach((r) => {
          const b = r.querySelectorAll("input")[1].value.replace(/[,=]/g, " ").trim(), t = r.querySelector(".lt").value.trim();
          if (b && t) tags[b] = t;
        });
        document.getElementById("link_tags").value = JSON.stringify(tags);
      }
    };
    const add = (a = "", b = "") => {
      if (box.children.length >= max) return;
      const r = document.createElement("div");
      r.className = "pair";
      r.dataset.icon = icons[box.dataset.kind + ":" + b] || "";
      r.innerHTML = `<button type="button" class="icobtn"></button><input placeholder="${box.dataset.a}" maxlength="40"><input placeholder="${box.dataset.b}" ${box.dataset.list ? `list="${box.dataset.list}"` : ""} maxlength="60">${box.dataset.kind === "l" ? `<input class="lp" placeholder="Ping por este link (opcional, ex.: 8.8.8.8)" maxlength="120"><input class="lt" placeholder="BACKUP ${box.children.length + 1}" maxlength="20" title="Etiqueta no painel">` : ""}<button type="button" class="btn danger sm" title="Remover">✕</button>`;
      if (box.dataset.kind === "l") { r.querySelector(".lp").value = linkPing[b] || ""; r.querySelector(".lt").value = linkTags[b] || ""; }
      const [ia, ib] = r.querySelectorAll("input");
      ia.value = a; ib.value = b;
      paintIcon(r);
      r.querySelector(".icobtn").addEventListener("click", () => (pop && pop.previousElementSibling === r.querySelector(".icobtn") ? closePop() : openPop(r)));
      r.addEventListener("input", save);
      r.querySelector(".btn.danger").addEventListener("click", () => { r.remove(); save(); });
      box.appendChild(r);
      return r;
    };
    (hidden.value || "").split(",").map((x) => x.trim()).filter(Boolean).forEach((x) => {
      const k = x.indexOf("=");
      k < 0 ? add(x, x) : add(x.slice(0, k).trim(), x.slice(k + 1).trim());
    });
    document.querySelector(`[data-pair-add="${box.dataset.pairs}"]`).addEventListener("click", () => add()?.querySelectorAll("input")[0].focus());
  });

  // verificações do host
  const box = document.getElementById("checks"), tpl = document.getElementById("checkTpl").innerHTML;
  let n = box.children.length + 1000;
  function wire(row) {
    const t = row.querySelector("[data-ctype]");
    const show = () => row.querySelectorAll("[data-for]").forEach((f) => (f.style.display = f.dataset.for.split(" ").includes(t.value) ? "" : "none"));
    t.addEventListener("change", show); show();
    row.querySelector("[data-remove]").addEventListener("click", () => row.remove());
  }
  box.querySelectorAll(".check-row").forEach(wire);
  document.querySelectorAll("[data-add]").forEach((b) => b.addEventListener("click", () => {
    const tmp = document.createElement("div");
    tmp.innerHTML = tpl.replaceAll("__I__", String(n++)).trim();
    const row = tmp.firstElementChild;
    const t = row.querySelector("[data-ctype]");
    t.value = b.dataset.add;
    row.querySelector("[data-interval]").value = row.querySelector(`option[value="${b.dataset.add}"]`).dataset.interval;
    row.querySelector("[data-cname]").value = b.textContent.replace("+ ", "").split(" (")[0];
    box.appendChild(row); wire(row);
  }));
}
</script>
@endpush
@endsection
