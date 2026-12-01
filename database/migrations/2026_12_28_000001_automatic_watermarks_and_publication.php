<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proceso automático de los colaboradores (propietario, 01/12/2026: «100 % automatizado sin supervisión, tanto el alta
 * como la baja»): casilla «Publicar automáticamente» en la importación (desmarcada por defecto) y, en cada limpieza de
 * foto, dónde van las marcas de CLARTO (en el lugar de las del colaborador).
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
            $table->boolean('auto_publish')->default(false);
        });
        Schema::table('clarto_photo_cleanups', function (Blueprint $table): void {
            $table->json('placement')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clarto_photo_cleanups', function (Blueprint $table): void {
            $table->dropColumn('placement');
        });
        Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
            $table->dropColumn('auto_publish');
        });
    }
};
