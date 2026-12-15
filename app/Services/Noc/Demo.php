<?php

namespace App\Services\Noc;

/**
 * Modo demonstração (NOC_DEMO=true): gera dados realistas sem RB nem OLT,
 * para testar o painel e mostrar para o cliente.
 */
class Demo
{
    private array $users = [];

    private array $onus = [];

    private array $online = [];

    public function __construct()
    {
        mt_srand(7);
        $nomes = ['joao.silva', 'maria.souza', 'ana.lima', 'carlos.rocha', 'fernanda.alves', 'pedro.santos',
            'lucas.oliveira', 'juliana.costa', 'rafael.pereira', 'camila.ribeiro', 'bruno.martins', 'patricia.gomes',
            'mercado.central', 'padaria.bompao', 'escola.municipal', 'posto.estrela', 'clinica.vida', 'igreja.matriz',
            'oficina.ze', 'farmacia.saude', 'academia.fit', 'hotel.rio', 'restaurante.sabor', 'loja.moda', 'auto.pecas'];
        for ($i = 0; $i < 318; $i++) {
            $this->users[] = [
                'user' => $nomes[$i % count($nomes)].($i < count($nomes) ? '' : $i + 10),
                'address' => '100.64.'.intdiv($i, 250).'.'.($i % 250 + 2),
                'mac' => self::mac(),
                'since' => time() - mt_rand(600, 9 * 86400),
                'w' => (1 - mt_rand() / mt_getrandmax()) ** (-1 / 1.6),
            ];
        }
        $this->online = range(0, count($this->users) - 1);
        $k = 0;
        foreach (range(1, 8) as $pon) {
            $n = 36 + mt_rand(0, 11);
            for ($j = 1; $j <= $n; $j++) {
                $on = mt_rand(0, 1000) > 35;
                $this->onus[] = [
                    'id' => "0/{$pon}:{$j}", 'pon' => (string) $pon, 'mac' => self::mac(),
                    'name' => $this->users[$k++ % count($this->users)]['user'], 'online' => $on,
                    'rx_dbm' => $on ? round(-17 - mt_rand(0, 850) / 100 - ($pon === 6 ? 2.5 : 0) - (mt_rand(0, 100) > 97 ? 4 : 0), 1) : null,
                ];
            }
        }
        mt_srand();
    }

    private static function mac(): string
    {
        return implode(':', array_map(fn () => sprintf('%02X', mt_rand(0, 255)), range(1, 6)));
    }

    /** Curva do dia: pico às 21h, vale de madrugada. */
    public static function profile(int $ts): float
    {
        $h = (($ts + Store::tzOffset()) % 86400) / 3600;

        return 0.18 + 0.82 * (0.5 + 0.5 * cos(($h - 21) / 24 * 2 * M_PI)) ** 1.6;
    }

    private static function rnd(float $a, float $b): float
    {
        return $a + ($b - $a) * mt_rand() / mt_getrandmax();
    }

    public function sampleAt(int $ts, int $interval): array
    {
        $p = self::profile($ts);
        $down = 1e9 * (0.12 + 0.66 * $p) * self::rnd(0.94, 1.06);
        $up = $down * self::rnd(0.11, 0.16);

        return [
            'wan.up' => 1, 'wan.rx_bps' => $down, 'wan.tx_bps' => $up,
            'wan.rx_bytes' => $down / 8 * $interval, 'wan.tx_bytes' => $up / 8 * $interval,
            'oltport.down_bps' => $down * 0.92, 'oltport.up_bps' => $up * 0.9,
            'olt.ping_ms' => self::rnd(0.6, 1.6) + ($p > 0.85 ? 0.8 : 0), 'olt.loss_pct' => 0, 'olt.up' => 1,
            'olt.onu_online' => round(count($this->onus) * 0.962 + self::rnd(-1, 1)),
            'olt.temp_c' => 41 + 4 * $p,
            'rb.cpu' => 8 + 30 * $p + self::rnd(-3, 3), 'rb.mem_pct' => 23 + self::rnd(-1, 1),
            'pppoe.count' => (int) round(296 + 14 * $p + self::rnd(-2, 2)),
        ];
    }

    public function poll(int $interval): array
    {
        $now = time();
        $s = $this->sampleAt($now, $interval);
        $target = $s['pppoe.count'];
        while (count($this->online) > $target) {
            array_splice($this->online, mt_rand(0, count($this->online) - 1), 1);
        }
        while (count($this->online) < $target) {
            $off = array_values(array_diff(array_keys($this->users), $this->online));
            $i = $off[array_rand($off)];
            $this->users[$i]['since'] = $now;
            $this->online[] = $i;
        }
        $ws = array_sum(array_map(fn ($i) => $this->users[$i]['w'], $this->online));
        $sessions = [];
        foreach ($this->online as $i) {
            $u = $this->users[$i];
            $d = $s['wan.rx_bps'] * $u['w'] / $ws * self::rnd(0.4, 1.6);
            $up = $d * self::rnd(0.05, 0.25);
            $sessions[] = ['user' => $u['user'], 'address' => $u['address'], 'mac' => $u['mac'],
                'uptime_s' => $now - $u['since'], 'service' => 'pppoe', 'down_bps' => $d, 'up_bps' => $up,
                'down_bytes' => $d / 8 * $interval, 'up_bytes' => $up / 8 * $interval];
        }
        $rb = ['identity' => 'RB-DW-BORDA', 'board' => 'CCR2004-1G-12S+2XS', 'version' => '7.16.2',
            'uptime_s' => 41 * 86400 + $now % 86400, 'cpu' => $s['rb.cpu'], 'mem_pct' => $s['rb.mem_pct'],
            'wan_interface' => config('noc.rb.wan_interface'), 'wan_up' => true, 'link_rate' => '1Gbps', 'link_status' => 'link-ok'];

        return ['samples' => $s, 'rb' => $rb, 'sessions' => $sessions, 'onus' => $this->onus, 'temp_c' => $s['olt.temp_c'],
            'ping' => ['ms' => $s['olt.ping_ms'], 'loss' => 0.0]];
    }

    /** Cria 30 dias de histórico para o painel já abrir com gráficos. */
    public function backfill(): void
    {
        $now = time();
        $step = 120;
        \Illuminate\Support\Facades\DB::transaction(fn () => $this->backfillSamples($now, $step));
        $this->backfillEvents($now);
    }

    private function backfillSamples(int $now, int $step): void
    {
        for ($t = $now - 30 * 86400; $t < $now; $t += $step) {
            $s = $this->sampleAt($t, $step);
            if ($t > $now - 5 * 86400 && $t < $now - 5 * 86400 + 1500) { // uma queda simulada
                $s = array_merge($s, ['wan.up' => 0, 'wan.rx_bps' => 0, 'wan.tx_bps' => 0, 'wan.rx_bytes' => 0,
                    'wan.tx_bytes' => 0, 'oltport.down_bps' => 0, 'oltport.up_bps' => 0, 'pppoe.count' => 41]);
            }
            Store::writeSamples($t, $s);
        }
    }

    private function backfillEvents(int $now): void
    {
        $wan = 'Link '.config('noc.rb.wan_interface');
        foreach ([
            ['critico', $wan, 'Porta do link CAIU (sem link)', 5 * 86400],
            ['critico', 'PPPoE', 'Queda em massa: 304 → 41 sessões (87%)', 5 * 86400 - 30],
            ['ok', $wan, 'Porta do link voltou', 5 * 86400 - 1480],
            ['ok', 'PPPoE', 'Sessões voltando: 298 online', 5 * 86400 - 1500],
            ['aviso', $wan, 'Link acima de 90% da capacidade', 26.4 * 3600],
            ['ok', $wan, 'Consumo do link normalizado', 26 * 3600],
            ['aviso', config('noc.olt.name'), 'ONU 0/6:14 com sinal fraco (-28,9 dBm)', 3 * 3600],
        ] as [$lv, $src, $msg, $ago]) {
            Store::addEvent($lv, $src, $msg, (int) ($now - $ago));
        }
    }
}
