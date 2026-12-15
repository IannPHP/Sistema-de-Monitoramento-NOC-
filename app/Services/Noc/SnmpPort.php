<?php

namespace App\Services\Noc;

use RuntimeException;

/**
 * Uma porta de um equipamento qualquer, lida por SNMP: no ar ou caída, tráfego e velocidade.
 */
class SnmpPort
{
    private ?int $index = null;

    private ?array $prev = null;   // [ts, in, out]

    private bool $hc = true;       // contadores de 64 bits disponíveis

    public function __construct(private Snmp $snmp, private string $interface) {}

    /** Acha o número (ifIndex) da porta pelo nome; aceita também o número direto. */
    public function index(): int
    {
        if ($this->index !== null) {
            return $this->index;
        }
        if (ctype_digit($this->interface)) {
            return $this->index = (int) $this->interface;
        }
        foreach ([Snmp::IF_NAME, Snmp::IF_DESCR] as $table) {
            $names = $this->snmp->walk($table);
            foreach ($names as $idx => $name) {
                if (strcasecmp(trim((string) $name), $this->interface) === 0) {
                    return $this->index = (int) $idx;
                }
            }
        }
        throw new RuntimeException("Porta \"{$this->interface}\" não encontrada no equipamento. Use \"Testar\" para ver a lista de portas.");
    }

    /** @return array<int, array{index: int, name: string}> */
    public function list(): array
    {
        $names = $this->snmp->walk(Snmp::IF_NAME) ?: $this->snmp->walk(Snmp::IF_DESCR);
        $out = [];
        foreach ($names as $idx => $name) {
            $out[] = ['index' => (int) $idx, 'name' => (string) $name];
        }

        return $out;
    }

    public function poll(): array
    {
        $i = $this->index();
        $now = microtime(true);
        $oids = [Snmp::IF_OPER.".$i", Snmp::IF_HIGH_SPEED.".$i", Snmp::SYS_NAME,
            ($this->hc ? Snmp::IF_HC_IN : Snmp::IF_IN).".$i", ($this->hc ? Snmp::IF_HC_OUT : Snmp::IF_OUT).".$i"];
        $v = array_values($this->snmp->get($oids));
        [$oper, $speed, $sysName, $in, $out] = $v + [null, null, null, null, null];

        if ($oper === null) {
            $this->index = null;   // a porta pode ter mudado de número: procura de novo na próxima
            throw new RuntimeException("O equipamento não informou a porta {$this->interface}");
        }
        if ($this->hc && $in === null) {
            $this->hc = false;     // equipamento sem contador de 64 bits: usa o de 32
            $this->prev = null;

            return $this->poll();
        }

        $rx = $tx = $rxb = $txb = null;
        if ($this->prev && $in !== null && $out !== null) {
            $dt = $now - $this->prev[0];
            $wrap = $this->hc ? null : 4294967296;
            $d = function ($cur, $old) use ($wrap) {
                $x = $cur - $old;
                if ($x < 0) {
                    $x = $wrap ? $x + $wrap : null;   // contador de 32 bits deu a volta; o de 64 zerou
                }

                return $x;
            };
            $rxb = $d($in, $this->prev[1]);
            $txb = $d($out, $this->prev[2]);
            if ($dt > 0) {
                $rx = $rxb === null ? null : $rxb * 8 / $dt;
                $tx = $txb === null ? null : $txb * 8 / $dt;
            }
        }
        $this->prev = [$now, $in, $out];

        return [
            'up' => (int) $oper === 1,
            'oper' => (int) $oper,
            'speed_mbps' => $speed ? (float) $speed : null,
            'sys_name' => is_string($sysName) ? $sysName : null,
            'rx_bps' => $rx, 'tx_bps' => $tx, 'rx_bytes' => $rxb, 'tx_bytes' => $txb,
            'index' => $i,
        ];
    }
}
