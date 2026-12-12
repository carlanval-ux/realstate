<?php

declare(strict_types=1);

namespace App\Valuations;

/**
 * «Ficha de la solicitud»: everything the client gave in the valuation form (contact, dwelling, consents, origin), what
 * Catastro confirmed and how the calculation ended, labelled for a person. The same rows feed the panel's «Inmueble»
 * tab and the internal PDF the person in charge of valuations receives (ValuationTeamNotice) to prepare the valuation
 * by hand and call the seller. Internal document: never sent to the client.
 */
final class ValuationDossier
{
    private const CONTACT = [
        'nombre' => 'Nombre', 'email' => 'Correo', 'telefono' => 'Teléfono', 'canal' => 'Prefiere que le contacten por',
        'franja' => 'Franja horaria', 'plazo_venta' => 'Plazo de venta', 'relacion' => 'Relación con el inmueble', 'comentario' => 'Comentario',
    ];

    /** First line of the dwelling (and of the notice to the person in charge) when Catastro did not confirm it. */
    public const SIN_CATASTRO = 'Sin confirmar en Catastro: pedirle la referencia catastral al llamar';

    private const PROPERTY = [
        'direccion_confirmada' => 'Dirección', 'municipio' => 'Municipio', 'municipio_ine' => 'Municipio oficial (INE)', 'municipio_escrito' => 'Escrito por el cliente',
        'codigo_postal' => 'Código postal', 'provincia' => 'Provincia',
        'rc' => 'Referencia catastral', 'confirmado_por_usuario' => 'Dirección confirmada por el cliente', 'tipo' => 'Tipo',
        'superficie_construida_m2' => 'Superficie construida (m²)', 'superficie_util_m2' => 'Superficie útil (m²)',
        'incluye_elementos_comunes' => 'La construida incluye zonas comunes', 'dormitorios' => 'Dormitorios', 'banos' => 'Baños',
        'planta' => 'Planta', 'ascensor' => 'Ascensor', 'exterior' => 'Exterior', 'terraza_m2' => 'Terraza (m²)', 'garaje' => 'Garaje',
        'trastero' => 'Trastero', 'conservacion' => 'Estado de conservación', 'ano_construccion' => 'Año de construcción',
        'en_venta' => '¿Ya está en venta?', 'ocupacion' => 'Ocupación',
    ];

    private const VALUES = [
        'canal' => ['email' => 'Correo', 'telefono' => 'Teléfono', 'whatsapp' => 'WhatsApp'],
        'plazo_venta' => GhlValuationSync::PLAZOS,
        'relacion' => GhlValuationSync::RELACIONES,
        'tipo' => ['piso' => 'Piso', 'casa' => 'Casa', 'atico' => 'Ático', 'duplex' => 'Dúplex', 'estudio' => 'Estudio', 'local' => 'Local', 'otro' => 'Otro'],
        'garaje' => ['incluido' => 'Incluido', 'opcional' => 'Opcional (aparte)', 'no' => 'No'],
        'conservacion' => ['a_reformar' => 'A reformar', 'buen_estado' => 'Buen estado', 'reformado' => 'Reformado', 'obra_nueva' => 'Obra nueva'],
        'en_venta' => ['no' => 'No, sin anunciar', 'propietario' => 'Anunciado por su cuenta', 'por_su_cuenta' => 'Anunciado por su cuenta', 'agencia' => 'Con otra agencia'],
        'ocupacion' => ['propietario' => 'Vive el propietario', 'habitual' => 'Vivienda habitual', 'vacia' => 'Vacía', 'alquilada' => 'Alquilada'],
    ];

    /**
     * Labelled sections: «Cliente», «Inmueble», «Catastro», «Consentimientos y origen», «Resultado del cálculo».
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public static function sections(ValuationRequest $request): array
    {
        $contact = (array) $request->contact;
        $property = (array) $request->property;
        if (filled($property['municipio_ine'] ?? null)) {   // «Sagunto/Sagunt (46220)» in place of the bare name
            $property['municipio_ine'] = trim(Municipalities::label($property['municipio'] ?? '', $property['municipio_ine']).' ('.$property['municipio_ine'].')');
            unset($property['municipio']);
        }
        $run = $request->currentRun;
        $result = (array) ($run?->result ?? []);
        $eur = fn ($v): string => $v === null ? '—' : number_format((float) $v, 0, ',', '.').' €';

        $catastro = (array) $request->catastro;
        if (filled($catastro['municipio'] ?? null)) {   // the INE's name, also for requests saved with Catastro's capitals
            $catastro['municipio'] = Municipalities::label($catastro['municipio'], $catastro['municipio_ine'] ?? null);
        }
        $catastro = collect($catastro)->except(['subject'])->filter(fn ($v) => $v !== null && $v !== '' && ! is_array($v))
            ->map(fn ($v, $k): array => [ucfirst(str_replace('_', ' ', (string) $k)), self::value((string) $k, $v)])->values()->all();
        $consent = (array) ($request->consent['comercial'] ?? []);
        $origin = (array) $request->attribution;

        $resultRows = $run === null ? [['Estado', 'Sin calcular']] : array_values(array_filter([
            ['Estado', __('clarto.valoraciones.estados.'.$run->status).' · cálculo n.º '.$run->number.' · '.$run->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i')],
            $run->status === 'estimada' ? ['Precio estimado', $eur($result['precio_central'] ?? null).' ('.$eur($result['intervalo']['min'] ?? null).' – '.$eur($result['intervalo']['max'] ?? null).')'] : null,
            ! empty($result['fiabilidad_limitada']) ? ['Aviso al cliente', 'Primera orientación: su localidad tiene pocos datos; se le ofrece una valoración precisa sin compromiso.'] : null,
            filled($run->message) ? ['Motivo', (string) $run->message] : null,
            filled($request->last_error) ? ['Error', (string) $request->last_error] : null,
        ]));

        return array_filter([
            'Cliente' => self::rows($contact, self::CONTACT),
            'Inmueble' => [...(self::confirmed($request) ? [] : [['Aviso', self::SIN_CATASTRO]]), ...self::rows($property, self::PROPERTY)],
            'Catastro' => $catastro,
            'Consentimientos y origen' => array_values(array_filter([
                $consent !== [] ? ['Comunicaciones comerciales', 'correo: '.(($consent['email'] ?? false) ? 'sí' : 'no').' · WhatsApp: '.(($consent['whatsapp'] ?? false) ? 'sí' : 'no')] : null,
                array_key_exists('general', $consent) ? ['Otra información comercial', ($consent['general'] ?? false) ? 'sí'
                    : (isset($consent['general_revocado']) ? 'revocada (BAJA) el '.\Illuminate\Support\Carbon::parse((string) $consent['general_revocado'])->timezone(config('app.timezone'))->format('d/m/Y') : 'no')] : null,
                filled($origin['origen'] ?? null) ? ['Origen', (string) $origin['origen']] : null,
                filled($origin['landing'] ?? null) ? ['Página de entrada', (string) $origin['landing']] : null,
                filled($origin['cta'] ?? null) ? ['Botón', is_array($origin['cta']) ? json_encode($origin['cta'], JSON_UNESCAPED_UNICODE) : (string) $origin['cta']] : null,
                ! empty($origin['utm']) ? ['Campaña (UTM)', is_array($origin['utm']) ? collect($origin['utm'])->filter()->map(fn ($v, $k) => $k.'='.$v)->implode(' · ') : (string) $origin['utm']] : null,
            ])),
            'Resultado del cálculo' => $resultRows,
        ]);
    }

    /** The dwelling was found in Catastro (confirmed reference looked up). */
    public static function confirmed(ValuationRequest $request): bool
    {
        return is_array($request->catastro) && isset($request->catastro['rc']);
    }

    /** The internal PDF (A4): CLARTO header, one block per section, every page numbered. */
    public static function pdf(ValuationRequest $request): string
    {
        $pdf = new BrandPdf;
        $left = 48.0;
        $right = 547.0;
        $bottom = 790.0;
        $y = 0.0;
        $page = function () use ($pdf, $request, &$y): void {
            $pdf->addPage();
            ReportChrome::header($pdf, 'FICHA INTERNA DE VALORACIÓN', 'Ref. '.$request->reference.' · '.$request->created_at?->timezone('Europe/Madrid')->format('d/m/Y H:i'));
            $pdf->text(48, 822, 'Documento interno de CLARTO con datos personales: no reenviar fuera del equipo.', 'text', 7.8, ReportChrome::SECONDARY);
            $y = 84.0;
        };
        $page();
        $pdf->text($left, $y + 18, 'Solicitud de valoración', 'display', 20, ReportChrome::GREEN);
        $y = $pdf->paragraph($left, $y + 30, $right - $left, $request->address().' · '.($request->contact['nombre'] ?? ''), 'text', 10.5, ReportChrome::SECONDARY) + 10;
        if (! self::confirmed($request)) {
            $y = $pdf->paragraph($left, $y + 4, $right - $left, mb_strtoupper(self::SIN_CATASTRO), 'heading', 10.5, ReportChrome::ORANGE_TEXT) + 10;
        }

        foreach (self::sections($request) as $title => $rows) {
            if ($y + 60 > $bottom) {
                $page();
            }
            ReportChrome::heading($pdf, $left, $y, $title);
            $y += 32;
            foreach ($rows as [$label, $value]) {
                $lines = $pdf->wrap($value, 'text', 9.5, $right - $left - 170);
                $height = count($lines) * 13 + 5;
                if ($y + $height > $bottom) {
                    $page();
                }
                $pdf->text($left, $y + 10, $label, 'heading', 8.8, ReportChrome::DARK);
                foreach ($lines as $i => $line) {
                    $pdf->text($left + 170, $y + 10 + $i * 13, $line, 'text', 9.5, ReportChrome::NAVY);
                }
                $y += $height;
                $pdf->line($left, $y - 1, $right, $y - 1, ReportChrome::LINE, 0.4);
            }
            $y += 12;
        }

        return $pdf->output('Ficha interna '.$request->reference, 'Solicitud de valoración');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $labels
     * @return list<array{0: string, 1: string}>
     */
    private static function rows(array $data, array $labels): array
    {
        $known = collect($labels)->filter(fn (string $label, string $key): bool => array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '')
            ->map(fn (string $label, string $key): array => [$label, self::value($key, $data[$key])]);
        $other = collect($data)->except(array_keys($labels))->filter(fn ($v) => $v !== null && $v !== '' && ! is_array($v))
            ->map(fn ($v, $k): array => [ucfirst(str_replace('_', ' ', (string) $k)), self::value((string) $k, $v)]);

        return $known->merge($other)->values()->all();
    }

    private static function value(string $key, mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) (self::VALUES[$key][(string) $value] ?? $value);
    }
}
