# Painel NOC · CODEXBOX

Sistema de monitoramento (NOC) feito pela Codexbox para provedores. Primeiro cliente: DW Telecom.
Laravel 13 (PHP 8.4) + JS puro com uPlot, SQLite, Docker (FrankenPHP). Textos da interface em português do Brasil.

## Como funciona
- Equipamentos em `noc_devices` (model `Device`, senhas com cast `encrypted`), cadastrados na Administração (`/admin`).
- `php artisan noc:coletar` (container `coletor`) roda em loop: `Monitor.php` lê os equipamentos ativos a cada ciclo e chama um Runner por equipamento.
  - RB MikroTik por SSH: `MikrotikRunner` + `MikrotikSsh.php` (nomes de interface com espaço e "|" aceitos; script RouterOS que imprime linhas `RES|`, `IF|`, `PPP|`, `PING|`/`PINGN|`/`PINGE|`, `LINK|`; `LINK|` sempre por último).
  - Portas da OLT na RB: opção `olt_interface` = lista "PON1=ether6, PON2=ether4" (`Device::labeled`), métricas por porta `oltport.<iface>.down_bps|up_bps` e a soma (LAG) em `oltport.down_bps|up_bps`; `rb.olt_ports` no estado.
  - Ping da OLT pela RB: opção `olt_ping_ip` (IP de gerência). Vai junto com os pings da RB (`pingAll`), métricas `oltping.rtt|loss`, `rb.olt_ping` no estado, alarme `olt_ping_down` (regra `olt_sem_ping`). O servidor do painel (VPS) não alcança a rede interna: o `HiosoRunner` usa esse ping da RB quando o IP é o da OLT.
  - PPPoE offline: os clientes autenticam por RADIUS, então o `MikrotikRunner` guarda todo login já visto em `ppp_known` (estado); offline = visto e não conectado; sai após `pppoe_offline_days` (30). Métrica `pppoe.offline`; `/api/pppoe` devolve `offline`. Alarme por cliente (`ppp_<login>`, regra `pppoe_cliente`, categoria `pppoe_cliente`) quando fica desconectado mais de `pppoe_client_down_min` (5) min; não vai para o Telegram (podem ser dezenas).
  - Ping feito pela RB (opções `ping_targets` = "Google=google.com, ..." até `Device::PING_MAX` (8), máx. 40 pings por coleta, `ping_count`, `ping_loss_pct`, `ping_max_ms`): métricas `ping.<alvo>.loss|rtt`, estado `ping`, regras `rb_ping_perda` e `rb_ping_latencia` (2 coletas seguidas). Precisa da policy `test` no grupo do usuário da RB.
  - Equipamentos da rede (opção `equip_targets` = "Deco Sala=10.11.12.3, ...", até `Device::EQUIP_MAX` (30)): a RB pinga 2x cada (`MikrotikSsh::equipTargets`, `EQUIP_COUNT`), estado `equip` (painel "Equipamentos da rede"), métricas `equip.<ip>.rtt|loss`, alarme `equip_<ip>` (regra `rb_equip_down`, categoria equipamento) após 2 coletas sem resposta. Portas da RB acompanhadas (opção `port_targets` = "DVR=ether4 | DVR INTELBRAS", até `Device::PORT_MAX` (20)): status UP/DOWN e tráfego no mesmo quadro, estado `ports`, métricas `port.<iface>.rx_bps|tx_bps`, alarme `port_<iface>` (regra `rb_porta_caiu`) na hora em que cai. Na Administração as duas listas são editadas linha a linha (Nome + IP/interface; sugestões das interfaces vêm de `rb.interfaces`). Cadastro pelo terminal: `php artisan noc:rb` (pede a senha; o que não for informado continua como está).
  - PPPoE: queda em massa contra o máximo dos últimos 3 min (`pppoe_drop_pct` e `pppoe_drop_min` por RB, regra `pppoe_queda`); mínimo online opcional (`pppoe_min`, regra `pppoe_baixo`).
  - OLT Hioso por Telnet: `HiosoRunner` + `HiosoOlt.php` + `Telnet.php`. Comandos por equipamento (padrões em `OLT_CMD_*`).
  - Host estilo Zabbix (tipo `host`): `HostRunner` roda as verificações de `noc_checks` (model `Check`) no intervalo de cada uma, via `CheckRunner`: ping, porta TCP, HTTP, interface por SNMP (`SnmpPort`) e valor SNMP por OID. SNMP v2c em PHP puro (`Snmp.php`, só GET/GETBULK); community = senha do host.
- Alarmes: `Runner::flag()` com categoria (cada verificação de host escolhe a sua) (link, pppoe, porta, equipamento, link_cheio, outros) → `Monitor::notify()` → evento + Telegram + `Notifier` (e-mail `App\Mail\AlarmeMail`, view `emails/alarme.blade.php`) para os contatos de `noc_contacts` (Administração → Notificações). SMTP no `.env` (`MAIL_*`).
- Alarmes (`/alarmes`, `AlarmController` + `alarms/index.blade.php` + `public/noc/alarms.{css,js}`): `Alarms::sync()` roda a cada ciclo do `Monitor` e mantém `noc_alarms` igual aos alertas ativos (abre, atualiza, resolve; não fecha alarme antigo nos 5 min após reiniciar o coletor). Reconhecimento e comentários em `noc_alarm_notes` (admin e técnico).
- Regras de alarme (Administração → Regras de alarme, `AlarmRuleController`, `noc_alarm_rules`, model `AlarmRule`): cada tipo de alerta (`AlarmRule::RULES`) liga/desliga e tem classe `atencao` | `critico` | `desastre` (`Alarm::LEVELS`). `Runner::flag()` recebe o código da regra, não a classe; desligado = só registro de eventos (sem alarme, e-mail ou Telegram). Verificação de host pode ter classe própria em `noc_checks.severity` (null = regra, `off` = não alarma).
- Menu lateral em todas as telas: `partials/menu.blade.php` + `public/noc/menu.css` (recolhe para ícones, lembra no navegador; no celular vira gaveta aberta pelo botão ☰ no topo).
- Celular (até 760px): alarmes viram cartões (`alarms.css`), tabelas da Administração viram cartões (`table.stack`, rótulos `data-l` postos pelo script do `admin/layout`), cartões do painel em 2 colunas. O cliente acompanha muito pelo celular: conferir toda tela nova em 390px.
- Métricas em `noc_samples` (ts, key, value) com chave prefixada por equipamento (`d<id>.wan.rx_bps`), eventos em `noc_events`, estado em `noc_state` (`Store.php`).
- Relatórios (`/relatorios`, `ReportController` + `Report.php` + `reports/index.blade.php` + `public/noc/report.css`): consumo diário do link e de cada cliente PPPoE em `noc_usage` (somado pelo `MikrotikRunner` a cada coleta). Imprime em A4 e exporta CSV.
- Uma cópia por cliente na VPS (`/opt/noc-<nome>`, porta 127.0.0.1:810x, Caddy em `proxy/`): DW = 8101, Melazzi (RB de casa) = 8102. Logo e prévia por `.env` (`NOC_CLIENT_LOGO`, vazio = sem logo; `NOC_OG_IMAGE`). `/api/overview` devolve `features.olt|pppoe`: sem OLT/PPPoE o painel esconde o que tem `data-need`.
- Permissões: `users.role` = admin | tecnico | visualizador (middleware `papel`).
- API JSON em `NocApiController` (rotas em `routes/web.php`, protegidas por login).
- Painel: `resources/views/dashboard.blade.php` + `public/noc/app.js` + `public/noc/style.css`. Sem faixa de alertas no painel: o sino do topo (ao lado do "Online", `alarms.count|crit` em `/api/overview`) mostra a mesma contagem do menu e leva para `/alarmes`.

## Regras
- Nunca colocar senha ou IP real de cliente no código ou no Git: tudo vai no `.env`.
- A coleta é só leitura: não enviar comandos que alterem a RB ou a OLT.
- Testar equipamentos com `php artisan noc:testar <id> --bruto` ou o botão Testar da Administração.
- Toda alteração: commit no GitHub + linha no doc "Painel NOC · Registro de alterações" (o que mudou e o motivo).
