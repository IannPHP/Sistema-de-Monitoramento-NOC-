<?php

namespace App\Services\Noc;

use App\Models\Device;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ciclo de coleta: lê os equipamentos ativos do banco a cada ciclo
 * (mudanças feitas na administração valem sem reiniciar) e chama o coletor de cada um.
 * Roda em loop no container "coletor" (php artisan noc:coletar).
 */
class Monitor
{
    /** @var array<int, array{fp: string, runner: Runner}> */
    private array $runners = [];

    /** Quando este coletor começou a rodar (para não fechar alarmes logo depois de reiniciar). */
    private int $startedAt;

    public function __construct()
    {
        $this->startedAt = time();
    }

    public function notify(string $level, string $source, string $message, string $category = 'outros', array $details = [], ?Device $device = null): void
    {
        Store::addEvent($level, $source, $message);
        Notifier::alarm($level, $category, $source, $message, $details);
        Log::info("[{$level}] {$source}: {$message}");
        $a = config('noc.alerts');
        // queda de cada cliente PPPoE fica só na tela de alarmes e no e-mail de quem escolheu esse aviso
        if ($a['telegram_token'] && $a['telegram_chat_id'] && $level !== 'info' && $category !== 'pppoe_cliente') {
            $icon = ['desastre' => '🔴', 'critico' => '🟠', 'atencao' => '🟡', 'ok' => '🟢'][$level] ?? '';
            try {
                Http::timeout(10)->asForm()->post("https://api.telegram.org/bot{$a['telegram_token']}/sendMessage", [
                    'chat_id' => $a['telegram_chat_id'],
                    'text' => "{$icon} ".config('noc.client_name')." · {$source}\n{$message}",
                ]);
            } catch (Throwable $e) {
                Log::warning('Falha ao enviar alerta no Telegram: '.$e->getMessage());
            }
        }
    }

    /**
     * Na primeira vez, cria os equipamentos a partir do .env (RB_HOST, OLT_HOST),
     * para quem já usava a configuração antiga.
     */
    public static function seedFromEnv(): void
    {
        if (Device::query()->exists()) {
            return;
        }
        $rb = config('noc.rb');
        if ($rb['host']) {
            Device::create([
                'name' => 'RB '.config('noc.client_name'), 'type' => 'mikrotik', 'host' => $rb['host'], 'port' => $rb['port'],
                'username' => $rb['user'], 'password' => $rb['password'],
                'options' => ['wan_interface' => $rb['wan_interface'], 'wan_capacity_mbps' => $rb['wan_capacity_mbps'],
                    'olt_interface' => $rb['olt_interface']],
            ]);
        }
        $olt = config('noc.olt');
        if ($olt['host']) {
            Device::create([
                'name' => $olt['name'], 'type' => 'hioso', 'host' => $olt['host'], 'port' => $olt['port'],
                'username' => $olt['user'], 'password' => $olt['password'], 'enable_password' => $olt['enable_password'],
                'options' => ['pons' => implode(',', $olt['pons']), 'poll_seconds' => $olt['poll_seconds'], 'weak_dbm' => $olt['weak_dbm']],
            ]);
        }
    }

    public function tick(): void
    {
        $now = time();
        \App\Models\AlarmRule::forget();   // mudanças na Administração valem no próximo ciclo
        $devices = Device::where('active', true)->get();
        $seen = [];
        foreach ($devices as $d) {
            $seen[$d->id] = true;
            $fp = $d->fingerprint();
            if (! isset($this->runners[$d->id]) || $this->runners[$d->id]['fp'] !== $fp) {
                isset($this->runners[$d->id]) && $this->runners[$d->id]['runner']->close();
                $runner = match ($d->type) {
                    'mikrotik' => new MikrotikRunner($d, $this),
                    'hioso' => new HiosoRunner($d, $this),
                    'host' => new HostRunner($d, $this),
                    default => null,
                };
                if (! $runner) {
                    continue;
                }
                $this->runners[$d->id] = ['fp' => $fp, 'runner' => $runner];
            }
            try {
                $this->runners[$d->id]['runner']->tick($now);
            } catch (Throwable $e) {
                $this->runners[$d->id]['runner']->failed($e);
            }
        }
        // equipamentos removidos ou desativados
        foreach (array_diff_key($this->runners, $seen) as $id => $r) {
            $r['runner']->close();
            unset($this->runners[$id]);
        }
        $alerts = [];
        foreach ($this->runners as $r) {
            array_push($alerts, ...$r['runner']->alerts());
        }
        Store::setState('alerts', $alerts, $now);
        Alarms::sync($alerts, $now, $this->startedAt);
    }

    public function run(): never
    {
        self::seedFromEnv();
        $lastPrune = 0;
        while (true) {
            $start = microtime(true);
            try {
                $this->tick();
            } catch (Throwable $e) {
                Log::error('Erro no ciclo de coleta: '.$e->getMessage());
            }
            if ($start - $lastPrune > 3600) {
                Store::prune(config('noc.retention_days'));
                $lastPrune = $start;
            }
            $sleep = config('noc.poll_seconds') - (microtime(true) - $start);
            usleep((int) max(1, $sleep) * 1_000_000);
        }
    }
}
