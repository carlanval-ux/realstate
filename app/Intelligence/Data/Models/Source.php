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

    private const NONE = ['almacenar' => 'no', 'mostrar_equipo' => 'no', 'mostrar_cliente' => 'no', 'pdf_terceros' => 'no', 'ia' => 'no', 'entrenamiento' => 'no'];

    /** Sources brought in or changed by the decision «only direct sources, no paid API» (19/12/2026, #221). */
    public const DIRECT_SOURCES_CHANGE = ['lystos', 'casafari', 'mvi', 'gva', 'valencia', 'manual'];

    /**
     * Seeded by migration 2027_02_01_000001 and, for DIRECT_SOURCES_CHANGE, by 2027_02_01_000003 (what is verified
     * today, §0 and §6). Sources stay «pendiente» until their licence is verified; the administrator updates a row then.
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
        'lystos' => ['nombre' => 'Lystos', 'tipo_dato' => 'aplicación, consulta manual (sin API)', 'procedencia' => 'observado', 'licencia' => null, 'estado' => 'manual', 'conservacion_dias' => null, 'atribucion' => 'Lystos', 'notas' => 'Sin API (19/12/2026: solo fuentes directas). El equipo la consulta a mano y lo que usa entra como comparable manual citando «Lystos». Sus condiciones prohíben almacenar sin permiso escrito.',
            'usos' => self::PENDING],
        'idealista' => ['nombre' => 'idealista/data', 'tipo_dato' => 'anuncios, valoración, métricas y cierres notariales', 'procedencia' => 'observado', 'licencia' => null, 'estado' => 'pendiente', 'conservacion_dias' => null, 'atribucion' => 'idealista/data', 'notas' => null,
            'usos' => self::PENDING],
        'casafari' => ['nombre' => 'CASAFARI', 'tipo_dato' => 'anuncios deduplicados, comparables e históricos', 'procedencia' => 'observado', 'licencia' => null, 'estado' => 'descartada', 'conservacion_dias' => null, 'atribucion' => 'CASAFARI', 'notas' => 'Descartada (19/12/2026): sin APIs de pago.',
            'usos' => self::NONE],
        'mvi' => ['nombre' => 'MVI – Colegio de Registradores', 'tipo_dato' => 'testigos de compraventas inscritas (consulta manual)', 'procedencia' => 'oficial', 'licencia' => 'Certificado personal de quien consulta: uso interno y citado en documentos, sin publicar la base.', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => 'MVI – Colegio de Registradores', 'notas' => 'Se consulta a mano y se importa el fichero que exporta el MVI (#219).',
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'pendiente', 'entrenamiento' => 'no']],
        'gva' => ['nombre' => 'Generalitat Valenciana (datos abiertos)', 'tipo_dato' => 'fianzas de alquiler y viviendas turísticas', 'procedencia' => 'oficial', 'licencia' => 'CC BY 4.0 (Portal de Dades Obertes de la Generalitat)', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => 'Generalitat Valenciana · Portal de Dades Obertes (dadesobertes.gva.es)', 'notas' => 'Registro de Fianzas de Arrendamientos Urbanos y Registro de Turismo de la Comunitat Valenciana. Reutilización comercial permitida citando la fuente (#220).',
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'si', 'entrenamiento' => 'si']],
        'valencia' => ['nombre' => 'Ajuntament de València (datos abiertos)', 'tipo_dato' => 'barrios y distritos oficiales', 'procedencia' => 'oficial', 'licencia' => 'CC BY 4.0 (Portal de datos abiertos del Ajuntament de València)', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => 'Ajuntament de València · Geoportal (opendata.vlci.valencia.es)', 'notas' => 'Polígonos de barrios y distritos para delimitar estudios (#220). Reutilización comercial permitida citando la fuente.',
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'si', 'entrenamiento' => 'si']],
        'manual' => ['nombre' => 'Comparables manuales', 'tipo_dato' => 'comparables añadidos a mano por el equipo, cada uno con su fuente, fecha y autor', 'procedencia' => 'observado', 'licencia' => 'propia (cada comparable cita su fuente)', 'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => null, 'notas' => 'Lo apuntado desde la aplicación de Lystos se cita como «Lystos».',
            'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'si', 'entrenamiento' => 'no']],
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
