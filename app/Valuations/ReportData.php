<?php

declare(strict_types=1);

namespace App\Valuations;

/**
 * What every report format prints, computed once from a request and one of its runs: price, interval, confirmed
 * property data (with an icon name each), calculation rows, sources and observations. Texts and formats come in the
 * language in use (ClientLanguage::use(), set by ValuationReport::render to the client's); the result's own texts
 * (limitations, adjustments, sources) in that language when the run kept them (ValuationEngine::clientTexts()).
 */
final class ReportData
{
    public const PHONE = '960 30 31 31';

    public const WHATSAPP = '623 22 97 79';

    public const EMAIL = 'info@clarto.es';

    public const WEB = 'clarto.es';

    /** Sales invitation (owner's copy, 21/11/2026): icons of its three pillars; texts in valoracion_cliente.venta. */
    public const SALES_ICONS = ['tecnologia', 'video', 'equipo'];

    /** Photos owned by CLARTO's website (Unsplash License, docs/design/asset-manifest.md of the web); caption in pdf.foto. */
    public const PHOTOS = [
        'valencia' => ['img/valencia-wide-1600.jpg', 0.5, 0.35],
        'mediterranea' => ['img/inmobiliaria-tall-720.jpg', 0.5, 0.45],
    ];

    /** The standing notice, first of the observations. */
    public static function disclaimer(): string
    {
        return ClientLanguage::t('pdf.aviso_legal');
    }

    /**
     * The sales invitation in the PDF's «usted» ($register 'usted') or the e-mail's «tú» ('tu').
     *
     * @return array{eyebrow: string, title: string, lead: string, pillars: list<array{0: string, 1: string, 2: string}>, cta: string}
     */
    public static function sales(string $register = 'usted'): array
    {
        $texts = ClientLanguage::group('venta.'.$register);

        return [
            'eyebrow' => (string) $texts['eyebrow'], 'title' => (string) $texts['titulo'], 'lead' => (string) $texts['entrada'],
            'pillars' => array_map(fn (string $icon): array => [$icon, (string) $texts['pilares'][$icon]['titulo'], (string) $texts['pilares'][$icon]['texto']], self::SALES_ICONS),
            'cta' => (string) ClientLanguage::t('venta.boton'),
        ];
    }

    /** @var array<string, mixed> */
    public array $r;

    /** @var array<string, mixed> */
    public array $calc;

    /** @var array<string, mixed> */
    public array $p;

    /** @var array<string, mixed>|null */
    public ?array $cat;

    public string $date;

    public function __construct(public readonly ValuationRequest $request, public readonly ValuationRun $run)
    {
        $this->r = self::clientResult((array) $run->result, ClientLanguage::current());
        $this->calc = (array) ($this->r['calculo'] ?? []);
        $this->p = (array) $request->property;
        $this->cat = is_array($request->catastro) && isset($request->catastro['rc']) ? $request->catastro : null;
        $this->date = ClientLanguage::date($run->created_at ?? now());
    }

    /**
     * The result with its texts (limitations, sources, calculation concepts, reason) in $language when the run kept
     * them (ValuationEngine::clientTexts()); the Spanish ones otherwise. Figures are the same in every language.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    public static function clientResult(array $result, string $language): array
    {
        $own = (array) ($result['textos_cliente'][$language] ?? []);
        foreach (['limitaciones', 'fuentes', 'motivo'] as $key) {
            if (array_key_exists($key, $own)) {
                $result[$key] = $own[$key];
            }
        }
        if (isset($own['calculo'])) {
            $result['calculo'] = [...(array) ($result['calculo'] ?? []), ...(array) $own['calculo']];
        }

        return $result;
    }

    /** «alta» → «high»: the sufficiency level in the language in use. */
    public function level(): string
    {
        $level = (string) ($this->r['suficiencia'] ?? '');

        return $level !== '' ? ClientLanguage::t('nivel.'.$level) : '—';
    }

    /**
     * Links of the sales block of the PDF (L-17): the office's visit calendar, tel: and wa.me with the reference.
     *
     * @return array{cita: ?string, tel: string, whatsapp: string}
     */
    public function links(): array
    {
        return [
            'cita' => $this->request->visitUrl('pdf'),
            'tel' => 'tel:+34'.preg_replace('/\D/', '', self::PHONE),
            'whatsapp' => 'https://wa.me/34'.preg_replace('/\D/', '', self::WHATSAPP).'?text='.rawurlencode(ClientLanguage::t('whatsapp_cliente.hablar', ['ref' => (string) $this->request->reference])),
        ];
    }

    /** «152.000 €» (€152,000 in English): formats of the language in use (ClientLanguage). */
    public static function eur(mixed $value): string
    {
        return ClientLanguage::eur(is_numeric($value) ? $value : 0);
    }

    public static function n(float $value): string
    {
        return ClientLanguage::decimal($value);
    }

    public function address(): string
    {
        return $this->request->address();
    }

    /** «CL CUBA 22, Esc 1, Pl 02, Pt 03» → «Calle Cuba 22 · Escalera 1 · Planta 2 · Puerta 3» (Catastro style made readable). */
    public function displayAddress(): string
    {
        return implode(' · ', array_filter(self::readable($this->address())));
    }

    /** @return array{0: string, 1: string} [street and number, «Escalera · Planta · Puerta» (or '')] */
    public function addressParts(): array
    {
        return self::readable($this->address());
    }

    /** @return array{0: string, 1: string} */
    public static function readable(string $address): array
    {
        if (! preg_match('/^(CL|AV|PS|PZ|CM|RD|TR|GV|UR|CR|PJ|BV)\s+(.+?)(,.*)?$/u', $address, $m)) {
            return [$address, ''];
        }
        $types = ['CL' => 'Calle', 'AV' => 'Avenida', 'PS' => 'Paseo', 'PZ' => 'Plaza', 'CM' => 'Camino', 'RD' => 'Ronda', 'TR' => 'Travesía', 'GV' => 'Gran Vía', 'UR' => 'Urbanización', 'CR' => 'Carretera', 'PJ' => 'Pasaje', 'BV' => 'Bulevar'];
        // Catastro puts the article last: «REPUBLICA ARGENTINA DE LA 30» → «DE LA REPUBLICA ARGENTINA 30».
        $name = (string) preg_replace('/^(.*?)\s+(DE LA|DE LAS|DE LOS|DE LES|DELS|DEL|DE)\s+(\d+\w*)$/u', '$2 $1 $3', $m[2]);
        $street = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
        $street = (string) preg_replace_callback('/\b(De|Del|La|Las|Los|El|Els|Les|I|Y)\b/u', fn (array $w): string => mb_strtolower($w[1]), $street);
        $parts = [];
        foreach ([['Esc', 'escalera'], ['Pl', 'planta'], ['Pt', 'puerta']] as [$code, $label]) {
            if (preg_match('/\b'.$code.'\s+(\w+)/u', $m[3] ?? '', $p)) {
                $parts[] = ClientLanguage::t('direccion.'.$label, ['n' => ctype_digit($p[1]) ? (string) (int) $p[1] : ltrim($p[1], '0')]);
            }
        }

        return [trim($types[$m[1]].' '.$street), implode(' · ', $parts)];
    }

    public function municipality(): string
    {
        return (string) ($this->cat['municipio'] ?? $this->p['municipio'] ?? '');
    }

    public function reference(): string
    {
        return (string) ($this->request->reference ?? '');
    }

    public function contactName(): string
    {
        return trim((string) ($this->request->contact['nombre'] ?? ''));
    }

    /** @return array{0: string, 1: string, 2: float, 3: float} photo path, caption, focus x, focus y */
    public function photo(): array
    {
        $key = str_contains(Catastro::normalize($this->municipality()), 'VALENCIA') && ! str_contains(Catastro::normalize($this->municipality()), 'GANDIA') ? 'valencia' : 'mediterranea';
        [$file, $fx, $fy] = self::PHOTOS[$key];

        return [resource_path('valoraciones/'.$file), ClientLanguage::t('pdf.foto.'.$key), $fx, $fy];
    }

    /** Version of the calculation and data, for the PDF metadata (not printed). */
    public function trace(): string
    {
        return 'Estimador CLARTO '.($this->r['version_calculo'] ?? '—').' · datos '.($this->r['version_datos'] ?? '—').' · cálculo n.º '.$this->run->number;
    }

    /** @return list<array{0: string, 1: string, 2: string}> [icon, label, value] */
    public function propertyRows(): array
    {
        $p = $this->p;
        $cat = $this->cat;
        $t = ClientLanguage::t(...);
        $yes = fn ($v): string => $t($v === null ? 'inmueble.no_indicado' : ($v ? 'inmueble.si' : 'inmueble.no'));
        $known = fn (string $group, mixed $value): string => ClientLanguage::group('inmueble.'.$group)[(string) $value] ?? mb_ucfirst(str_replace('_', ' ', (string) $value));
        // Catastro's typology is Spanish: printed only in the Spanish report.
        $typology = ClientLanguage::current() === 'es' && filled($cat['tipologia'] ?? null) ? ' · '.$cat['tipologia'] : '';
        $rooms = trim((isset($p['dormitorios']) ? ClientLanguage::choice('inmueble.dormitorios', (int) $p['dormitorios'], ['n' => $p['dormitorios']]) : '')
            .(isset($p['banos']) ? ' · '.ClientLanguage::choice('inmueble.banos', (int) $p['banos'], ['n' => $p['banos']]) : ''), ' ·');

        return [
            ['documento', $t('inmueble.rc'), (string) ($cat['rc'] ?? ($p['rc'] ?? $t('inmueble.rc_no_confirmada')))],
            ['superficie', $t('inmueble.superficie'), isset($this->calc['superficie_m2']) ? $t('inmueble.superficie_valor', ['m2' => self::n((float) $this->calc['superficie_m2'])]) : '—'],
            ['casa', $t('inmueble.tipo'), (isset($p['tipo']) ? $known('tipos', $p['tipo']) : '—').$typology],
            ['calendario', $t('inmueble.ano'), (string) ($cat['ano_construccion'] ?? $p['ano_construccion'] ?? mb_ucfirst($t('inmueble.no_indicado')))],
            ['planta', $t('inmueble.planta'), $t('inmueble.planta_valor', ['planta' => (string) ($p['planta'] ?? $cat['planta'] ?? '—'), 'ascensor' => $yes($p['ascensor'] ?? null)])],
            ['estado', $t('inmueble.estado'), isset($p['conservacion']) ? $known('conservacion', $p['conservacion']) : mb_ucfirst($t('inmueble.no_indicado'))],
            ['dormitorio', $t('inmueble.distribucion'), $rooms ?: $t('inmueble.no_indicada')],
            ['sol', $t('inmueble.exterior'), $t('inmueble.exterior_valor', ['exterior' => mb_ucfirst($yes($p['exterior'] ?? null)),
                'terraza' => isset($p['terraza_m2']) && $p['terraza_m2'] ? self::n((float) $p['terraza_m2']).' m²' : $t('inmueble.no')])],
            ['coche', $t('inmueble.garaje'), $t('inmueble.garaje_valor', ['garaje' => isset($p['garaje']) ? mb_strtolower($known('garajes', $p['garaje'])) : $t('inmueble.no_indicado'),
                'trastero' => $yes($p['trastero'] ?? null)])],
        ];
    }

    /** Surfaces as declared and as in Catastro, one line. */
    public function surfacesLine(): string
    {
        $p = $this->p;
        $cat = $this->cat;
        $t = ClientLanguage::t(...);
        $m2 = fn (mixed $v): string => self::n((float) $v).' m²';
        $declared = trim((isset($p['superficie_util_m2']) ? $t('superficies.util', ['m2' => $m2($p['superficie_util_m2'])]) : '')
            .(isset($p['superficie_construida_m2']) ? ' · '.$t(($p['incluye_elementos_comunes'] ?? false) ? 'superficies.construida_comunes' : 'superficies.construida', ['m2' => $m2($p['superficie_construida_m2'])]) : ''), ' ·');
        $annexes = ClientLanguage::group('superficies.anexos');
        $uses = ClientLanguage::group('superficies.usos');
        $catastro = $cat === null ? '' : $t('superficies.catastro').': '.(($cat['superficie_vivienda_m2'] ?? null) ? $t('superficies.vivienda', ['m2' => $m2($cat['superficie_vivienda_m2'])]) : $t('superficies.total', ['m2' => $m2($cat['superficie_total_catastro_m2'])]))
            .(($cat['superficie_elementos_comunes_m2'] ?? null) ? ' · '.$t('superficies.comunes', ['m2' => $m2($cat['superficie_elementos_comunes_m2'])]) : '')
            .implode('', array_map(fn (array $a): string => ' · '.($annexes[Catastro::normalize((string) $a['descripcion'])] ?? mb_strtolower((string) $a['descripcion'])).' '.$m2($a['superficie_m2']), (array) ($cat['anexos'] ?? [])))
            .' · '.$t('superficies.uso', ['uso' => $uses[Catastro::normalize((string) $cat['uso'])] ?? mb_strtolower((string) $cat['uso'])]);

        return implode('. ', array_filter([$declared !== '' ? $t('superficies.indicadas').': '.$declared : null, $catastro ?: null])).'.';
    }

    /** @return list<array{0: string, 1: string}> [label, value] */
    public function calculationRows(int $maxAdjustments = 9): array
    {
        $s = $this->calc;
        $t = ClientLanguage::t(...);
        if (! isset($s['base_eur_m2'])) {
            return [[$t('calculo.metodo'), (string) ($s['metodo'] ?? '—')]];
        }
        $published = ClientLanguage::eurPerM2($s['base_eur_m2_publicado'] ?? $s['base_eur_m2']);
        $factor = (float) ($s['factor_tasacion_cierre'] ?? 1);
        $column = isset($s['base_columna']) && in_array($s['base_columna'], ['hasta_5_anos', 'mas_5_anos'], true) ? ' '.$t('calculo.columna.'.$s['base_columna']) : '';
        $base = match ($s['base_tipo']) {
            'tasacion' => $t('calculo.base_tasacion', ['valor' => $published.$column]).($factor != 1.0 ? ' × '.ClientLanguage::number($factor, 3) : $t('calculo.tomado_cierre')),
            'oferta' => $t('calculo.base_oferta', ['valor' => $published, 'pct' => ClientLanguage::pct(-InHouseEstimator::OFFER_TO_CLOSING, false)]),
            default => $t('calculo.base_compraventas', ['valor' => $published]),
        };
        $rows = [[$t('calculo.base'), ClientLanguage::eurPerM2($s['base_eur_m2']).' · '.$base.' · '.($s['base_ambito'] ?? '').', '.self::period((string) $s['base_periodo'])
            .(isset($s['base_muestras']) ? ', '.ClientLanguage::choice('calculo.operaciones', (int) $s['base_muestras'], ['n' => ClientLanguage::number($s['base_muestras'])]) : '')]];
        if ($s['contraste_eur_m2'] ?? null) {
            $rows[] = [$t('calculo.contraste'), $t('calculo.contraste_valor', ['valor' => ClientLanguage::eurPerM2($s['contraste_eur_m2'])])];
        }
        foreach (array_slice((array) ($s['ajustes'] ?? []), 0, $maxAdjustments) as $adj) {
            $rows[] = [$t('calculo.ajuste'), $adj['concepto'].': '.ClientLanguage::pct((float) $adj['valor'])];
        }
        foreach ((array) ($s['anexos'] ?? []) as $annex) {
            $rows[] = [$t('calculo.anexo'), $annex['concepto'].': '.self::eur($annex['importe'])];
        }
        $rows[] = [$t('calculo.resultado'), ClientLanguage::eurPerM2($s['base_eur_m2']).' × '.self::n((float) $s['superficie_m2']).' m² × '.ClientLanguage::number((float) ($s['factor_ajustes'] ?? 1), 3)
            .' = '.self::eur($this->r['precio_central']).' '.$t('calculo.redondeado', ['mil' => self::eur(1000)])];
        if (isset($s['suficiencia_puntos'])) {
            $rows[] = [$t('calculo.suficiencia'), $t('calculo.suficiencia_valor', [
                'nivel' => $this->level(), 'puntos' => $s['suficiencia_puntos'],
                'detalle' => implode('; ', array_map(fn (array $p): string => $p['concepto'].' +'.$p['puntos'], (array) $s['suficiencia_detalle'])),
                'margen' => ClientLanguage::pct((float) $s['margen'], false),
            ])];
        }

        return $rows;
    }

    /** «2026T2» → «2026T2» (es, va), «Q2 2026» (en), «2026 2. çeyrek» (tr); other periods as published. */
    public static function period(string $period): string
    {
        return preg_match('/^(\d{4})T([1-4])$/', $period, $m) ? ClientLanguage::t('calculo.trimestre', ['y' => $m[1], 'q' => $m[2]]) : $period;
    }

    /** @return list<string> */
    public function sourceLines(int $max = 6): array
    {
        $kinds = ClientLanguage::group('fuentes.tipos');

        return array_map(fn (array $f): string => $f['nombre'].' — '.($kinds[(string) $f['tipo']] ?? $f['tipo']).(filled($f['ambito'] ?? null) ? ', '.$f['ambito'] : '').(filled($f['valor'] ?? null) ? ', '.$f['valor'] : '')
            .'. '.ClientLanguage::t('fuentes.datos').': '.($f['fecha_datos'] ?? '—').'. '.ClientLanguage::t('fuentes.licencia').': '.($f['licencia'] ?? '—'), array_slice((array) ($this->r['fuentes'] ?? []), 0, $max));
    }

    /** @return list<string> */
    public function observations(int $max = 8): array
    {
        return array_slice([self::disclaimer(), ...(array) ($this->r['limitaciones'] ?? [])], 0, $max);
    }

    /** 1–3 for the sufficiency dots. */
    public function sufficiencyLevel(): int
    {
        return ['baja' => 1, 'media' => 2, 'alta' => 3][$this->r['suficiencia'] ?? ''] ?? 1;
    }
}
