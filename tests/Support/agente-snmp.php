<?php
// Agente SNMP v2c falso para os testes: porta "ether5" = ifIndex 7.
require __DIR__.'/../../vendor/autoload.php';

use App\Services\Noc\Snmp;

$sock = stream_socket_server('udp://127.0.0.1:'.$argv[1], $errno, $err, STREAM_SERVER_BIND);
echo "pronto\n";
$reads = 0;
$table = function () use (&$reads) {
    return [
        Snmp::IF_NAME.'.1' => Snmp::tlv(0x04, 'ether1'),
        Snmp::IF_NAME.'.7' => Snmp::tlv(0x04, 'ether5'),
        Snmp::IF_OPER.'.7' => Snmp::int(1),
        Snmp::IF_HIGH_SPEED.'.7' => Snmp::int(1000, 0x42),
        Snmp::IF_HC_IN.'.7' => Snmp::int(5_000_000 + $reads * 1_000_000, 0x46),
        Snmp::IF_HC_OUT.'.7' => Snmp::int(9_000_000 + $reads * 500_000, 0x46),
        Snmp::SYS_NAME => Snmp::tlv(0x04, 'switch-pop'),
    ];
};
while (true) {
    $pkt = stream_socket_recvfrom($sock, 65535, 0, $peer);
    // decodifica o pedido com o mesmo código (é uma mensagem como a resposta)
    $req = Snmp::decodeMessage($pkt);
    $type = ord(substr($pkt, strpos($pkt, 'public') + 6, 1));
    $t = $table();
    $oids = [];
    $vals = [];
    if ($type === 0xA5) {   // GETBULK: próximas OIDs da tabela
        $keys = array_keys($t);
        usort($keys, fn ($a, $b) => version_compare($a, $b));
        $start = $req['vars'][0][0];
        foreach ($keys as $k) {
            if (version_compare($k, $start, '>') && count($oids) < 25) {
                $oids[] = $k;
                $vals[] = $t[$k];
            }
        }
        if (! $oids) {
            $oids = [$start];
            $vals = ["\x82\x00"];
        }
    } else {
        if (str_starts_with($req['vars'][0][0], Snmp::IF_OPER)) {
            $reads++;
            $t = $table();
        }
        foreach ($req['vars'] as [$oid]) {
            $oids[] = $oid;
            $vals[] = $t[$oid] ?? "\x81\x00";
        }
    }
    stream_socket_sendto($sock, Snmp::message('public', 0xA2, $req['id'], 0, 0, $oids, $vals), 0, $peer);
}
