<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pestaña «Portales» de la ficha del colaborador (propietario, 01/12/2026): una casilla por cada portal vinculado,
 * todas desmarcadas por defecto; el equipo marca los que el contrato permite. Sustituye a la casilla única «Puede
 * difundirse en portales externos» (clarto_collaborator_imports.portals_allowed): quien la tenía marcada conserva el
 * permiso en los portales que hay hoy (pisos.com).
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('clarto_collaborators', function (Blueprint $table): void {
            $table->json('portals')->nullable();
        });
        $today = array_keys((array) config('portales'));
        foreach (DB::table('clarto_collaborator_imports')->where('portals_allowed', true)->pluck('collaborator_id') as $id) {
            DB::table('clarto_collaborators')->where('id', $id)->update(['portals' => json_encode($today)]);
        }
        Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
            $table->dropColumn('portals_allowed');
        });
    }

    public function down(): void
    {
        Schema::table('clarto_collaborator_imports', function (Blueprint $table): void {
            $table->boolean('portals_allowed')->default(false);
        });
        foreach (DB::table('clarto_collaborators')->whereNotNull('portals')->get(['id', 'portals']) as $c) {
            if (json_decode((string) $c->portals, true) !== []) {
                DB::table('clarto_collaborator_imports')->where('collaborator_id', $c->id)->update(['portals_allowed' => true]);
            }
        }
        Schema::table('clarto_collaborators', function (Blueprint $table): void {
            $table->dropColumn('portals');
        });
    }
};
