<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pessoas avisadas das ocorrências (e-mail; telefone guardado para WhatsApp/SMS)
        Schema::create('noc_contacts', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('email', 190)->nullable();
            $t->string('phone', 30)->nullable();
            $t->json('events')->nullable();     // categorias de alerta que a pessoa recebe
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_contacts');
    }
};
