<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A data source and its licence (clarto_ii_sources, §6): what it gives, default provenance, permitted uses, retention
 * and attribution. The engine asks allows() before storing a datum, showing it, putting it in a PDF for a third party
 * or sending it to the AI. Only «si» allows: «pendiente» (licence not signed) and «no» refuse.
 *
 * @property string $clave
 * @property array<string, string> $usos
 */
final class Source extends Model
{
    public const USES = ['almacenar', 'mostrar_equipo', 'mostrar_cliente', 'pdf_terceros', 'ia', 'entrenamiento'];

    private const PENDING = ['almacenar' => 'pendiente', 'mostrar_equipo' => 'pendiente', 'mostrar_cliente' => 'pendiente', 'pdf_terceros' => 'pendiente', 'ia' => 'pendiente', 'entrenamiento' => 'pendiente'];

    /**
     * Seeded by migration 2027_02_01_000001 (what is verified today, §6 and the providers' research of 19/12/2026).
     * Providers stay «pendiente» until their licence is signed; the administrator updates a row when it is.
     *
     * @var array<string, array<string, mixed>>
     */
    public const DEFAULTS = [
        'clarto' => ['nombre' => 'CLARTO', 'tipo_dato' => 'cartera, cierres y comparables propios', 'procedencia' => 'observado', 'licencia' => 'propia', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => null, 'notas' => null,
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'si', 'entrenamiento' => 'si']],
        'catastro' => ['nombre' => 'Catastro (Sede Electrónica)', 'tipo_dato' => 'datos catastrales', 'procedencia' => 'oficial', 'licencia' => 'datos no protegidos, citando a la DGC', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => 'Dirección General del Catastro', 'notas' => 'Uso comercial pendiente de confirmar.',
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'pendiente', 'ia' => 'si', 'entrenamiento' => 'no']],
        'mivau' => ['nombre' => 'MIVAU (valor tasado)', 'tipo_dato' => 'indicadores', 'procedencia' => 'oficial', 'licencia' => 'reutilización autorizada (Ley 37/2007)', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => 'Ministerio de Vivienda y Agenda Urbana', 'notas' => null,
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'si', 'entrenamiento' => 'si']],
        'ine' => ['nombre' => 'INE', 'tipo_dato' => 'indicadores y municipios', 'procedencia' => 'oficial', 'licencia' => 'CC BY 4.0', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => 'Instituto Nacional de Estadística', 'notas' => null,
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'si', 'entrenamiento' => 'si']],
        'notariado' => ['nombre' => 'Portal Estadístico del Notariado', 'tipo_dato' => 'cierres agregados', 'procedencia' => 'oficial', 'licencia' => 'uso personal; bases de datos comerciales solo con autorización del CGN', 'estado' => 'pendiente', 'conservacion_dias' => null, 'atribucion' => 'Consejo General del Notariado', 'notas' => 'Apagado hasta tener autorización.',
            'usos' => ['almacenar' => 'no', 'mostrar_equipo' => 'no', 'mostrar_cliente' => 'no', 'pdf_terceros' => 'no', 'ia' => 'no', 'entrenamiento' => 'no']],
        'registradores' => ['nombre' => 'Registradores (datos abiertos)', 'tipo_dato' => 'indicadores agregados', 'procedencia' => 'oficial', 'licencia' => 'ODbL 1.0', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => 'Colegio de Registradores', 'notas' => 'Solo contexto provincial.',
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'si', 'entrenamiento' => 'no']],
        'lystos' => ['nombre' => 'Lystos', 'tipo_dato' => 'anuncios, comparables, catastro, valoración y datos de mercado', 'procedencia' => 'observado', 'licencia' => null, 'estado' => 'pendiente', 'conservacion_dias' => null, 'atribucion' => 'Lystos', 'notas' => 'Proveedor prioritario (19/12/2026). Sus condiciones de la app prohíben almacenar sin permiso escrito: no se guarda nada hasta tener licencia.',
            'usos' => self::PENDING],
        'idealista' => ['nombre' => 'idealista/data', 'tipo_dato' => 'anuncios, valoración, métricas y cierres notariales', 'procedencia' => 'observado', 'licencia' => null, 'estado' => 'pendiente', 'conservacion_dias' => null, 'atribucion' => 'idealista/data', 'notas' => null,
            'usos' => self::PENDING],
        'casafari' => ['nombre' => 'CASAFARI', 'tipo_dato' => 'anuncios deduplicados, comparables e históricos', 'procedencia' => 'observado', 'licencia' => null, 'estado' => 'pendiente', 'conservacion_dias' => null, 'atribucion' => 'CASAFARI', 'notas' => 'Conservación: mientras la cuenta esté abierta y 30 días más. Prohíbe entrenar IA.',
            'usos' => ['almacenar' => 'pendiente', 'mostrar_equipo' => 'pendiente', 'mostrar_cliente' => 'pendiente', 'pdf_terceros' => 'pendiente', 'ia' => 'pendiente', 'entrenamiento' => 'no']],
    ];

    protected $table = 'clarto_ii_sources';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['usos' => 'array', 'conservacion_dias' => 'integer'];
    }

    public static function key(string $clave): ?self
    {
        return self::query()->where('clave', $clave)->first();
    }

    /** Is this use permitted by the source's licence? Only «si» allows. */
    public function allows(string $use): bool
    {
        return ($this->usos[$use] ?? 'no') === 'si';
    }
}
