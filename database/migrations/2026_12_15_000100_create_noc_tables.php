<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Séries temporais: uma linha por métrica por coleta.
        Schema::create('noc_samples', function (Blueprint $t) {
            $t->unsignedInteger('ts');
            $t->string('key', 64);
            $t->double('value');
            $t->index(['key', 'ts']);
        });

        Schema::create('noc_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('ts')->index();
            $t->string('level', 16);   // critico | aviso | ok | info
            $t->string('source', 64);
            $t->string('message', 255);
        });

        // Último estado conhecido (lista de PPPoE, ONUs, informações da RB e da OLT).
        Schema::create('noc_state', function (Blueprint $t) {
            $t->string('name', 64)->primary();
            $t->unsignedInteger('ts');
            $t->longText('data');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_samples');
        Schema::dropIfExists('noc_events');
        Schema::dropIfExists('noc_state');
    }
};
