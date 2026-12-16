<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Alarmes (problemas) estilo Zabbix: cada ocorrência tem início, fim e reconhecimento
        Schema::create('noc_alarms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('device_id')->nullable()->index();
            $t->string('source', 120);              // nome do equipamento no momento do alarme
            $t->string('key', 60);                  // qual alerta do equipamento (wan_down, pon_1, c3_down...)
            $t->string('level', 12);                // critico | aviso
            $t->string('category', 20)->default('outros');
            $t->text('message');
            $t->unsignedInteger('started_at')->index();
            $t->unsignedInteger('resolved_at')->nullable()->index();
            $t->unsignedInteger('acked_at')->nullable();
            $t->unsignedBigInteger('acked_by')->nullable();
            $t->string('acked_by_name', 80)->nullable();
        });

        // Histórico de cada alarme: comentários, reconhecimento e quem desfez
        Schema::create('noc_alarm_notes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('alarm_id')->constrained('noc_alarms')->cascadeOnDelete();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_name', 80);
            $t->string('action', 12);               // comentario | reconheceu | desfez
            $t->text('message')->nullable();
            $t->unsignedInteger('ts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_alarm_notes');
        Schema::dropIfExists('noc_alarms');
    }
};
