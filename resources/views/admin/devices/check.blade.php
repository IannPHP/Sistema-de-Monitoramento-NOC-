@php
  $v = fn ($k, $d = '') => $c[$k] ?? $d;
  $type = $v('type', 'ping');
  $err = fn ($k) => $errors->first("checks.$i.$k");
@endphp
<div class="check-row">
  @if ($v('id'))<input type="hidden" name="checks[{{ $i }}][id]" value="{{ $v('id') }}">@endif
  <div class="row">
    <div class="field"><label>Tipo</label>
      <select name="checks[{{ $i }}][type]" data-ctype>
        @foreach (\App\Models\Check::TYPES as $k => [$label, $interval])
          <option value="{{ $k }}" data-interval="{{ $interval }}" @selected($type === $k)>{{ $label }}</option>
        @endforeach
      </select>
    </div>
    <div class="field"><label>Nome</label><input name="checks[{{ $i }}][name]" value="{{ $v('name') }}" maxlength="80" data-cname placeholder="Ex.: Ping do roteador"></div>
    <div class="field small"><label>A cada (s)</label><input name="checks[{{ $i }}][interval_s]" type="number" min="10" max="86400" value="{{ $v('interval_s', 60) }}" data-interval></div>
    <div class="field"><label>Classe do alarme</label>
      <select name="checks[{{ $i }}][severity]">
        <option value="" @selected(! $v('severity'))>Padrão das regras</option>
        @foreach (\App\Models\Alarm::LEVELS as $k => $label)<option value="{{ $k }}" @selected($v('severity') === $k)>{{ $label }}</option>@endforeach
        <option value="off" @selected($v('severity') === 'off')>Não alarmar</option>
      </select>
    </div>
    <div class="field"><label>Avisar como</label>
      <select name="checks[{{ $i }}][category]">
        @foreach (array_diff_key(\App\Models\Contact::EVENTS, ['pppoe_cliente' => 1]) as $k => $label)
          <option value="{{ $k }}" @selected($v('category', 'equipamento') === $k)>{{ \App\Mail\AlarmeMail::TITLES[$k] }}</option>
        @endforeach
      </select>
    </div>
  </div>
  <div class="row">
    <div class="field" data-for="tcp"><label>Porta TCP</label><input name="checks[{{ $i }}][port]" type="number" min="1" max="65535" value="{{ $v('port') }}" placeholder="Ex.: 22, 80, 8291"></div>
    <div class="field wide" data-for="http"><label>Endereço (URL)</label><input name="checks[{{ $i }}][url]" value="{{ $v('url') }}" placeholder="Em branco = http://IP-do-host/"></div>
    <div class="field" data-for="http"><label>Texto que a página deve ter <span class="hint">opcional</span></label><input name="checks[{{ $i }}][keyword]" value="{{ $v('keyword') }}"></div>
    <div class="field" data-for="snmp_port"><label>Interface</label><input name="checks[{{ $i }}][interface]" value="{{ $v('interface') }}" placeholder="Ex.: ether5, sfp1, Gi0/1"></div>
    <div class="field" data-for="snmp_port"><label>Capacidade (Mbps) <span class="hint">opcional</span></label><input name="checks[{{ $i }}][capacity_mbps]" type="number" step="any" min="0.1" value="{{ $v('capacity_mbps') }}" placeholder="velocidade da porta"></div>
    <div class="field" data-for="snmp_port"><label>Avisar acima de (% de uso)</label><input name="checks[{{ $i }}][max_pct]" type="number" min="1" max="100" value="{{ $v('max_pct') }}" placeholder="opcional"></div>
    <div class="field wide" data-for="snmp_oid"><label>OID</label><input name="checks[{{ $i }}][oid]" value="{{ $v('oid') }}" placeholder="Ex.: 1.3.6.1.4.1.14988.1.1.3.10.0"></div>
    <div class="field small" data-for="snmp_oid"><label>Unidade</label><input name="checks[{{ $i }}][unit]" value="{{ $v('unit') }}" maxlength="12" placeholder="°C, V, %"></div>
    <div class="field small" data-for="snmp_oid"><label>Multiplicar por</label><input name="checks[{{ $i }}][multiplier]" type="number" step="any" value="{{ $v('multiplier') }}" placeholder="1 (ex.: 0.1)"></div>
    <div class="field small" data-for="snmp_oid"><label>Mínimo</label><input name="checks[{{ $i }}][min]" type="number" step="any" value="{{ $v('min') }}" placeholder="opcional"></div>
    <div class="field small" data-for="snmp_oid"><label>Máximo</label><input name="checks[{{ $i }}][max]" type="number" step="any" value="{{ $v('max') }}" placeholder="opcional"></div>
    <div class="field small" data-for="ping tcp http"><label>Avisar acima de (ms)</label><input name="checks[{{ $i }}][max_ms]" type="number" min="0" step="any" value="{{ $v('max_ms') }}" placeholder="opcional"></div>
    <div class="field small" data-for="ping"><label>Avisar acima de (% perda)</label><input name="checks[{{ $i }}][max_loss]" type="number" min="0" max="100" value="{{ $v('max_loss') }}" placeholder="opcional"></div>
    <div class="field" data-for="http" style="align-self:end"><label class="check"><input type="checkbox" name="checks[{{ $i }}][insecure]" value="1" @checked($v('insecure'))> Aceitar certificado inválido</label></div>
  </div>
  @foreach (['port', 'interface', 'oid', 'url'] as $f)@if ($err($f))<div class="check-err">{{ $err($f) }}</div>@endif @endforeach
  <div class="check-foot">
    <label class="check"><input type="checkbox" name="checks[{{ $i }}][active]" value="1" @checked($v('active', true))> Ativa</label>
    <button class="btn danger sm" type="button" data-remove>Remover verificação</button>
  </div>
</div>
