<?php

namespace App\Services\Noc;

use RuntimeException;

/**
 * Coleta da OLT Hioso por Telnet: ONUs (status e sinal), resumo por PON e temperatura.
 *
 * Os comandos ficam no .env (OLT_CMD_*), porque mudam entre modelos e firmwares
 * (HA7302, HA7304, GPON...). Use "php artisan noc:testar olt" para ver a saída bruta.
 */
class HiosoOlt
{
    private const PROMPT = '/[\w\-\(\)\/\.]*[>#]\s*$/';

    private const ONLINE = '/^(up|online|working|active|registered|reg|auth\w*|normal|ok)$/i';

    private const OFFLINE = '/^(down|offline|inactive|deregistered|dereg|los|pwrdown|power-?off|dying-?gasp|wiredown|deactive|offlin)$/i';

    public string $lastRaw = '';

    public function __construct(private array $cfg) {}

    /** Abre a sessão, faz login e entra no modo privilegiado. */
    private function login(): Telnet
    {
        $t = new Telnet($this->cfg['host'], $this->cfg['port'], 15);
        $t->open();
        $t->send('');
        $userRe = '/(user\s*name|login|user)\s*:\s*$/i';
        $passRe = '/pass(word)?\s*:\s*$/i';
        [, $i] = $t->waitFor([$userRe, $passRe, self::PROMPT], 20);
        if ($i === 0) {
            $t->send($this->cfg['user']);
            [, $i] = $t->waitFor([$passRe, self::PROMPT], 15);
        } else {
            $i = $i === 1 ? 0 : 1; // 0 = pediu senha, 1 = já está no prompt
        }
        // alguns modelos (HA7302) pedem mais de uma senha em sequência
        $guard = 0;
        while ($i === 0 && $guard++ < 3) {
            $t->send($guard === 1 ? $this->cfg['password'] : ($this->cfg['enable_password'] ?: $this->cfg['password']));
            [$buf, $i] = $t->waitFor(['/pass(word)?\s*:\s*$/i', self::PROMPT, '/(incorrect|fail|invalid|denied)/i'], 15);
            if ($i === 2) {
                throw new RuntimeException('Login Telnet na OLT recusado (usuário ou senha)');
            }
            $i = $i === 0 ? 0 : -1;
        }
        foreach ($this->cfg['commands']['pre'] as $cmd) {
            $t->send($cmd);
            [, $j] = $t->waitFor([$passRe, self::PROMPT], 15);
            if ($j === 0) {
                $t->send($this->cfg['enable_password'] ?: $this->cfg['password']);
                $t->waitFor([self::PROMPT], 15);
            }
        }

        return $t;
    }

    private function run(Telnet $t, string $cmd): string
    {
        $t->send($cmd);
        [$buf] = $t->waitFor([self::PROMPT], 40);

        return self::clean($buf);
    }

    public static function clean(string $s): string
    {
        $s = preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', $s);
        do {   // aplica os backspaces (o "--More--" é apagado assim)
            $s = preg_replace('/[^\x08\n]\x08/', '', $s, -1, $n);
        } while ($n > 0);
        $s = preg_replace('/-+\s*more\s*-+/i', '', $s);

        return str_replace(["\x08", "\r"], '', $s);
    }

    /**
     * Executa todos os comandos de coleta.
     *
     * @return array{onu_info: array<string,string>, onu_optical: array<string,string>, olt_optical: string}
     */
    public function fetch(): array
    {
        $t = $this->login();
        $out = ['onu_info' => [], 'onu_optical' => [], 'olt_optical' => ''];
        try {
            foreach ($this->cfg['pons'] as $pon) {
                $c = $this->cfg['commands'];
                $out['onu_info'][$pon] = $this->run($t, str_replace('{pon}', $pon, $c['onu_info']));
                if ($c['onu_optical']) {
                    $out['onu_optical'][$pon] = $this->run($t, str_replace('{pon}', $pon, $c['onu_optical']));
                }
            }
            if ($this->cfg['commands']['olt_optical']) {
                $out['olt_optical'] = $this->run($t, $this->cfg['commands']['olt_optical']);
            }
        } finally {
            $this->lastRaw = $t->log();
            $t->close();
        }

        return $out;
    }

    /** Número da ONU no começo da linha: "0/1:5", "1/1/1:5", "1:5" ou só "5". */
    private static function onuNumber(string $line): ?int
    {
        $tok = preg_split('/\s+/', trim($line))[0] ?? '';
        if (preg_match('#^(?:epon|gpon|onu)?\s*(?:\d+/)*\d+:(\d+)$#i', $tok, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/^\d{1,3}$/', $tok) && preg_match('/([0-9a-f]{2}[:\-]){5}[0-9a-f]{2}|[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4}/i', $line)) {
            return (int) $tok;
        }

        return null;
    }

    /** Interpreta as saídas. Devolve a lista de ONUs e o resumo. */
    public static function parse(array $raw, string $prefix = '0/'): array
    {
        $onus = [];
        foreach ($raw['onu_info'] as $pon => $text) {
            foreach (explode("\n", $text) as $line) {
                $n = self::onuNumber($line);
                if ($n === null) {
                    continue;
                }
                $tokens = preg_split('/\s+/', trim($line));
                array_shift($tokens);
                $mac = null;
                $online = null;
                foreach ($tokens as $tk) {
                    if (! $mac && preg_match('/^([0-9a-f]{2}[:\-]){5}[0-9a-f]{2}$|^[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4}$|^[A-Z]{4}[0-9A-F]{8}$/i', $tk)) {
                        $mac = strtoupper($tk);
                    } elseif ($online === null && preg_match(self::ONLINE, $tk)) {
                        $online = true;
                    } elseif ($online === null && preg_match(self::OFFLINE, $tk)) {
                        $online = false;
                    }
                }
                // nome/descrição costuma ser a última coluna
                $last = end($tokens) ?: '';
                $name = preg_match('/[a-z]{2,}/i', $last) && ! preg_match(self::ONLINE, $last) && ! preg_match(self::OFFLINE, $last)
                    && ! preg_match('/^(epon|gpon|ctc|onu|sfu|hgu|auto|static|yes|no|n\/a|-+|v?\d.*)$/i', $last)
                    && strtoupper($last) !== $mac ? $last : null;
                $id = "{$prefix}{$pon}:{$n}";
                $onus[$id] = ['id' => $id, 'pon' => (string) $pon, 'mac' => $mac, 'name' => $name,
                    'online' => $online ?? false, 'rx_dbm' => null];
            }
        }
        foreach ($raw['onu_optical'] as $pon => $text) {
            foreach (explode("\n", $text) as $line) {
                $n = self::onuNumber($line);
                if ($n === null && preg_match('/onu\s*\D{0,3}(\d+)/i', $line, $m)) {
                    $n = (int) $m[1];
                }
                if ($n === null || ! preg_match_all('/-\d{1,2}\.\d+/', $line, $f)) {
                    continue;
                }
                $rx = null;
                foreach ($f[0] as $v) {
                    if ((float) $v < -3 && (float) $v > -45) {
                        $rx = (float) $v;
                        break;
                    }
                }
                $id = "{$prefix}{$pon}:{$n}";
                if ($rx !== null) {
                    $onus[$id] ??= ['id' => $id, 'pon' => (string) $pon, 'mac' => null, 'name' => null, 'online' => true, 'rx_dbm' => null];
                    $onus[$id]['rx_dbm'] = $rx;
                }
            }
        }
        $temp = null;
        if (preg_match('/temp\w*\s*[:=]?\s*(-?\d+(\.\d+)?)/i', $raw['olt_optical'] ?? '', $m)) {
            $temp = (float) $m[1];
        }

        return ['onus' => array_values($onus), 'temp_c' => $temp];
    }

    public static function summary(array $onus, float $weak, string $prefix = '0/'): array
    {
        $pons = [];
        foreach ($onus as $o) {
            $p = &$pons[$o['pon']];
            $p ??= ['pon' => $prefix.$o['pon'], 'online' => 0, 'offline' => 0, 'rx' => []];
            $o['online'] ? $p['online']++ : $p['offline']++;
            if ($o['online'] && $o['rx_dbm'] !== null) {
                $p['rx'][] = $o['rx_dbm'];
            }
            unset($p);
        }
        ksort($pons, SORT_NATURAL);
        $list = [];
        foreach ($pons as $p) {
            $list[] = ['pon' => $p['pon'], 'online' => $p['online'], 'offline' => $p['offline'],
                'avg_rx' => $p['rx'] ? array_sum($p['rx']) / count($p['rx']) : null,
                'worst_rx' => $p['rx'] ? min($p['rx']) : null];
        }
        $online = array_filter($onus, fn ($o) => $o['online']);

        return [
            'onu_total' => count($onus),
            'onu_online' => count($online),
            'onu_weak' => count(array_filter($online, fn ($o) => $o['rx_dbm'] !== null && $o['rx_dbm'] < $weak)),
            'pons' => $list,
        ];
    }

    public static function ping(string $host): array
    {
        $out = [];
        @exec('ping -c 3 -i 0.3 -W 1 '.escapeshellarg($host).' 2>&1', $out);
        $txt = implode("\n", $out);
        $loss = preg_match('/([\d.]+)% packet loss/', $txt, $m) ? (float) $m[1] : 100.0;
        $avg = preg_match('#= [\d.]+/([\d.]+)/#', $txt, $m) ? (float) $m[1] : null;

        return ['ms' => $avg, 'loss' => $loss];
    }
}
