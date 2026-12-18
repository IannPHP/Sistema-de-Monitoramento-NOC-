<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Mapas de topologia (menu Mapas): hosts com posição, ícone e ligação com o que é monitorado, e as linhas entre eles
        Schema::create('noc_maps', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->longText('data');
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('noc_maps');
    }
};
