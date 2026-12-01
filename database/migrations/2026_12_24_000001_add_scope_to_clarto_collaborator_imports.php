<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Ámbito autorizado» de la importación de un colaborador (docs/clarto/importacion-colaboradores-zona.md): municipios,
 * códigos postales, provincias, operaciones, tipos y rango de precio. Vacío = todo lo que publique (como hasta ahora).
 * Un colaborador nacional que solo autoriza una zona (Grocasa: Sagunto) importa solo lo que cae dentro.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
            $table->json('scope')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
            $table->dropColumn('scope');
        });
    }
};
