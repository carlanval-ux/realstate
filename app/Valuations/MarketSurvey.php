<?php

declare(strict_types=1);

namespace App\Valuations;

/**
 * The «Hoja de peritaje» (orquestacion/valoraciones/peritaje-inmobiliario.pdf) as data: every field of the paper sheet
 * with its label and block, so the form, the AI input and the PDF read the same list. Owners and the financial study
 * are personal data: they live in their own columns and never reach the AI.
 */
final class MarketSurvey
{
    public const YES_NO = ['si' => 'Sí', 'no' => 'No'];

    public const CONSERVATION = ['a_reformar' => 'A reformar', 'buen_estado' => 'Buen estado', 'reformado' => 'Reformado', 'obra_nueva' => 'Obra nueva'];

    public const TYPES = ['piso' => 'Piso', 'atico' => 'Ático', 'duplex' => 'Dúplex', 'estudio' => 'Estudio', 'casa' => 'Casa / chalet'];

    /** Multiple-choice groups of the sheet: key => [label, options]. */
    public const CHOICES = [
        'climatizacion_tipos' => ['Climatización', ['radiador' => 'Por radiador', 'conductos' => 'Conductos', 'suelo_radiante' => 'Suelo radiante', 'chimenea' => 'Chimenea', 'aire_acondicionado' => 'Aire acondicionado']],
        'puertas' => ['Puertas interiores', ['madera' => 'Madera', 'aluminio' => 'Aluminio', 'cristal' => 'Cristal']],
        'ventanas' => ['Ventanas', ['aluminio' => 'Aluminio', 'madera' => 'Madera', 'bronce' => 'Bronce', 'climalit' => 'Climalit', 'abatible' => 'Abatible', 'persianas_electricas' => 'Persianas eléctricas', 'rejas' => 'Rejas']],
        'puerta_principal' => ['Puerta principal', ['madera' => 'Madera', 'blindada' => 'Blindada', 'hierro' => 'Hierro']],
        'suelo' => ['Suelo', ['marmol' => 'Mármol', 'parquet' => 'Parquet', 'ceramica' => 'Cerámica', 'gres' => 'Gres', 'granito' => 'Granito', 'tarima_flotante' => 'Tarima flotante', 'terrazo' => 'Terrazo']],
    ];

    /** Single-choice fields: key => [label, options]. */
    public const SELECTS = [
        'climatizacion' => ['Climatización', self::YES_NO],
        'vpo' => ['VPO', self::YES_NO],
        'llaves' => ['Llaves en la agencia', self::YES_NO],
        'habitado' => ['Habitado', self::YES_NO],
        'salon' => ['Salón', ['independiente' => 'Independiente', 'de_paso' => 'De paso']],
        'amueblado' => ['Amueblado', ['si' => 'Sí', 'no' => 'No', 'negociable' => 'Negociable']],
        'reforma' => ['Reforma', self::YES_NO],
        'ascensor' => ['Ascensor', ['si' => 'Sí', 'no' => 'No', 'dos' => 'Dos ascensores']],
        'trastero' => ['Trastero', self::YES_NO],
        'piscina' => ['Piscina', ['no' => 'No', 'propia' => 'Propia', 'comunitaria' => 'Comunitaria']],
        'hipoteca' => ['Hipoteca', self::YES_NO],
        'escritura' => ['Escritura', self::YES_NO],
        'cedula' => ['Cédula de habitabilidad', self::YES_NO],
        'cee' => ['Certificado energético (CEE)', ['no' => 'No tiene', 'A' => 'A', 'B' => 'B', 'C' => 'C', 'D' => 'D', 'E' => 'E', 'F' => 'F', 'G' => 'G', 'en_tramite' => 'En trámite']],
        'conservacion' => ['Estado de conservación', self::CONSERVATION],
        'vende_para_comprar' => ['¿Vende para comprar?', self::YES_NO],
    ];

    /** Numeric fields: key => [label, unit]. */
    public const NUMBERS = [
        'plantas_edificio' => ['Altura del edificio (plantas)', ''],
        'vecinos' => ['Totalidad de vecinos', ''],
        'ano_construccion' => ['Año de construcción', ''],
        'area_exterior_m2' => ['Área exterior', 'm²'],
        'superficie_util_m2' => ['Superficie útil', 'm²'],
        'superficie_construida_m2' => ['Superficie construida', 'm²'],
        'terraza_m2' => ['Terraza', 'm²'],
        'dorm_dobles_ext' => ['Dormitorios dobles exteriores', ''],
        'dorm_dobles_int' => ['Dormitorios dobles interiores', ''],
        'dorm_ind_ext' => ['Dormitorios individuales exteriores', ''],
        'dorm_ind_int' => ['Dormitorios individuales interiores', ''],
        'banos_ext' => ['Baños exteriores', ''],
        'banos_int' => ['Baños interiores', ''],
        'aseos_ext' => ['Aseos exteriores', ''],
        'aseos_int' => ['Aseos interiores', ''],
        'armarios' => ['Armarios empotrados', ''],
        'ano_reforma' => ['Año de la reforma', ''],
        'trastero_m2' => ['Trastero', 'm²'],
        'comunidad_eur' => ['Comunidad', '€/mes'],
        'ibi_eur' => ['IBI', '€/año'],
        'derrama_eur' => ['Derrama', '€'],
        'deuda_hipoteca_eur' => ['Deuda hipotecaria', '€'],
        'expectativa_precio_eur' => ['Expectativa de precio del propietario', '€'],
    ];

    /** Free-text fields: key => label. */
    public const TEXTS = [
        'descripcion' => 'Descripción',
        'terraza_ubicacion' => 'Terraza en',
        'armarios_ubicacion' => 'Armarios empotrados en',
        'reforma_detalles' => 'Detalles de la reforma',
        'plaza_garaje' => 'Número de plaza de garaje',
        'ite' => 'ITE (inspección técnica del edificio)',
        'motivo_venta' => 'Motivo de venta',
        'que_compra' => '¿Qué compra?',
        'proxima_cita' => 'Próxima cita para entregar la valoración',
        'orientacion_vistas' => 'Orientación y vistas',
        'observaciones' => 'Observaciones del perito',
    ];

    /** Kitchen options of the sheet (single choice). */
    public const KITCHEN = ['exterior' => 'Exterior', 'interior' => 'Interior', 'americana' => 'Americana', 'office' => 'Con office'];

    /** Fields the AI never receives (personal or the client's own negotiation position stays visible to the auditor only). */
    public const NOT_FOR_AI = ['proxima_cita', 'vende_para_comprar', 'que_compra', 'deuda_hipoteca_eur', 'hipoteca'];

    /**
     * The survey as «label: value» lines with the values in words (PDF, AI input, internal sheet). Empty fields are left out.
     *
     * @param  array<string, mixed>  $survey
     * @return array<string, string> key => «Label: value»
     */
    public static function readable(array $survey, bool $forAi = false): array
    {
        $out = [];
        foreach ($survey as $key => $value) {
            if ($value === null || $value === '' || $value === [] || ($forAi && in_array($key, self::NOT_FOR_AI, true))) {
                continue;
            }
            $label = self::label((string) $key);
            if ($label === null) {
                continue;
            }
            $out[$key] = $label.': '.self::value((string) $key, $value);
        }

        return $out;
    }

    public static function label(string $key): ?string
    {
        return match (true) {
            isset(self::CHOICES[$key]) => self::CHOICES[$key][0],
            isset(self::SELECTS[$key]) => self::SELECTS[$key][0],
            isset(self::NUMBERS[$key]) => self::NUMBERS[$key][0],
            isset(self::TEXTS[$key]) => self::TEXTS[$key],
            $key === 'cocina_tipo' => 'Cocina',
            $key === 'garaje' => 'Garaje',
            $key === 'exterior' => 'Vivienda exterior',
            default => null,
        };
    }

    public static function value(string $key, mixed $value): string
    {
        if (isset(self::CHOICES[$key])) {
            return implode(', ', array_map(fn ($v): string => self::CHOICES[$key][1][$v] ?? (string) $v, (array) $value));
        }
        if (isset(self::SELECTS[$key])) {
            return self::SELECTS[$key][1][$value] ?? (string) $value;
        }
        if (isset(self::NUMBERS[$key])) {
            $unit = self::NUMBERS[$key][1];

            return (str_ends_with($key, '_eur') ? number_format((float) $value, 0, ',', '.') : rtrim(rtrim(number_format((float) $value, 1, ',', '.'), '0'), ',')).($unit !== '' ? ' '.$unit : '');
        }
        if ($key === 'cocina_tipo') {
            return self::KITCHEN[$value] ?? (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }

        return trim((string) $value);
    }
}
