{{-- Ícone da aba e prévia do link (WhatsApp, Telegram...): públicos, sem login --}}
{{-- endereço de quem abriu (Caddy repassa o host): a prévia segue o domínio em uso, mesmo se o APP_URL ficar velho --}}
@php($base = rtrim(request()->getHost() ? request()->getSchemeAndHttpHost() : (config('app.url') ?: url('/')), '/'))
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" type="image/png" href="/noc/brand/favicon.png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<meta name="theme-color" content="#0b1626">
<meta name="description" content="Painel NOC da {{ config('noc.client_name') }}: monitoramento de rede 24h pela CODEXBOX.">
<meta property="og:type" content="website">
<meta property="og:site_name" content="CODEXBOX · Painel NOC">
<meta property="og:title" content="Painel NOC · {{ config('noc.client_name') }}">
<meta property="og:description" content="Monitoramento de rede 24h pela CODEXBOX: link, PPPoE, OLT e alarmes.">
<meta property="og:url" content="{{ $base }}/">
<meta property="og:image" content="{{ $base }}/{{ ltrim(config('noc.og_image') ?: 'og-codexbox.png', '/') }}?v=2">
<meta property="og:image:type" content="image/png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:locale" content="pt_BR">
<meta name="twitter:card" content="summary_large_image">
