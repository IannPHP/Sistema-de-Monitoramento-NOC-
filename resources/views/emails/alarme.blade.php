<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light only">
<title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background:#eef1f5;font-family:Arial,Helvetica,sans-serif;color:#1f2937;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1f5;">
<tr><td align="center" style="padding:24px 12px;">
  <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:600px;max-width:100%;background:#ffffff;border-radius:10px;overflow:hidden;">

    {{-- cabeçalho: CODEXBOX à esquerda, cliente à direita --}}
    <tr><td style="background:#0b1626;background-image:linear-gradient(120deg,#07090d 0%,#0e1b2c 55%,#17467e 100%);padding:18px 24px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
        <td align="left" valign="middle"><img src="{{ $message->embed(public_path('noc/brand/codexbox-branco.png')) }}" alt="CODEXBOX" height="46" style="display:block;height:46px;width:auto;border:0;"></td>
        <td align="center" valign="middle" style="color:#9fc0e3;font-size:11px;letter-spacing:2px;font-weight:bold;">NOC · MONITORAMENTO</td>
        @php $clientLogo = config('noc.client_logo') ? public_path(ltrim(config('noc.client_logo'), '/')) : null; @endphp
        <td align="right" valign="middle">@if ($clientLogo && is_file($clientLogo))<img src="{{ $message->embed($clientLogo) }}" alt="{{ $client }}" height="46" style="display:block;height:46px;width:auto;border:0;border-radius:4px;">@else<span style="color:#ffffff;font:600 15px Arial,sans-serif;">{{ $client }}</span>@endif</td>
      </tr></table>
    </td></tr>

    {{-- faixa da gravidade --}}
    <tr><td style="background:{{ $color }};color:#ffffff;padding:10px 24px;font-size:13px;font-weight:bold;letter-spacing:1px;">{{ $tag }} · {{ $client }}</td></tr>

    <tr><td style="padding:24px 24px 8px;">
      <div style="font-size:22px;font-weight:bold;color:#17467e;margin:0 0 6px;">{{ $title }}</div>
      <div style="font-size:15px;line-height:22px;color:#1f2937;margin:0 0 4px;">{{ $text }}</div>
    </td></tr>

    <tr><td style="padding:12px 24px 4px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e3e7ee;border-radius:8px;border-collapse:separate;">
        @php $rows = ['Equipamento' => $source, 'Data e hora' => $when.' (Brasília)'] + $details; @endphp
        @foreach ($rows as $k => $v)
          <tr>
            <td style="padding:9px 14px;font-size:13px;color:#5b6472;width:38%;{{ $loop->last ? '' : 'border-bottom:1px solid #e3e7ee;' }}">{{ $k }}</td>
            <td style="padding:9px 14px;font-size:13px;color:#1f2937;font-weight:bold;{{ $loop->last ? '' : 'border-bottom:1px solid #e3e7ee;' }}">{{ $v }}</td>
          </tr>
        @endforeach
      </table>
    </td></tr>

    @if ($url && ! str_contains($url, 'localhost'))
    <tr><td align="left" style="padding:18px 24px 6px;">
      <a href="{{ $url }}" style="display:inline-block;background:#3b70a2;color:#ffffff;text-decoration:none;font-weight:bold;font-size:14px;padding:11px 20px;border-radius:7px;">Abrir o painel</a>
    </td></tr>
    @endif

    <tr><td style="padding:18px 24px 22px;font-size:12px;line-height:18px;color:#5b6472;">
      Aviso automático do Painel NOC da CODEXBOX para a {{ $client }}.
      Você recebe este e-mail porque está na lista de notificações. Para sair ou mudar os avisos, fale com o administrador do painel.
    </td></tr>

    <tr><td style="background:#f4f6f9;border-top:1px solid #e3e7ee;padding:12px 24px;font-size:11px;color:#8d97a6;" align="center">
      CODEXBOX · NOC e monitoramento de redes
    </td></tr>
  </table>
</td></tr>
</table>
</body>
</html>
