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

Crie seu login de administrador (vai pedir a senha duas vezes):

```bash
docker compose exec app php artisan noc:usuario seu@email.com --nome="Iann"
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

**Equipamentos**: cadastre cada RB e cada OLT com nome, IP, porta, usuário e senha. Dá para editar o IP, o login e as portas a qualquer momento, desativar sem apagar e usar o botão **Testar** para ver se o sistema consegue entrar. As mudanças valem no próximo ciclo de coleta, sem reiniciar. As senhas ficam criptografadas no banco.

**Usuários** (só administrador): crie logins e escolha a permissão.

| Permissão | O que pode fazer |
|---|---|
| Administrador | ver o painel, gerenciar equipamentos e usuários |
| Técnico | ver o painel e gerenciar equipamentos |
| Visualizador | só ver o painel (bom para o cliente) |

Com mais de uma RB ou OLT cadastrada, aparece um seletor no topo do painel.

Quem já usava `RB_HOST`/`OLT_HOST` no `.env`: na primeira vez que o sistema sobe sem nenhum equipamento cadastrado, ele cria os equipamentos a partir do `.env`. Depois disso, vale o que estiver na Administração.

### RB MikroTik (SSH)

Na RB, crie um grupo e um usuário **só de leitura** para o sistema (troque a senha e o IP do servidor):

```
/user group add name=noc-leitura policy=ssh,read
/user add name=noc group=noc-leitura password=TROQUE-ESTA-SENHA address=IP-DO-SERVIDOR/32
```

Na Administração, use esse usuário, a porta do SSH da RB e o nome da interface do link (ex.: `ether2`). O **Testar** mostra as interfaces com mais tráfego, para conferir qual é o link.

### OLT Hioso (Telnet)

Cadastre IP, porta (23), usuário, senha e as PONs ativas. Os comandos mudam entre modelos e firmwares da Hioso. Se o **Testar** não reconhecer as ONUs, ajuste em "Comandos da OLT (avançado)" no cadastro e mande a "Resposta completa do equipamento" que a gente adapta o leitor.

Pelo terminal também dá para testar: `docker compose exec app php artisan noc:testar` lista os equipamentos e `noc:testar <id> --bruto` testa um deles.

O PC ou servidor onde o Docker roda precisa alcançar os equipamentos (mesma rede, VPN ou IP liberado no firewall).

## 4. Relatórios de consumo

Botão **Relatórios** no topo do painel (todos os perfis veem). Escolha a RB e o período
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

## 5. Segurança

- As senhas dos equipamentos ficam criptografadas no banco com a `APP_KEY`. O `.env` **não vai para o GitHub** (está no `.gitignore`).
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
