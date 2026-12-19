<?php

/*
| Configuração do Painel NOC. Tudo vem do arquivo .env (veja .env.example).
*/

$extraPons = array_filter(array_map('trim', explode(',', (string) env('OLT_PONS', '1,2,3,4,5,6,7,8'))), 'strlen');

return [
    'client_name' => env('NOC_CLIENT_NAME', 'DW Telecom'),
    // logo do cliente no topo, no login e nos e-mails (caminho dentro de public/); vazio = sem logo
    'client_logo' => env('NOC_CLIENT_LOGO', 'noc/brand/dw-telecom.jpg'),
    // imagem da prévia do link (WhatsApp...): og.png tem a logo da DW; og-codexbox.png é só CODEXBOX
    'og_image' => env('NOC_OG_IMAGE', 'og.png'),
    // rodapé do painel: responsável pela CODEXBOX e contatos (Jose Ian autorizou deixar no repositório); vazio no .env = não mostra
    'footer' => [
        'name' => env('NOC_FOOTER_NAME', 'Jose Ian'),
        'role' => env('NOC_FOOTER_ROLE', 'Responsável · CODEXBOX'),
        'instagram' => ltrim((string) env('NOC_FOOTER_INSTAGRAM', 'iann.devops'), '@'),
        'whatsapp' => preg_replace('/\D/', '', (string) env('NOC_FOOTER_WHATSAPP', '96991187383')),
    ],
    'poll_seconds' => (int) env('NOC_POLL_SECONDS', 15),
    'retention_days' => (int) env('NOC_RETENTION_DAYS', 60),
    'timezone' => env('NOC_TIMEZONE', 'America/Sao_Paulo'),

    // MikroTik (RB) acessada por SSH
    'rb' => [
        'host' => env('RB_HOST'),
        'port' => (int) (env('RB_PORT') ?: env('RB_SSH_PORT') ?: 22), // RB_PORT tem prioridade sobre RB_SSH_PORT
        'user' => env('RB_USER'),
        'password' => env('RB_PASSWORD'),
        'key_file' => env('RB_SSH_KEY_FILE'),          // opcional: chave privada no lugar da senha
        'wan_interface' => env('RB_WAN_INTERFACE', 'ether1'),
        'wan_capacity_mbps' => (float) env('RB_WAN_CAPACITY_MBPS', 1000),
        'olt_interface' => env('RB_OLT_INTERFACE'),     // porta da RB ligada na OLT (opcional)
    ],

    // OLT Hioso acessada por Telnet
    'olt' => [
        'name' => env('OLT_NAME', 'OLT Hioso'),
        'model' => env('OLT_MODEL', ''),
        'host' => env('OLT_HOST'),
        'port' => (int) env('OLT_TELNET_PORT', 23),
        'user' => env('OLT_USER'),
        'password' => env('OLT_PASSWORD'),
        'enable_password' => env('OLT_ENABLE_PASSWORD'), // se a OLT pedir senha no "enable"
        'poll_seconds' => (int) env('OLT_POLL_SECONDS', 120),
        'pons' => array_values($extraPons),
        // Comandos usados na coleta. {pon} vira o número da PON. Ajuste se o firmware for diferente.
        'commands' => [
            'pre' => array_filter(array_map('trim', explode(';', (string) env('OLT_CMD_PRE', 'enable')))),
            'onu_info' => env('OLT_CMD_ONU_INFO', 'show onu info epon 0/{pon} all'),
            'onu_optical' => env('OLT_CMD_ONU_OPTICAL', 'show onu optical-ddm epon 0/{pon}'),
            'olt_optical' => env('OLT_CMD_OLT_OPTICAL', 'show epon 0/1 optical-ddm'),
        ],
        'weak_dbm' => (float) env('OLT_WEAK_DBM', -27),
    ],

    'alerts' => [
        'pppoe_drop_pct' => (float) env('ALERT_PPPOE_DROP_PCT', 10),
        'wan_usage_pct' => (float) env('ALERT_WAN_USAGE_PCT', 90),
        'telegram_token' => env('TELEGRAM_BOT_TOKEN'),
        'telegram_chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    // WhatsApp pelo WAHA da VPS (o mesmo do CODEXBOX Cloud), na rede docker "codexbox-chat"
    'chat' => [
        'waha_url' => env('WAHA_URL', 'http://waha:3000'),
        'waha_key' => env('WAHA_API_KEY'),
        'waha_session' => env('WAHA_SESSION', 'default'),
    ],
];
