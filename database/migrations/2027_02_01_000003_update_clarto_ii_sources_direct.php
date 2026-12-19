<?php

declare(strict_types=1);

use App\Intelligence\Data\Models\Source;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decision «only direct sources, no paid API» (owner, 19/12/2026, #221). Idempotent:
 *  - lystos: the app, consulted by hand (estado «manual»); casafari: discarded, no use allowed. Both rows are updated.
 *  - mvi, gva, valencia, manual: inserted when missing (the MVI import of block 2 may have created «mvi» already: kept).
 * Rows are never deleted, so listings, usage and imports that point at them stay valid.
 */
return new class() extends Migration
{
    private const UPDATED = ['lystos', 'casafari'];

    /** Values seeded by 2027_02_01_000001 before this decision, restored by down(). */
    private const PREVIOUS = [
        'lystos' => ['tipo_dato' => 'anuncios, comparables, catastro, valoración y datos de mercado', 'estado' => 'pendiente',
            'notas' => 'Proveedor prioritario (19/12/2026). Sus condiciones de la app prohíben almacenar sin permiso escrito: no se guarda nada hasta tener licencia.',
            'usos' => ['almacenar' => 'pendiente', 'mostrar_equipo' => 'pendiente', 'mostrar_cliente' => 'pendiente', 'pdf_terceros' => 'pendiente', 'ia' => 'pendiente', 'entrenamiento' => 'pendiente']],
        'casafari' => ['tipo_dato' => 'anuncios deduplicados, comparables e históricos', 'estado' => 'pendiente',
            'notas' => 'Conservación: mientras la cuenta esté abierta y 30 días más. Prohíbe entrenar IA.',
            'usos' => ['almacenar' => 'pendiente', 'mostrar_equipo' => 'pendiente', 'mostrar_cliente' => 'pendiente', 'pdf_terceros' => 'pendiente', 'ia' => 'pendiente', 'entrenamiento' => 'no']],
    ];

    public function up(): void
    {
        $now = now();
        foreach (Source::DIRECT_SOURCES_CHANGE as $clave) {
            $row = Source::DEFAULTS[$clave];
            $exists = DB::table('clarto_ii_sources')->where('clave', $clave)->exists();
            if ($exists && in_array($clave, self::UPDATED, true)) {
                DB::table('clarto_ii_sources')->where('clave', $clave)->update([...$row, 'usos' => json_encode($row['usos']), 'updated_at' => $now]);
            } elseif (! $exists) {
                DB::table('clarto_ii_sources')->insert(['clave' => $clave, ...$row, 'usos' => json_encode($row['usos']), 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    /** Puts lystos and casafari back as they were; the new rows stay (other blocks' data may point at them). */
    public function down(): void
    {
        foreach (self::PREVIOUS as $clave => $row) {
            DB::table('clarto_ii_sources')->where('clave', $clave)->update([...$row, 'usos' => json_encode($row['usos']), 'updated_at' => now()]);
        }
    }
};
