<?php

declare(strict_types=1);

use App\Support\Brand;
use App\Valuations\BrandPdf;
use App\Valuations\ReportData;
use App\Valuations\ValuationReport;
use App\Valuations\ValuationReportMail;
use App\Valuations\ValuationRequest;
use App\Valuations\ValuationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Invented data, never saved. @return array{0: ValuationRequest, 1: ValuationRun} */
function fictitiousValuation(): array
{
    return [
        (new ValuationRequest())->forceFill([
            'reference' => 'VAL-PRUEBA', 'contact' => ['nombre' => 'Persona Ficticia'],
            'property' => ['tipo' => 'piso', 'municipio' => 'València', 'superficie_construida_m2' => 96],
            'catastro' => ['rc' => '0000000XX0000X0001XX', 'direccion' => 'CL EJEMPLO 12', 'municipio' => 'VALENCIA', 'uso' => 'Residencial', 'superficie_total_catastro_m2' => 96],
        ]),
        (new ValuationRun())->forceFill([
            'number' => 1, 'created_at' => now(), 'summary' => 'Resumen ficticio.',
            'result' => [
                'precio_central' => 214000, 'intervalo' => ['min' => 193000, 'max' => 235000], 'eur_m2' => 2229, 'suficiencia' => 'media',
                'calculo' => ['base_eur_m2' => 2310, 'base_tipo' => 'oferta', 'base_periodo' => '2026T2', 'superficie_m2' => 96, 'factor_ajustes' => 0.965],
                'fuentes' => [], 'limitaciones' => [],
            ],
        ]),
    ];
}

/** The page content streams, inflated (WinAnsi bytes). */
function pdfStreams(string $pdf): string
{
    preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $m);

    return implode("\n", array_map(fn (string $s): string => (string) @gzuncompress($s), array_filter($m[1], fn (string $s): bool => str_contains((string) @gzuncompress($s), ' Tj'))));
}

it('draws every report format with the website identity and one labelled contact footer per page', function (string $format, int $pages): void {
    [$request, $run] = fictitiousValuation();
    $pdf = ValuationReport::render($request, $run, $format);
    $text = pdfStreams($pdf);

    expect(BrandPdf::countPages($pdf))->toBe($pages)
        ->and($pdf)->toContain('/BaseFont /Manrope-ExtraBold')->not->toContain('SourceSerif4')
        ->toContain('/URI (tel:+34960303131)')->toContain('wa.me/34623229779')->toContain('/URI (mailto:info@clarto.es)')
        ->and(substr_count($text, '('.ReportData::PHONE.') Tj'))->toBe($pages)
        ->and(substr_count($text, '('.ReportData::EMAIL.') Tj'))->toBe($pages)
        ->and(substr_count($text, mb_convert_encoding('(Teléfono) Tj', 'Windows-1252', 'UTF-8')))->toBe($pages)
        ->and($text)->not->toContain('?9');   // the minus sign of «oferta − x %» is printable
})->with([['portada', 3], ['esencial', 2], ['compacta', 2]]);

it('uses the logo of clarto.es as vectors and labels the contact in the e-mail footer', function (): void {
    expect(Brand::pdfWidth(Brand::LOGO_REPORT, 30))->toBeGreaterThan(100)
        ->and(is_file(public_path('brand/clarto-horizontal-correo.png')))->toBeTrue()
        ->and(ValuationReportMail::footer('VAL-PRUEBA'))->toContain('Teléfono 960 30 31 31 · WhatsApp 623 22 97 79 · Email info@clarto.es')
        ->toContain('Responsable: Carlos Miguel Landaeta Valdivia');
});
