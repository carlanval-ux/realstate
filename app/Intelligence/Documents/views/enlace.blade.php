@php
    /** Public page of a study document link (StudyLinkController), in the document's language. No external resources. */
    $t = fn (string $key, array $replace = []): string => __('inteligencia_informes.enlace.'.$key, $replace, $locale);
    $wa = 'https://wa.me/34'.preg_replace('/\D/', '', $whatsapp);
    $tel = 'tel:+34'.preg_replace('/\D/', '', $phone);
@endphp
<!DOCTYPE html>
<html lang="{{ $locale === 'va' ? 'ca' : $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="referrer" content="no-referrer">
<title>{{ $t('titulo') }} · CLARTO</title>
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
        <p class="eyebrow">CLARTO</p>
        <h1>{{ __('inteligencia_informes.documentos.'.$link->documento, [], $locale) }}</h1>
        <p>{{ $t('activo') }}</p>
        <a class="btn btn-main" href="/r/e/{{ $codigo }}/documento.pdf">{{ $t('abrir') }}</a>
        <a class="btn btn-alt" href="/r/e/{{ $codigo }}/documento.pdf?descargar=1">{{ $t('descargar') }}</a>
        <p class="muted">{{ $t('caduca', ['fecha' => $link->expires_at->copy()->timezone('Europe/Madrid')->format('d/m/Y')]) }}</p>
        <p class="muted">{{ __('inteligencia_informes.advertencias.no_tasacion', [], $locale) }}</p>
    @else
        <h1>{{ $t('no_disponible') }}</h1>
        <p>{{ $t($estado) }}</p>
    @endif
        <p class="contact">{{ __('inteligencia_informes.pie.telefono', [], $locale) }} <a href="{{ $tel }}">{{ $phone }}</a> · {{ __('inteligencia_informes.pie.whatsapp', [], $locale) }} <a href="{{ $wa }}">{{ $whatsapp }}</a> · {{ __('inteligencia_informes.pie.email', [], $locale) }} <a href="mailto:{{ $email }}">{{ $email }}</a></p>
    </div>
</main>
<footer>CLARTO · {{ __('inteligencia_informes.pie.lema', [], $locale) }}</footer>
</body>
</html>
