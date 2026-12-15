<?php

namespace App\Services\Noc;

use RuntimeException;

/**
 * Cliente SNMP v2c mínimo, em PHP puro (UDP), só para leitura: GET e GETBULK.
 * Usado para monitorar uma porta de qualquer equipamento (switch, outra RB, roteador do POP...).
 */
class Snmp
{
    // OIDs da IF-MIB
    public const IF_NAME = '1.3.6.1.2.1.31.1.1.1.1';
    public const IF_DESCR = '1.3.6.1.2.1.2.2.1.2';
    public const IF_OPER = '1.3.6.1.2.1.2.2.1.8';         // 1 = up
    public const IF_HC_IN = '1.3.6.1.2.1.31.1.1.1.6';      // bytes recebidos (64 bits)
    public const IF_HC_OUT = '1.3.6.1.2.1.31.1.1.1.10';    // bytes enviados (64 bits)
    public const IF_IN = '1.3.6.1.2.1.2.2.1.10';           // 32 bits (equipamentos antigos)
    public const IF_OUT = '1.3.6.1.2.1.2.2.1.16';
    public const IF_HIGH_SPEED = '1.3.6.1.2.1.31.1.1.1.15'; // Mbps
    public const SYS_NAME = '1.3.6.1.2.1.1.5.0';
    public const SYS_DESCR = '1.3.6.1.2.1.1.1.0';

    private int $reqId;

    public function __construct(
        private string $host,
        private int $port = 161,
        private string $community = 'public',
        private float $timeout = 2.0,
        private int $retries = 1,
    ) {
        $this->reqId = random_int(1, 0x7FFFFFFF);
    }

    /** @return array<string, mixed> oid => valor (null quando o equipamento não tem a OID) */
    public function get(array $oids): array
    {
        $resp = $this->request(0xA0, $oids, 0, 0);
        $out = [];
        foreach ($resp as [$oid, $v]) {
            $out[$oid] = $v;
        }

        return $out;
    }

    /** Lê uma tabela inteira abaixo de $base. @return array<string, mixed> índice => valor */
    public function walk(string $base, int $max = 2000): array
    {
        $out = [];
        $cur = $base;
        while (count($out) < $max) {
            $rows = $this->request(0xA5, [$cur], 0, 25);
            $advanced = false;
            foreach ($rows as [$oid, $v]) {
                if (! str_starts_with($oid, $base.'.') || $v === null) {
                    return $out;
                }
                $out[substr($oid, strlen($base) + 1)] = $v;
                $cur = $oid;
                $advanced = true;
            }
            if (! $advanced) {
                break;
            }
        }

        return $out;
    }

    /** Envia um pedido e devolve [[oid, valor], ...] da resposta. */
    private function request(int $pdu, array $oids, int $a, int $b): array
    {
        $id = $this->reqId = ($this->reqId % 0x7FFFFFFF) + 1;
        $packet = self::message($this->community, $pdu, $id, $a, $b, $oids);

        $sock = @stream_socket_client("udp://{$this->host}:{$this->port}", $errno, $err, $this->timeout);
        if (! $sock) {
            throw new RuntimeException("SNMP: não consegui abrir conexão com {$this->host}:{$this->port} ({$err})");
        }
        try {
            for ($try = 0; $try <= $this->retries; $try++) {
                fwrite($sock, $packet);
                $deadline = microtime(true) + $this->timeout;
                while (($left = $deadline - microtime(true)) > 0) {
                    $r = [$sock];
                    $w = $e = null;
                    if (! @stream_select($r, $w, $e, (int) $left, (int) (($left - (int) $left) * 1e6))) {
                        break;
                    }
                    $data = @fread($sock, 65535);
                    if ($data === false || $data === '') {
                        break;
                    }
                    $msg = self::decodeMessage($data);
                    if ($msg['id'] !== $id) {
                        continue;   // resposta atrasada de um pedido anterior
                    }
                    if ($msg['error'] !== 0) {
                        throw new RuntimeException('SNMP: o equipamento respondeu com erro '.$msg['error']);
                    }

                    return $msg['vars'];
                }
            }
        } finally {
            fclose($sock);
        }
        throw new RuntimeException("SNMP sem resposta de {$this->host}:{$this->port} (confira IP, porta, community e se o SNMP está ligado)");
    }

    // ------------------------------------------------------------- codificação BER

    public static function message(string $community, int $pdu, int $id, int $a, int $b, array $oids, array $values = []): string
    {
        $vbs = '';
        foreach (array_values($oids) as $i => $oid) {
            $vbs .= self::tlv(0x30, self::oid($oid).($values[$i] ?? "\x05\x00"));
        }
        $body = self::int($id).self::int($a).self::int($b).self::tlv(0x30, $vbs);

        return self::tlv(0x30, self::int(1).self::tlv(0x04, $community).self::tlv($pdu, $body));
    }

    public static function tlv(int $type, string $value): string
    {
        $len = strlen($value);
        if ($len < 128) {
            $l = chr($len);
        } else {
            $bytes = ltrim(pack('N', $len), "\0");
            $l = chr(0x80 | strlen($bytes)).$bytes;
        }

        return chr($type).$l.$value;
    }

    public static function int(int $v, int $type = 0x02): string
    {
        $bytes = '';
        do {
            $bytes = chr($v & 0xFF).$bytes;
            $v >>= 8;
        } while ($v !== 0 && $v !== -1);
        // bit de sinal: inteiro positivo não pode começar com 1
        if ($type === 0x02 && ord($bytes[0]) & 0x80 && $v === 0) {
            $bytes = "\0".$bytes;
        }

        return self::tlv($type, $bytes);
    }

    public static function oid(string $oid): string
    {
        $p = array_map('intval', explode('.', trim($oid, '.')));
        $out = chr($p[0] * 40 + $p[1]);
        foreach (array_slice($p, 2) as $n) {
            $enc = chr($n & 0x7F);
            while ($n >>= 7) {
                $enc = chr(0x80 | ($n & 0x7F)).$enc;
            }
            $out .= $enc;
        }

        return self::tlv(0x06, $out);
    }

    // ------------------------------------------------------------- decodificação BER

    /** @return array{0: int, 1: string, 2: int} [tipo, valor, próxima posição] */
    private static function read(string $s, int $pos): array
    {
        if ($pos + 2 > strlen($s)) {
            throw new RuntimeException('SNMP: resposta incompleta');
        }
        $type = ord($s[$pos]);
        $len = ord($s[$pos + 1]);
        $pos += 2;
        if ($len & 0x80) {
            $n = $len & 0x7F;
            $len = 0;
            for ($i = 0; $i < $n; $i++) {
                $len = ($len << 8) | ord($s[$pos++]);
            }
        }
        if ($pos + $len > strlen($s)) {
            throw new RuntimeException('SNMP: resposta incompleta');
        }

        return [$type, substr($s, $pos, $len), $pos + $len];
    }

    public static function decodeMessage(string $s): array
    {
        [, $msg] = self::read($s, 0);
        [, , $p] = self::read($msg, 0);           // versão
        [, , $p] = self::read($msg, $p);          // community
        [, $pdu] = self::read($msg, $p);
        [, $id, $q] = self::read($pdu, 0);
        [, $err, $q] = self::read($pdu, $q);
        [, , $q] = self::read($pdu, $q);
        [, $list] = self::read($pdu, $q);

        $vars = [];
        $q = 0;
        while ($q < strlen($list)) {
            [, $vb, $q] = self::read($list, $q);
            [, $oid, $r] = self::read($vb, 0);
            [$t, $val] = self::read($vb, $r);
            $vars[] = [self::decodeOid($oid), self::value($t, $val)];
        }

        return ['id' => self::decodeInt($id), 'error' => self::decodeInt($err), 'vars' => $vars];
    }

    private static function value(int $type, string $v): mixed
    {
        return match ($type) {
            0x02 => self::decodeInt($v),
            0x41, 0x42, 0x43, 0x46 => self::decodeUnsigned($v),   // Counter32, Gauge32, TimeTicks, Counter64
            0x04 => $v,
            0x40 => implode('.', array_map('ord', str_split($v))),
            0x06 => self::decodeOid($v),
            default => null,                                       // NULL, noSuchObject, noSuchInstance, endOfMibView
        };
    }

    private static function decodeInt(string $v): int
    {
        $n = 0;
        foreach (str_split($v) as $i => $c) {
            $n = ($n << 8) | ord($c);
        }
        if ($v !== '' && ord($v[0]) & 0x80) {
            $n -= 1 << (8 * strlen($v));
        }

        return $n;
    }

    private static function decodeUnsigned(string $v): int|float
    {
        $n = 0;
        foreach (str_split($v) as $c) {
            $n = $n * 256 + ord($c);   // vira float só acima de 2^63
        }

        return $n;
    }

    private static function decodeOid(string $v): string
    {
        $first = ord($v[0]);
        $parts = [intdiv($first, 40), $first % 40];
        $n = 0;
        for ($i = 1; $i < strlen($v); $i++) {
            $c = ord($v[$i]);
            $n = ($n << 7) | ($c & 0x7F);
            if (! ($c & 0x80)) {
                $parts[] = $n;
                $n = 0;
            }
        }

        return implode('.', $parts);
    }
}
