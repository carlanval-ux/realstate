<?php

declare(strict_types=1);

use App\Intelligence\Data\Models\Source;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Importers of direct official sources (#220):
 *  - clarto_ii_areas: official neighbourhoods and districts (València's open data) with their polygons, so a study can be
 *    delimited by them (point in polygon in PHP, D7). Shared by every company.
 *  - clarto_ii_source_runs: every run of an importer, good or failed («fuente caída»), with its message and counts.
 *  - gva and valencia in clarto_ii_sources: their licence is verified now (CC BY 4.0, both portals), so their uses are
 *    allowed with attribution. Only those two rows are touched; down() puts them back as pending.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ii_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_id')->constrained('clarto_ii_sources');
            $table->char('municipio_ine', 5);
            $table->string('tipo', 10);                     // distrito | barrio
            $table->string('codigo', 10);                   // the city's code: distrito «09», barrio «093» (district + barrio)
            $table->string('nombre');
            $table->string('distrito', 10)->nullable();     // a barrio's district code
            $table->json('geometria');                      // GeoJSON MultiPolygon, [lng, lat] (WGS 84)
            $table->decimal('lat_min', 10, 7);
            $table->decimal('lat_max', 10, 7);
            $table->decimal('lng_min', 10, 7);
            $table->decimal('lng_max', 10, 7);
            $table->date('obtenido_en');
            $table->timestamps();
            $table->unique(['municipio_ine', 'tipo', 'codigo']);
        });

        Schema::create('clarto_ii_source_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_id')->constrained('clarto_ii_sources');
            $table->string('comando', 60);
            $table->string('estado', 10);                   // ok | caida
            $table->text('mensaje')->nullable();
            $table->unsignedInteger('nuevas')->default(0);
            $table->unsignedInteger('actualizadas')->default(0);
            $table->unsignedInteger('sin_cambios')->default(0);
            $table->string('datos_hasta', 10)->nullable();  // last period read
            $table->timestamps();
            $table->index(['source_id', 'created_at']);
        });

        foreach (['gva', 'valencia'] as $clave) {
            $row = Source::DEFAULTS[$clave];
            DB::table('clarto_ii_sources')->updateOrInsert(['clave' => $clave], [...$row, 'usos' => json_encode($row['usos']), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clarto_ii_source_runs');
        Schema::dropIfExists('clarto_ii_areas');
        $pending = json_encode(array_fill_keys(Source::USES, 'pendiente'));
        DB::table('clarto_ii_sources')->where('clave', 'gva')->update(['licencia' => null, 'estado' => 'pendiente', 'usos' => $pending, 'tipo_dato' => 'fianzas de alquiler y viviendas turísticas', 'notas' => 'Licencia a registrar con su importador (#220).']);
        DB::table('clarto_ii_sources')->where('clave', 'valencia')->update(['licencia' => null, 'estado' => 'pendiente', 'usos' => $pending, 'notas' => 'Licencia a registrar con su importador.']);
    }
};
