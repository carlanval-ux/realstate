<?php

declare(strict_types=1);

use App\Intelligence\Data\Models\Source;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Inteligencia inmobiliaria»: shared data engine with provenance and licences (docs/clarto/inteligencia-inmobiliaria.md
 * §3, §3.1). Only new clarto_ii_* tables: the valuation tables are referenced by id, never altered (§0.1).
 *
 * Every observation (listings, their events, transactions, indicators) keeps: source, date obtained, licence,
 * provenance (observado|oficial|estimado|proyectado), simulated flag and conservar_hasta (purged daily). Market data
 * with team_id NULL is shared between companies, allowed only when the licence is the company's (§1.6).
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('clarto_ii_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('clave', 40)->unique();
            $table->string('nombre');
            $table->string('tipo_dato');                    // what it gives: anuncios, cierres, indicadores, catastro…
            $table->string('procedencia', 12);              // default provenance of its data
            $table->string('licencia')->nullable();
            $table->json('usos');                           // almacenar, mostrar_equipo, mostrar_cliente, pdf_terceros, ia, entrenamiento => si|no|pendiente
            $table->unsignedInteger('conservacion_dias')->nullable(); // null = no fixed term (or still unknown)
            $table->string('atribucion')->nullable();
            $table->string('estado', 12)->default('activa'); // activa | pendiente (licence not signed yet)
            $table->text('notas')->nullable();
            $table->timestamps();
        });

        Schema::create('clarto_ii_listings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->index();
            $table->foreignId('source_id')->constrained('clarto_ii_sources');
            $table->string('id_externo')->nullable();
            $table->string('grupo_dedup')->nullable()->index();
            $table->unsignedBigInteger('property_id')->nullable()->index(); // our own listing (real_estate_properties)
            $table->string('operacion', 10)->default('venta');               // venta | alquiler
            $table->string('tipologia', 30)->nullable();
            $table->string('estado', 12)->default('activo');                 // activo | retirado | reaparecido (never «vendido»: §3)
            $table->decimal('precio', 14, 2)->nullable();
            $table->decimal('superficie_construida', 9, 2)->nullable();
            $table->string('superficie_construida_origen', 20)->nullable();
            $table->decimal('superficie_util', 9, 2)->nullable();
            $table->string('superficie_util_origen', 20)->nullable();
            $table->decimal('superficie_catastral', 9, 2)->nullable();
            $table->string('superficie_catastral_origen', 20)->nullable();
            $table->unsignedTinyInteger('dormitorios')->nullable();
            $table->unsignedTinyInteger('banos')->nullable();
            $table->string('planta', 10)->nullable();
            $table->boolean('ascensor')->nullable();
            $table->json('atributos')->nullable();          // the rest, normalised (estado de conservación, año, extras…)
            $table->string('referencia_catastral', 20)->nullable()->index();
            $table->string('direccion')->nullable();
            $table->string('codigo_postal', 10)->nullable();
            $table->string('municipio_ine', 5)->nullable()->index();
            $table->string('distrito')->nullable();
            $table->string('barrio')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->date('publicado_en')->nullable();
            $table->date('retirado_en')->nullable();
            $this->provenance($table);
            $table->timestamps();
            $table->unique(['source_id', 'id_externo', 'team_id']);
        });

        Schema::create('clarto_ii_listing_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->index();
            $table->foreignId('listing_id')->constrained('clarto_ii_listings')->cascadeOnDelete();
            $table->string('tipo', 12);                     // alta | precio | retirada | reaparicion
            $table->date('fecha');
            $table->decimal('precio', 14, 2)->nullable();
            $table->decimal('precio_anterior', 14, 2)->nullable();
            $table->unsignedBigInteger('user_id')->nullable(); // author, for our own history (§8)
            $this->provenance($table);
            $table->timestamps();
            $table->index(['listing_id', 'tipo', 'fecha']);
        });

        Schema::create('clarto_ii_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->index();
            $table->foreignId('source_id')->constrained('clarto_ii_sources');
            $table->string('origen', 10);                   // proveedor | clarto
            $table->string('evidencia', 20);                // escritura | notarial | registral | proveedor_cierre | cierre_clarto
            $table->string('id_externo')->nullable();
            $table->foreignId('listing_id')->nullable()->constrained('clarto_ii_listings')->nullOnDelete(); // the listing it was sold from, if known
            $table->unsignedBigInteger('property_id')->nullable()->index();
            $table->unsignedBigInteger('deal_closing_id')->nullable(); // clarto_deal_closings (read, never written)
            $table->string('operacion', 10)->default('venta');
            $table->string('tipologia', 30)->nullable();
            $table->decimal('precio', 14, 2);
            $table->date('fecha_cierre');
            $table->decimal('superficie_construida', 9, 2)->nullable();
            $table->string('superficie_construida_origen', 20)->nullable();
            $table->decimal('superficie_util', 9, 2)->nullable();
            $table->string('superficie_util_origen', 20)->nullable();
            $table->decimal('superficie_catastral', 9, 2)->nullable();
            $table->string('superficie_catastral_origen', 20)->nullable();
            $table->json('atributos')->nullable();
            $table->string('referencia_catastral', 20)->nullable()->index();
            $table->string('codigo_postal', 10)->nullable();
            $table->string('municipio_ine', 5)->nullable()->index();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $this->provenance($table);
            $table->timestamps();
        });

        Schema::create('clarto_ii_indicators', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->index();
            $table->foreignId('source_id')->constrained('clarto_ii_sources');
            $table->string('indicador', 40);                // precio_m2, ipv, valor_tasado, inventario…
            $table->string('ambito', 12);                   // municipio | cp | distrito | barrio | provincia
            $table->string('ambito_codigo', 40);
            $table->string('periodo', 10);                  // 2026, 2026-Q3, 2026-11
            $table->decimal('valor', 16, 4);
            $table->string('unidad', 20)->nullable();
            $table->unsignedInteger('muestra')->nullable();
            $table->string('metodologia')->nullable();
            $this->provenance($table);
            $table->timestamps();
            $table->index(['indicador', 'ambito', 'ambito_codigo', 'periodo']);
        });

        Schema::create('clarto_ii_studies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->string('tipo', 12);                     // mercado | valoracion | inversion (D3: one table)
            $table->string('estado', 20)->default('borrador'); // borrador → calculando → para_revisar → validado → compartido; error, datos_insuficientes
            $table->string('titulo')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('parent_id')->nullable()->constrained('clarto_ii_studies')->nullOnDelete(); // previous version
            $table->unsignedBigInteger('property_id')->nullable()->index();
            $table->unsignedBigInteger('valuation_request_id')->nullable()->index(); // clarto_valuation_requests (read only)
            $table->unsignedBigInteger('market_valuation_id')->nullable()->index();  // clarto_market_valuations (read only)
            $table->json('definicion')->nullable();         // market definition: area, filters, subject
            $table->json('resultado')->nullable();
            $table->json('faltas')->nullable();             // sources that failed or were refused, and why
            $table->string('metodologia_version', 20)->nullable();
            $table->boolean('simulado')->default(false);    // used simulated provider data: never to third parties
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('validado_por')->nullable();
            $table->timestamp('validado_en')->nullable();
            $table->timestamps();
        });

        Schema::create('clarto_ii_study_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->index();
            $table->foreignId('study_id')->constrained('clarto_ii_studies')->cascadeOnDelete();
            $table->foreignId('listing_id')->nullable()->constrained('clarto_ii_listings')->nullOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained('clarto_ii_transactions')->nullOnDelete();
            $table->boolean('incluido')->default(true);
            $table->string('motivo')->nullable();           // why excluded (or manually included)
            $table->decimal('puntuacion', 6, 3)->nullable(); // similarity
            $table->json('ajustes')->nullable();
            $table->unsignedBigInteger('user_id')->nullable(); // who added or changed it
            $table->timestamps();
        });

        Schema::create('clarto_ii_usage', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->foreignId('source_id')->constrained('clarto_ii_sources');
            $table->string('mes', 7);                       // 2026-12
            $table->unsignedInteger('consultas')->default(0);
            $table->unsignedInteger('fallos')->default(0);
            $table->decimal('coste', 10, 4)->default(0);
            $table->timestamps();
            $table->unique(['team_id', 'user_id', 'source_id', 'mes']);
        });

        $now = now();
        foreach (Source::DEFAULTS as $clave => $row) {
            if (! DB::table('clarto_ii_sources')->where('clave', $clave)->exists()) {
                DB::table('clarto_ii_sources')->insert(['clave' => $clave, ...$row, 'usos' => json_encode($row['usos']), 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        foreach (['clarto_ii_usage', 'clarto_ii_study_items', 'clarto_ii_studies', 'clarto_ii_indicators', 'clarto_ii_transactions', 'clarto_ii_listing_events', 'clarto_ii_listings', 'clarto_ii_sources'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function provenance(Blueprint $table): void
    {
        $table->string('procedencia', 12);                  // observado | oficial | estimado | proyectado
        $table->timestamp('obtenido_en');
        $table->string('licencia')->nullable();             // under which licence it was obtained (the source's may change)
        $table->boolean('simulado')->default(false);
        $table->timestamp('conservar_hasta')->nullable()->index();
    }
};
