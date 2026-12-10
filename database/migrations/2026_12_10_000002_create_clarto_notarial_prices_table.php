<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Notariado sale prices (€/m²) by municipality and postcode: knowledge source of the valuations (App\Valuations\NotarialPrices). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_notarial_prices', function (Blueprint $table): void {
            $table->id();
            $table->string('provincia', 2);
            $table->string('ine', 5)->nullable()->index();
            $table->string('municipio', 120)->default('');
            $table->string('municipio_clave', 120)->default('')->index();
            $table->string('codigo_postal', 5)->default('')->index();   // '' = the whole municipality
            $table->string('tipo_vivienda', 10)->default('todas');       // todas | piso | casa
            $table->decimal('eur_m2', 10, 2);
            $table->unsignedInteger('operaciones')->nullable();
            $table->string('periodo', 120);
            $table->date('periodo_fin');
            $table->string('origen', 255);
            $table->timestamp('importado_at');
            $table->unique(['provincia', 'municipio_clave', 'codigo_postal', 'tipo_vivienda', 'periodo_fin'], 'clarto_notarial_prices_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_notarial_prices');
    }
};
