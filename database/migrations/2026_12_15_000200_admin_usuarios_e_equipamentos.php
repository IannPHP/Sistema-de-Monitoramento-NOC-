<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Papel de cada login: admin | tecnico | visualizador
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 20)->default('visualizador');
            $t->boolean('active')->default(true);
        });
        // quem já existia (o dono do painel) vira administrador
        DB::table('users')->update(['role' => 'admin']);

        // Equipamentos monitorados (RB MikroTik, OLT Hioso...)
        Schema::create('noc_devices', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('type', 20);           // mikrotik | hioso
            $t->string('host', 255);
            $t->unsignedInteger('port');
            $t->string('username', 120)->nullable();
            $t->text('password')->nullable();         // criptografada (APP_KEY)
            $t->text('enable_password')->nullable();  // criptografada (APP_KEY)
            $t->json('options')->nullable();          // interface do link, PONs, comandos...
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        // As métricas passam a ser separadas por equipamento (chave "d<id>.").
        // O histórico antigo, sem equipamento, é descartado.
        DB::table('noc_samples')->delete();
        DB::table('noc_state')->delete();
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_devices');
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn(['role', 'active']);
        });
    }
};
