<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files a person of the team exported from a manual consultation (the MVI of the Registradores, #219) and imported:
 * the original is kept on the private disk with its sha256, who imported it, when, the consultation date and the
 * summary. The same file imported twice by a team is one row (and its witnesses are not duplicated).
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ii_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('fuente', 20);                  // mvi
            $table->string('nombre');                      // the file name as uploaded
            $table->char('sha256', 64);
            $table->string('ruta');                        // on the local (private) disk
            $table->date('consultado_en');                 // the day of the manual consultation
            $table->unsignedInteger('importadas')->default(0);
            $table->unsignedInteger('repetidas')->default(0);
            $table->unsignedInteger('rechazadas')->default(0);
            $table->json('rechazos')->nullable();          // [{fila, motivo}]
            $table->timestamps();
            $table->unique(['team_id', 'fuente', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_ii_imports');
    }
};
