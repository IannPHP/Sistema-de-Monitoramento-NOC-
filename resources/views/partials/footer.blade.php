@php
  $f = config('noc.footer');
  $wa = $f['whatsapp'] ?? '';
  // (96) 99118-7383: DDD + número; com 55 na frente o link do WhatsApp funciona de qualquer lugar
  $waShow = strlen($wa) >= 10 ? sprintf('(%s) %s-%s', substr($wa, 0, 2), substr($wa, 2, -4), substr($wa, -4)) : $wa;
  $waLink = $wa ? 'https://wa.me/'.(str_starts_with($wa, '55') && strlen($wa) > 11 ? $wa : '55'.$wa) : null;
@endphp
<footer class="nocfoot">
  <div class="nf-brand">
    <img src="/noc/brand/codexbox-branco.png" alt="CODEXBOX">
    <div>
      <div class="nf-live"><i></i>Monitorado 24h pela CODEXBOX</div>
      <small>NOC ativo 24 horas por dia, 7 dias por semana</small>
    </div>
  </div>
  @if ($f['name'])
    <div class="nf-who">
      <span class="nf-av">{{ mb_strtoupper(mb_substr($f['name'], 0, 1)) }}</span>
      <div><b>{{ $f['name'] }}</b><small>{{ $f['role'] }}</small></div>
    </div>
  @endif
  @if ($f['instagram'] || $wa)
    <div class="nf-links">
      @if ($f['instagram'])
        <a href="https://instagram.com/{{ $f['instagram'] }}" target="_blank" rel="noopener" class="nf-btn ig">
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="currentColor" stroke="none"/></svg>
          {{ '@'.$f['instagram'] }}</a>
      @endif
      @if ($wa)
        <a href="{{ $waLink }}" target="_blank" rel="noopener" class="nf-btn wa">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20l1.3-4A8 8 0 1 1 8 18.7L4 20z"/><path d="M9 9.5c0 3 2.5 5.5 5.5 5.5l1-1.5-2-1-1 .8a4 4 0 0 1-1.8-1.8l.8-1-1-2L9 9.5z" fill="currentColor" stroke="none"/></svg>
          {{ $waShow }}</a>
      @endif
    </div>
  @endif
</footer>
