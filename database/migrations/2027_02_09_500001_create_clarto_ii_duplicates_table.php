<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Inteligencia inmobiliaria», phase 2 (#205): the same property or sale arriving by several ways (manual comparable,
 * MVI, own inventory, imported stock, own closings). Records are joined, never deleted nor changed: one row per pair,
 * per team, with its score and criteria. «unido» counts the pair as one property; «posible» waits for a person;
 * «separado» is a person's «not the same» (or an undone join), which automatic matching never overrides.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ii_duplicates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->string('registro_a', 40);               // listing:12 | transaction:7, the smaller of the pair
            $table->string('registro_b', 40);
            $table->string('estado', 10);                   // unido | posible | separado
            $table->string('origen', 12);                   // automatico | manual
            $table->unsignedTinyInteger('puntuacion');
            $table->json('criterios');
            $table->string('version', 20);
            $table->unsignedBigInteger('user_id')->nullable(); // who joined or separated it by hand
            $table->string('motivo')->nullable();
            $table->timestamps();
            $table->unique(['team_id', 'registro_a', 'registro_b']);
            $table->index(['team_id', 'registro_b']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_ii_duplicates');
    }
};
