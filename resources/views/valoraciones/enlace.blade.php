@php
    /** Public report page on valoraciones.clarto.es (InformeEnlaceController). No external resources: inline CSS (nonce), logo as data URI. */
    // In the client's language when the link is known (App\Valuations\ClientLanguage); Spanish otherwise.
    $language = isset($link) ? \App\Valuations\ClientLanguage::of($link->request) : 'es';
    $tr = fn (string $key, array $replace = []): string => (string) __('valoracion_cliente.enlace.'.$key, $replace, $language);
    $titles = collect(['activo', 'caducado', 'revocado', 'desconocido', 'limite'])->mapWithKeys(fn (string $k): array => [$k => $tr('titulos.'.$k)])->all();
    $madrid = fn ($date): string => \App\Valuations\ClientLanguage::use($language, fn (): string => \App\Valuations\ClientLanguage::date($date));
    $wa = 'https://wa.me/34'.preg_replace('/\D/', '', $whatsapp);
    $tel = 'tel:+34'.preg_replace('/\D/', '', $phone);
    if ($estado === 'activo') {
        $valuation = $link->request;
        $run = $link->run;
        $r = (array) $run->result;
        $zone = mb_convert_case((string) ($valuation->catastro['municipio'] ?? $valuation->property['municipio'] ?? ''), MB_CASE_TITLE);
        $range = isset($r['intervalo']['min'], $r['intervalo']['max']) ? \App\Valuations\ClientLanguage::use($language, fn (): string => $tr('intervalo_cifras', ['min' => \App\Valuations\ReportData::eur($r['intervalo']['min']), 'max' => \App\Valuations\ReportData::eur($r['intervalo']['max'])])) : null;
    }
@endphp
<!DOCTYPE html>
<html lang="{{ $language === 'va' ? 'ca-ES-valencia' : $language }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="referrer" content="no-referrer">
<meta property="og:title" content="{{ $tr('titulos.activo') }} · CLARTO">
<meta property="og:description" content="{{ $tr('og') }}">
<title>{{ $titles[$estado] }} · CLARTO</title>
<style nonce="{{ $nonce }}">
    *{box-sizing:border-box}
    body{margin:0;background:#F6EFE2;color:#0B3C4D;font:16px/1.55 'DM Sans',system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
    header{background:#FFFDF9;border-bottom:3px solid #108474;padding:18px 20px}
    header img{display:block;width:150px;height:auto;margin:0 auto}
    main{max-width:560px;margin:0 auto;padding:20px 16px 32px}
    .card{background:#FFFDF9;padding:24px 20px;border-radius:18px;border-top:5px solid #EF6500}
    .eyebrow{margin:0 0 6px;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#B84A00;font-weight:700}
    h1{margin:0 0 10px;font-family:Manrope,system-ui,sans-serif;font-weight:800;font-size:26px;line-height:1.2;color:#108474}
    p{margin:0 0 14px}
    .muted{color:#3B5B66;font-size:14px}
    .range{background:#094D43;border-radius:14px;padding:16px 18px;margin:0 0 16px}
    .range .muted{color:#FFB188;font-weight:700}
    .range strong{display:block;font-family:Manrope,system-ui,sans-serif;font-size:24px;font-weight:800;line-height:1.25;color:#FFFFFF}
    .btn{display:block;text-align:center;text-decoration:none;font-weight:700;padding:14px 18px;margin:0 0 10px;border-radius:999px}
    .btn-main{background:#108474;color:#fff}
    .btn-alt{background:#fff;color:#108474;border:2px solid #108474}
    .contact{margin-top:18px;font-size:14px;color:#46626C}
    .contact a{color:#108474}
    footer{text-align:center;font-size:12px;color:#46626C;padding:0 16px 24px}
</style>
</head>
<body>
<header><img src="{{ $logo }}" alt="CLARTO" width="150"></header>
<main>
    <div class="card">
    @if ($estado === 'activo')
        <p class="eyebrow">{{ $tr('etiqueta') }}</p>
        <h1>{{ $titles['activo'] }}</h1>
        <p>{{ $tr('inmueble', ['zona' => $zone, 'ref' => $valuation->reference]) }}</p>
        @if ($range !== null)
        <div class="range"><span class="muted">{{ $tr('intervalo') }}</span><strong>{{ $range }}</strong></div>
        @endif
        <a class="btn btn-main" href="/r/{{ $codigo }}/informe.pdf">{{ $tr('ver') }}</a>
        <a class="btn btn-alt" href="/r/{{ $codigo }}/informe.pdf?descargar=1">{{ $tr('descargar') }}</a>
        <p class="muted">{{ $tr('fechas', ['calculo' => $madrid($run->created_at), 'hasta' => $madrid($link->expires_at)]) }}</p>
        <p class="muted">{{ $tr('informativa') }}</p>
    @elseif ($estado === 'caducado')
        <h1>{{ $titles['caducado'] }}</h1>
        <p>{{ $tr('caducado', ['fecha' => $madrid($link->expires_at)]) }}</p>
        <p>{{ $tr('caducado_ayuda') }}</p>
    @elseif ($estado === 'revocado')
        <h1>{{ $titles['revocado'] }}</h1>
        <p>{{ $tr('revocado') }}</p>
    @elseif ($estado === 'limite')
        <h1>{{ $titles['limite'] }}</h1>
        <p>{{ $tr('limite') }}</p>
    @else
        <h1>{{ $titles['desconocido'] }}</h1>
        <p>{{ $tr('desconocido') }}</p>
    @endif
        <p class="contact">{{ $tr('telefono') }} <a href="{{ $tel }}">{{ $phone }}</a> · WhatsApp <a href="{{ $wa }}">{{ $whatsapp }}</a> · {{ $tr('email') }} <a href="mailto:{{ $email }}">{{ $email }}</a></p>
    </div>
</main>
<footer>CLARTO · {{ $tr('lema') }}</footer>
</body>
</html>
