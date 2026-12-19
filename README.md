# Painel NOC · CODEXBOX

Sistema de monitoramento da rede do provedor, no estilo Grafana + Zabbix, com a marca CODEXBOX.
Primeiro cliente: **DW Telecom**.

O que ele mostra:

- **Link (porta 1 / ether1 da RB)**: no ar ou caído, download e upload em tempo real, % da capacidade, pico do dia, consumo do dia e dos últimos 30 dias.
- **PPPoE**: quantos clientes estão online, gráfico ao longo do tempo, lista com IP, MAC, tempo conectado, consumo agora e no dia.
- **OLT Hioso**: ping, ONUs online/offline por PON, sinal óptico de cada ONU (piores primeiro), temperatura e tráfego.
- **Alertas**: queda do link, queda em massa de PPPoE, link acima de 90%, OLT sem ping, PON inteira sem ONU (rompimento de fibra), ONU com sinal fraco. Opcional: aviso no WhatsApp (grupo e privado) e no Telegram.

Como coleta:

| Equipamento | Acesso | O que lê |
|---|---|---|
| RB MikroTik | SSH (usuário só leitura) | contadores das interfaces, CPU/memória, `/ppp active` |
| OLT Hioso | Telnet | `show onu info`, `show onu optical-ddm`, temperatura + ping |

Tecnologia: Laravel 13 (PHP 8.4), JavaScript puro com [uPlot](https://github.com/leeoniya/uPlot), SQLite, Docker com FrankenPHP.

---

## 1. Rodar no seu PC com Docker

Precisa ter o [Docker Desktop](https://www.docker.com/products/docker-desktop/) aberto e o Git instalado.

```bash
git clone https://github.com/IannPHP/Sistema-de-Monitoramento-NOC-.git
cd Sistema-de-Monitoramento-NOC-
cp .env.example .env          # no Windows (PowerShell): copy .env.example .env
docker compose up -d --build
```

Crie seu login de administrador (vai pedir a senha duas vezes):

```bash
docker compose exec app php artisan noc:usuario seu@email.com --nome="Jose Ian"
```

Abra **http://localhost:8081** e entre. Se essa porta também estiver ocupada, troque `NOC_HTTP_PORT` no `.env` e rode `docker compose up -d`.

Comandos do dia a dia:

```bash
docker compose logs -f coletor      # ver a coleta acontecendo
docker compose up -d --build        # depois de atualizar o código (git pull)
docker compose down                 # parar (os dados ficam guardados no volume)
```

## 2. Abrir no VS Code

```bash
cd Sistema-de-Monitoramento-NOC-
code .
```

O VS Code vai sugerir as extensões recomendadas (PHP Intelephense, Laravel, Docker, DotENV). Aceite.
Arquivos principais:

| Arquivo | O que é |
|---|---|
| `app/Services/Noc/MikrotikSsh.php` | coleta da RB por SSH |
| `app/Services/Noc/HiosoOlt.php` | coleta da OLT Hioso por Telnet |
| `app/Services/Noc/Monitor.php` | ciclo de coleta (lê os equipamentos do banco) |
| `app/Services/Noc/MikrotikRunner.php`, `HiosoRunner.php` | coleta e alertas de cada tipo de equipamento |
| `app/Http/Controllers/Admin/` e `resources/views/admin/` | administração de equipamentos e usuários |
| `app/Http/Controllers/NocApiController.php` | API que o painel consome |
| `resources/views/dashboard.blade.php` | HTML do painel |
| `public/noc/app.js` e `public/noc/style.css` | gráficos, tabelas e visual |
| `.env.example` | todas as configurações explicadas |

## 3. Administração: equipamentos e usuários

No painel, clique em **Administração** (canto superior direito).

**Equipamentos**: cadastre cada RB, OLT ou outro equipamento com nome, IP, porta, usuário e senha. Dá para editar o IP, o login e as portas a qualquer momento, desativar sem apagar e usar o botão **Testar** para ver se o sistema consegue entrar. As mudanças valem no próximo ciclo de coleta, sem reiniciar. As senhas ficam criptografadas no banco.

**Usuários** (só administrador): crie logins e escolha a permissão.

| Permissão | O que pode fazer |
|---|---|
| Administrador | ver o painel, gerenciar equipamentos e usuários |
| Técnico | ver o painel e gerenciar equipamentos |
| Visualizador | só ver o painel (bom para o cliente) |

Com mais de uma RB ou OLT cadastrada, aparece um seletor no topo do painel.

Quem já usava `RB_HOST`/`OLT_HOST` no `.env`: na primeira vez que o sistema sobe sem nenhum equipamento cadastrado, ele cria os equipamentos a partir do `.env`. Depois disso, vale o que estiver na Administração.

Tipos de equipamento:

| Tipo | Acesso | Para quê |
|---|---|---|
| MikroTik (RB) | SSH | link, PPPoE, CPU, consumo por cliente |
| OLT Hioso | Telnet + ping | ONUs, sinal, PONs |
| Host (estilo Zabbix) | várias verificações | qualquer equipamento do POP: switch, roteador, servidor, outra RB |

O **Host** (botão "+ Novo host") funciona como no Zabbix: você cadastra o IP e adiciona as **verificações** que quiser,
cada uma com nome, intervalo e o tipo de aviso ("Avisar como"):

| Verificação | O que confere | Limite opcional |
|---|---|---|
| Ping (ICMP) | se responde, latência e perda | ms, % de perda |
| Porta TCP aberta | se a porta aceita conexão (ex.: 22, 80, 8291, 179) | ms |
| Site / HTTP | se o site responde 2xx/3xx e, se quiser, se tem um texto | ms |
| Interface por SNMP | interface no ar ou caída, tráfego de entrada e saída | % de uso |
| Valor SNMP (OID) | qualquer valor do equipamento: temperatura, voltagem, CPU... (com unidade e multiplicador) | mínimo e máximo |

Para as verificações SNMP, informe a *community* (fica criptografada) e a porta SNMP do host. O SNMP precisa estar ligado
no equipamento; na MikroTik: `/snmp set enabled=yes` e uma community só leitura liberada para o IP do painel.
O botão **Testar** roda todas as verificações uma vez e lista as interfaces do equipamento.
Uma verificação só gera alarme depois de falhar 2 vezes seguidas; passar do limite gera um aviso de atenção.

**Notificações**: veja a seção 5.

### RB MikroTik (SSH)

Na RB, crie um grupo e um usuário **só de leitura** para o sistema (troque a senha e o IP do servidor):

```
/user group add name=noc-leitura policy=ssh,read,test
/user add name=noc group=noc-leitura password=TROQUE-ESTA-SENHA address=IP-DO-SERVIDOR/32
```

Na Administração, use esse usuário, a porta do SSH da RB e o nome da interface do link (ex.: `ether2`). O **Testar** mostra as interfaces com mais tráfego, para conferir qual é o link.

A permissão `test` só serve para o **ping feito pela RB** (não deixa mudar nada na RB). Se o grupo já existe só com `ssh,read`, rode na RB:

```
/user group set noc-leitura policy=ssh,read,test
```

**Portas da OLT**: em "Portas da RB ligadas na OLT", uma por PON com nome opcional (ex.: `PON1=ether6, PON2=ether4`). O gráfico mostra a soma (como uma LAG) e cada PON aparece em cima dele.

**Latência até a OLT**: em "IP de gerência da OLT" (cadastro da RB), coloque o IP interno da OLT. A própria RB pinga a OLT, porque o servidor do painel fica fora da rede do provedor e não alcança esse IP.

**PPPoE offline**: o painel guarda todo login que já conectou na RB e mostra quem está offline (aba Offline da tabela e contador). Quem fica mais de 30 dias sem conectar sai da lista (ajustável no cadastro).

**Ping feito pela RB**: em "Ping feito pela RB" no cadastro, coloque até 8 destinos com nome (ex.: `Google=google.com, YouTube=youtube.com`; o botão "Usar os sites principais" preenche). A cada coleta a própria RB pinga cada destino (até 40 pings no total, um a cada 0,15 s) e o painel guarda a perda (%) e a latência média, com gráfico no painel. Alarma perda de pacotes a partir do limite (padrão 20%) e, se preenchido, latência acima do limite, sempre na 2ª coleta seguida. Sem a permissão `test` o **Testar** mostra "a RB recusou o ping".

**Alarmes de PPPoE** (no cadastro da RB): queda em massa quando caem pelo menos X% **e** pelo menos N clientes, comparando com o maior número de sessões dos últimos 3 minutos (padrão 10% e 5 clientes); e, se preenchido, alarme quando os clientes online ficam abaixo de um mínimo.

### OLT Hioso (Telnet)

Cadastre IP, porta (23), usuário, senha e as PONs ativas. Os comandos mudam entre modelos e firmwares da Hioso. Se o **Testar** não reconhecer as ONUs, ajuste em "Comandos da OLT (avançado)" no cadastro e mande a "Resposta completa do equipamento" que a gente adapta o leitor.

Pelo terminal também dá para testar: `docker compose exec app php artisan noc:testar` lista os equipamentos e `noc:testar <id> --bruto` testa um deles.

O PC ou servidor onde o Docker roda precisa alcançar os equipamentos (mesma rede, VPN ou IP liberado no firewall).

## 4. Relatórios de consumo

Item **Relatórios** no menu lateral (todos os perfis veem). Escolha a RB e o período
(hoje, ontem, 7 dias, 30 dias, este mês, mês passado ou datas livres) e clique em **Gerar**.

- **Resumo:** consumo total do link (download e upload), média, pico de download e clientes PPPoE.
- **Consumo diário do link:** gráfico e tabela por dia.
- **Consumo por cliente:** cada login PPPoE do maior para o menor consumo, com % do total, dias com uso e tempo online.
- **Imprimir / PDF:** sai em A4 com as logos da CODEXBOX e da DW Telecom (no Chrome, destino "Salvar como PDF").
- **Planilha do link / dos clientes:** CSV que abre direto no Excel.

Se algum login PPPoE não for cliente (ex.: o link que chega por PPPoE, como `poplink`), coloque-o no campo
**Logins PPPoE que não são clientes** da RB na Administração: ele sai da contagem de clientes e dos relatórios.

O consumo é somado por dia na tabela `noc_usage` a cada coleta: o link pela interface do link da RB,
e cada cliente pela interface `<pppoe-usuário>` que a RB cria na conexão. Ele começa a contar a partir
desta versão; o que aconteceu antes não entra. Períodos em que o coletor ficou parado aparecem em
"Tempo monitorado".

## 5. Alarmes por e-mail (Notificações)

Em **Administração → Notificações**, cadastre as pessoas que recebem os avisos (nome, e-mail, telefone) e escolha
o que cada uma recebe: queda de link, queda em massa de PPPoE, porta caída, equipamento sem resposta, link cheio,
outros alertas. Chega um e-mail quando a ocorrência começa e outro quando volta ao normal, com as logos da
CODEXBOX e do cliente. O botão **Testar** manda um e-mail de teste.

- **Queda de link**: a porta do link da RB caiu, a RB parou de responder (de fora, é assim que uma queda de link aparece) ou falhou uma verificação de host marcada como "Queda de link". Só avisa depois de 2 coletas seguidas sem resposta.
- **Queda em massa de PPPoE**: caíram pelo menos a porcentagem e o número de clientes configurados na RB (padrão `ALERT_PPPOE_DROP_PCT`% e 5 clientes) em até 3 minutos. O aviso de "normalizado" vem quando voltam 80% das sessões.

Para o envio funcionar, preencha no `.env` (exemplo com Gmail) e rode `docker compose up -d`:

```
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=conta@gmail.com
MAIL_PASSWORD=senha-de-app-de-16-letras
MAIL_FROM_ADDRESS=conta@gmail.com
MAIL_FROM_NAME="NOC CODEXBOX"
```

No Gmail, a senha é uma **senha de app** (Conta Google → Segurança → Verificação em duas etapas → Senhas de app), não a senha normal da conta.
O telefone fica guardado para avisos por WhatsApp/SMS, que ainda não são enviados.

## 5.1 Tela de alarmes (estilo Zabbix)

Item **Alarmes** no menu lateral (o número vermelho é quantos estão ativos sem reconhecimento).
Cada alerta do coletor vira um alarme com início, fim e duração. Filtros: Ativos, Resolvidos
(últimos 30 dias) ou Todos, por equipamento, por severidade e só os sem reconhecimento.

Em **Atualizar** (Administrador e Técnico) você escreve um comentário e marca
**Reconhecer este alarme**. O alarme reconhecido fica listrado, com o selo verde de quem
reconheceu. Dá para desfazer o reconhecimento. O Visualizador só vê o histórico.

**Regras de alarme** (Administração → Regras de alarme, Administrador e Técnico): para cada tipo
de alarme (link caiu, queda em massa de PPPoE, RB sem resposta, link cheio, OLT, PON sem ONU,
verificações de host) você liga ou desliga e escolhe a classe: **Atenção**, **Crítico** ou
**Desastre**. Desligado, o alerta só fica no registro de eventos: não aparece em Alarmes e não
manda e-mail nem Telegram. No cadastro do host, cada verificação pode ter classe própria ou
"Não alarmar".

O menu lateral recolhe para só os ícones no botão `‹` do topo; o navegador lembra a escolha.

## 6. Segurança

- As senhas dos equipamentos ficam criptografadas no banco com a `APP_KEY`. O `.env` **não vai para o GitHub** (está no `.gitignore`).
- Com `APP_KEY=` vazio no `.env`, o container cria a chave uma vez e guarda no volume (`database/data/.app_key`); o Laravel lê esse arquivo, então `docker compose exec app php artisan ...` também funciona. **Não rode `php artisan key:generate`** com equipamentos já cadastrados: as senhas salvas deixam de abrir.
- A coleta só lê. O usuário da RB não tem permissão de escrita.
- Telnet não é criptografado: deixe o painel na mesma rede da OLT ou use VPN (WireGuard) entre o servidor e o provedor.
- Não exponha a porta SSH da RB para a internet inteira: libere só o IP do servidor (`address=` no usuário e no firewall).

## 7. No ar na VPS, com HTTPS e um subdomínio por provedor

Cada provedor tem uma cópia própria do painel (banco e senhas separados) numa porta local, e um proxy
(Caddy, em `proxy/`) responde por `<provedor>.codexbox.com.br` com HTTPS automático.

**DNS** (no painel do domínio): registro `A` com nome `*` (curinga) apontando para o IP da VPS. Assim qualquer
`algo.codexbox.com.br` já chega na VPS.

**Painel de um provedor** (ex.: DW em `/opt/noc-dw`), no `.env`:

```
APP_URL=https://dw.codexbox.com.br
NOC_HTTP_PORT=127.0.0.1:8101
```

A porta fica presa ao `127.0.0.1`: só o proxy acessa, ninguém entra pelo IP. O próximo provedor usa `127.0.0.1:8102`, e assim por diante.

**Proxy** (uma vez só na VPS):

```
mkdir -p /opt/proxy && cp proxy/docker-compose.yml /opt/proxy/ && cp proxy/Caddyfile.example /opt/proxy/Caddyfile
nano /opt/proxy/Caddyfile        # e-mail e um bloco por provedor
cd /opt/proxy && docker compose up -d
```

Novo provedor (ou cliente): clone o repositório em `/opt/noc-<nome>`, crie o `.env` (`APP_KEY` vazio, `APP_URL`, `NOC_CLIENT_NAME`, porta
seguinte), suba, crie o login com `noc:usuario`, acrescente o bloco no `Caddyfile` e rode `docker compose exec caddy caddy reload --config /etc/caddy/Caddyfile` em `/opt/proxy`.

Logo e prévia do link de cada cópia, no `.env`:

```
NOC_CLIENT_LOGO=noc/clientes/provedor.png   # arquivo dentro de public/; vazio = sem logo
NOC_OG_IMAGE=og-codexbox.png                # og.png tem a logo da DW; og-codexbox.png é só CODEXBOX
```

Rede sem OLT ou sem servidor PPPoE (casa, empresa): o painel esconde sozinho os cartões e gráficos de OLT e PPPoE.
Lembre que o servidor do painel não enxerga a rede interna do cliente: os equipamentos de lá entram em
**Equipamentos da rede** da RB (Nome=IP, até 30): a RB pinga cada um e o painel mostra online/offline e alarma quem cair.

Cadastro da RB pelo terminal (pede a senha do SSH na hora, sem mostrar):

```
docker compose exec app php artisan noc:rb "RB Casa" --host=<ip> --porta=22 --wan="ether1" --capacidade=1000 \
  --pings="Google=google.com, Internet=8.8.8.8" --equipamentos="Deco Sala=10.11.12.3, Switch=10.11.12.2"
```

---

## Prévia sem servidor

`docs/previa/` tem os dados simulados (`mock.js`) e o script `montar-previa.py`, que gera um HTML único do painel para mostrar ao cliente sem precisar de servidor.

Feito por **CODEXBOX** · monitoramento 24h.

## Alarmes no WhatsApp e no Telegram (VPS)

O WhatsApp usa o mesmo WAHA do CODEXBOX Cloud (`/opt/waha`), então o número é conectado uma vez só, pelo QR code do Cloud.

1. No WAHA, a rede `codexbox-chat` precisa existir (vem no `docker-compose.yml` de `extras/waha` do CODEXBOX Cloud).
2. No `.env` de cada painel (`/opt/noc-dw`, `/opt/noc-melazzi`), acrescente:
   ```
   COMPOSE_FILE=docker-compose.yml:docker-compose.chat.yml
   WAHA_API_KEY=<a mesma chave de /opt/waha/.env>
   TELEGRAM_BOT_TOKEN=<token do bot, se quiser Telegram>
   ```
3. `git pull && docker compose up -d --build`
4. Em Administração → Notificações → WhatsApp e Telegram: escolha o grupo, salve e mande a mensagem de teste.
