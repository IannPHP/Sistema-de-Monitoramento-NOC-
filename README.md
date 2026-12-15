# Painel NOC · CODEXBOX

Sistema de monitoramento da rede do provedor, no estilo Grafana + Zabbix, com a marca CODEXBOX.
Primeiro cliente: **DW Telecom**.

O que ele mostra:

- **Link (porta 1 / ether1 da RB)**: no ar ou caído, download e upload em tempo real, % da capacidade, pico do dia, consumo do dia e dos últimos 30 dias.
- **PPPoE**: quantos clientes estão online, gráfico ao longo do tempo, lista com IP, MAC, tempo conectado, consumo agora e no dia.
- **OLT Hioso**: ping, ONUs online/offline por PON, sinal óptico de cada ONU (piores primeiro), temperatura e tráfego.
- **Alertas**: queda do link, queda em massa de PPPoE, link acima de 90%, OLT sem ping, PON inteira sem ONU (rompimento de fibra), ONU com sinal fraco. Opcional: aviso no Telegram.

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

Crie seu login do painel (vai pedir a senha duas vezes):

```bash
docker compose exec app php artisan noc:usuario seu@email.com --nome="Iann"
```

Abra **http://localhost:8081** e entre. Se essa porta também estiver ocupada, troque `NOC_HTTP_PORT` no `.env` e rode `docker compose up -d`. Sem a RB configurada a tela fica vazia: siga o passo 3.

Quer só ver a tela com dados simulados? Coloque `NOC_DEMO=true` no `.env` e rode `docker compose restart coletor`. Para voltar ao real: `NOC_DEMO=false`, `docker compose exec app php artisan noc:limpar` (apaga o histórico simulado, mantém os logins) e `docker compose restart coletor`.

Comandos do dia a dia:

```bash
docker compose logs -f coletor      # ver a coleta acontecendo
docker compose restart coletor      # depois de mudar o .env
docker compose up -d --build        # depois de mudar o código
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
| `app/Services/Noc/Monitor.php` | ciclo de coleta e alertas |
| `app/Http/Controllers/NocApiController.php` | API que o painel consome |
| `resources/views/dashboard.blade.php` | HTML do painel |
| `public/noc/app.js` e `public/noc/style.css` | gráficos, tabelas e visual |
| `.env.example` | todas as configurações explicadas |

## 3. Ligar na RB (MikroTik) por SSH

Na RB, crie um grupo e um usuário **só de leitura** para o sistema (troque a senha e o IP do servidor):

```
/user group add name=noc-leitura policy=ssh,read
/user add name=noc group=noc-leitura password=TROQUE-ESTA-SENHA address=IP-DO-SERVIDOR/32
```

No `.env`:

```
NOC_DEMO=false
RB_HOST=192.168.88.1
RB_SSH_PORT=22                 # porta do SSH na RB (se mudou do padrão, ex.: 1101)
RB_USER=noc
RB_PASSWORD=a-senha-que-voce-criou
RB_WAN_INTERFACE=ether1
RB_WAN_CAPACITY_MBPS=1000
RB_OLT_INTERFACE=ether2        # porta da RB que vai para a OLT (opcional)
```

Teste:

```bash
docker compose exec app php artisan noc:testar rb
```

Se aparecer `Conectou!` com a ether1 e os PPPoE, ligue a coleta:

```bash
docker compose restart coletor
docker compose logs -f coletor
```

Os gráficos começam a encher em uns 30 segundos (a taxa precisa de duas leituras). Se a RB não responder, aparece um alerta vermelho no topo do painel com o motivo.

O PC ou servidor onde o Docker roda precisa alcançar a RB na porta SSH (mesma rede, VPN ou IP liberado no firewall).

## 4. Ligar na OLT Hioso por Telnet

No `.env`:

```
OLT_HOST=10.0.0.2
OLT_USER=admin
OLT_PASSWORD=senha-da-olt
OLT_PONS=1,2,3,4
OLT_MODEL=HA7304
```

Teste e veja a resposta da OLT:

```bash
docker compose exec app php artisan noc:testar olt --bruto
```

Os comandos mudam entre modelos e firmwares da Hioso. Se o teste não reconhecer as ONUs, ajuste no `.env`:

```
OLT_CMD_PRE=enable
OLT_CMD_ONU_INFO="show onu info epon 0/{pon} all"
OLT_CMD_ONU_OPTICAL="show onu optical-ddm epon 0/{pon}"
OLT_CMD_OLT_OPTICAL="show epon 0/1 optical-ddm"
```

(`{pon}` vira o número de cada PON de `OLT_PONS`.) Se mesmo assim não reconhecer, mande a saída do `--bruto` que a gente adapta o leitor.

Depois de configurar: `docker compose restart coletor`.

## 5. Segurança

- O `.env` tem as senhas: ele **não vai para o GitHub** (está no `.gitignore`).
- A coleta só lê. O usuário da RB não tem permissão de escrita.
- Telnet não é criptografado: deixe o painel na mesma rede da OLT ou use VPN (WireGuard) entre o servidor e o provedor.
- Não exponha a porta SSH da RB para a internet inteira: libere só o IP do servidor (`address=` no usuário e no firewall).

## 6. Colocar no ar (depois)

Num servidor com Docker, com um domínio apontado para ele, mude no `.env`:

```
APP_URL=https://noc.seudominio.com.br
NOC_HTTP_PORT=80
```

e no `docker-compose.yml` adicione a porta 443 e `SERVER_NAME: noc.seudominio.com.br` no serviço `app`. O FrankenPHP pede o certificado HTTPS sozinho. Faremos esse passo juntos quando chegar a hora.

---

## Prévia sem servidor

`docs/previa/` tem os dados simulados (`mock.js`) e o script `montar-previa.py`, que gera um HTML único do painel para mostrar ao cliente sem precisar de servidor.

Feito por **CODEXBOX** · monitoramento 24h.
