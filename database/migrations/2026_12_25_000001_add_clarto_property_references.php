<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Referencias de inmueble de CLARTO (propietario, 01/12/2026): «PR-2600001» para la cartera propia y «CL1-2600001»,
 * «CL2-…» para cada colaborador (App\Support\PropertyReferences). Se guardan y no cambian nunca; son únicas en todo el
 * panel (una referencia identifica un solo inmueble). El código del colaborador («CL1») se asigna una vez. Correlativo
 * por prefijo con un contador que se incrementa en una transacción. Los inmuebles y colaboradores que ya existan
 * reciben la suya por orden de alta; el formato anterior («RE-2026-00042») se sigue aceptando en el catálogo.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('real_estate_properties', function (Blueprint $table): void {
            $table->string('clarto_reference', 24)->nullable()->unique();
        });
        Schema::table('clarto_collaborators', function (Blueprint $table): void {
            $table->string('reference_code', 12)->nullable()->unique();
        });
        Schema::create('clarto_reference_counters', function (Blueprint $table): void {
            $table->string('prefix', 12)->primary();
            $table->unsignedBigInteger('last')->default(0);
        });

        // Existing records, in order of creation: collaborators CL1, CL2…; properties PR-… or, when a collaborator
        // brought them (imported or «aportado»), that collaborator's code.
        $next = function (string $prefix): int {
            DB::table('clarto_reference_counters')->insertOrIgnore(['prefix' => $prefix, 'last' => 0]);
            DB::table('clarto_reference_counters')->where('prefix', $prefix)->increment('last');

            return (int) DB::table('clarto_reference_counters')->where('prefix', $prefix)->value('last');
        };
        foreach (DB::table('clarto_collaborators')->whereNull('reference_code')->orderBy('id')->pluck('id') as $id) {
            DB::table('clarto_collaborators')->where('id', $id)->update(['reference_code' => 'CL'.$next('CL')]);
        }
        $codes = DB::table('clarto_collaborators')->pluck('reference_code', 'id');
        $brought = DB::table('clarto_imported_properties')->orderBy('id')->pluck('collaborator_id', 'property_id')->all()
            + DB::table('clarto_collaborator_properties')->where('relation', 'aportado')->orderBy('id')->pluck('collaborator_id', 'property_id')->all();
        // «PR-2600001»: year of creation (2 digits) + correlative of 5 per prefix that never restarts.
        foreach (DB::table('real_estate_properties')->whereNull('clarto_reference')->orderBy('id')->get(['id', 'created_at']) as $p) {
            $prefix = isset($brought[$p->id]) ? ($codes[$brought[$p->id]] ?? 'PR') : 'PR';
            $year = substr((string) ($p->created_at ?? now()), 2, 2);
            DB::table('real_estate_properties')->where('id', $p->id)->update(['clarto_reference' => sprintf('%s-%s%05d', $prefix, $year, $next($prefix))]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_reference_counters');
        Schema::table('clarto_collaborators', function (Blueprint $table): void {
            $table->dropUnique(['reference_code']);
            $table->dropColumn('reference_code');
        });
        Schema::table('real_estate_properties', function (Blueprint $table): void {
            $table->dropUnique(['clarto_reference']);
            $table->dropColumn('clarto_reference');
        });
    }
};
