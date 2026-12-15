# Painel NOC · CODEXBOX

Sistema de monitoramento (NOC) feito pela Codexbox para provedores. Primeiro cliente: DW Telecom.
Laravel 13 (PHP 8.4) + JS puro com uPlot, SQLite, Docker (FrankenPHP). Textos da interface em português do Brasil.

## Como funciona
- `php artisan noc:coletar` (container `coletor`) roda em loop: `app/Services/Noc/Monitor.php`.
  - RB MikroTik por SSH: `MikrotikSsh.php` (script RouterOS que imprime linhas `RES|`, `IF|`, `PPP|`, `LINK|`).
  - OLT Hioso por Telnet: `HiosoOlt.php` + `Telnet.php`. Comandos configuráveis em `OLT_CMD_*` no `.env`.
  - Modo demonstração: `Demo.php` (`NOC_DEMO=true`).
- Métricas em `noc_samples` (ts, key, value), eventos em `noc_events`, último estado em `noc_state` (`Store.php`).
- API JSON em `NocApiController` (rotas em `routes/web.php`, protegidas por login).
- Painel: `resources/views/dashboard.blade.php` + `public/noc/app.js` + `public/noc/style.css`.

## Regras
- Nunca colocar senha ou IP real de cliente no código ou no Git: tudo vai no `.env`.
- A coleta é só leitura: não enviar comandos que alterem a RB ou a OLT.
- Testar parsers com `php artisan noc:testar rb|olt --bruto`.
