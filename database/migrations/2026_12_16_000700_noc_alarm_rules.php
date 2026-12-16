<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // O que alarma e com qual classe (Atenção, Crítico, Desastre). Sem linha = padrão do sistema.
        Schema::create('noc_alarm_rules', function (Blueprint $t) {
            $t->string('code', 40)->primary();
            $t->boolean('active')->default(true);
            $t->string('level', 12);
            $t->timestamps();
        });
        // classe própria de uma verificação de host (vazio = a da regra; "off" = não alarma)
        Schema::table('noc_checks', function (Blueprint $t) {
            $t->string('severity', 12)->nullable();
        });
        // as classes antigas viram as novas
        DB::table('noc_alarms')->where('level', 'aviso')->update(['level' => 'atencao']);
        DB::table('noc_events')->where('level', 'aviso')->update(['level' => 'atencao']);
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_alarm_rules');
        Schema::table('noc_checks', fn (Blueprint $t) => $t->dropColumn('severity'));
    }
};
