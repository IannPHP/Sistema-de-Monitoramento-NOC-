<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Verificações de um host (estilo itens do Zabbix): ping, porta TCP, HTTP, SNMP...
        Schema::create('noc_checks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('device_id')->index();
            $t->string('type', 20);
            $t->string('name', 80);
            $t->json('params')->nullable();
            $t->unsignedInteger('interval_s')->default(60);
            $t->string('category', 20)->default('equipamento');   // tipo de aviso (notificações)
            $t->boolean('active')->default(true);
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
        });

        // Os tipos "porta SNMP" e "só ping" viram hosts com uma verificação.
        foreach (DB::table('noc_devices')->whereIn('type', ['snmp', 'ping'])->get() as $d) {
            $o = json_decode($d->options ?? '{}', true) ?: [];
            $isLink = ! empty($o['is_link']);
            $now = now();
            if ($d->type === 'snmp') {
                DB::table('noc_checks')->insert(['device_id' => $d->id, 'type' => 'snmp_port', 'name' => 'Porta '.($o['interface'] ?? ''),
                    'params' => json_encode(array_filter(['interface' => $o['interface'] ?? '', 'capacity_mbps' => $o['capacity_mbps'] ?? null])),
                    'interval_s' => 30, 'category' => $isLink ? 'link' : 'porta', 'created_at' => $now, 'updated_at' => $now]);
            } else {
                DB::table('noc_checks')->insert(['device_id' => $d->id, 'type' => 'ping', 'name' => 'Ping', 'params' => '{}',
                    'interval_s' => 30, 'category' => $isLink ? 'link' : 'equipamento', 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('noc_devices')->where('id', $d->id)->update(['type' => 'host', 'port' => $d->type === 'snmp' ? $d->port : 161]);
            DB::table('noc_samples')->where('key', 'like', "d{$d->id}.%")->delete();
            DB::table('noc_state')->where('name', 'like', "d{$d->id}.%")->delete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_checks');
    }
};
