<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Consumo somado por dia (fuso do painel), para os relatórios.
        // kind = link (porta do link da RB) | cliente (login PPPoE)
        Schema::create('noc_usage', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('device_id');
            $t->string('day', 10);            // AAAA-MM-DD
            $t->string('kind', 10);
            $t->string('name', 120);
            $t->unsignedBigInteger('down')->default(0);   // bytes recebidos pelo cliente / pelo link
            $t->unsignedBigInteger('up')->default(0);     // bytes enviados
            $t->unsignedInteger('seconds')->default(0);   // tempo online somado (clientes)
            $t->unique(['device_id', 'day', 'kind', 'name']);
            $t->index(['device_id', 'kind', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_usage');
    }
};
