@php
    // Texts in the client's language (App\Valuations\ClientLanguage; lang/{es,va,en,tr}/valoracion_cliente.php «correo»).
    $tr = fn (string $key, array $replace = []): string => (string) __('valoracion_cliente.correo.'.$key, $replace, $language);
    $bold = fn (string $key, array $replace, string $strong): string => str_replace(':direccion', '<strong>'.e($strong).'</strong>', e($tr($key, $replace)));
@endphp
<!DOCTYPE html>
<html lang="{{ $language === 'va' ? 'ca-ES-valencia' : $language }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>CLARTO</title>
</head>
<body style="margin:0;padding:0;background:#F6EFE2;font-family:'DM Sans',Arial,Helvetica,sans-serif;color:#0B3C4D;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $hasReport ? $tr('previa') : ($v['no_data'] ? $tr('previa_sin_datos') : $tr('previa_revision')) }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F6EFE2;padding:24px 12px;">
<tr><td align="center">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#FFFFFF;border-radius:18px;overflow:hidden;">
    <tr><td style="background:#FFFDF9;border-bottom:3px solid #108474;padding:22px 32px;">
        @isset($message)
        <img src="{{ $message->embed(public_path('brand/clarto-horizontal-correo.png')) }}" width="150" height="35" alt="CLARTO" style="display:block;border:0;">
        @else
        <span style="font-family:Manrope,Arial,sans-serif;font-size:24px;font-weight:800;letter-spacing:3px;color:#108474;">CLARTO</span>
        @endisset
    </td></tr>
    @if ($hasReport)
    <tr><td style="padding:32px 32px 8px;font-size:15px;line-height:1.6;">
        <p style="margin:0 0 6px;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#B84A00;font-weight:bold;">{{ $tr('etiqueta') }}</p>
        <p style="margin:0 0 14px;">{{ $tx['hola'] }}</p>
        <p style="margin:0 0 14px;">{!! $bold('lista', ['ref' => $valuation->reference], $v['address']) !!}</p>
        <p style="margin:0;">{{ $tr('intervalo_entrada') }}</p>
    </td></tr>
    <tr><td style="padding:14px 32px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#094D43;border-radius:14px;">
            <tr><td style="padding:18px 24px;">
                <p style="margin:0;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#FFB188;font-weight:bold;">{{ $tr('intervalo_etiqueta') }}</p>
                <p style="margin:6px 0 0;font-family:Manrope,Arial,sans-serif;font-size:28px;font-weight:800;color:#FFFFFF;">{{ $tr('intervalo_cifras', ['min' => $v['min'], 'max' => $v['max']]) }}</p>
            </td></tr>
        </table>
    </td></tr>
    <tr><td style="padding:4px 32px 8px;font-size:15px;line-height:1.6;">
        @if ($link !== null)
        <p style="margin:0 0 14px;">{{ $tr('adjunto_html_1', ['fecha' => $v['until']]) }} <a href="{{ $link }}" style="color:#108474;">{{ $tr('adjunto_html_enlace') }}</a>{{ $tr('adjunto_html_2', ['fecha' => $v['until']]) }}<br><a href="{{ $link }}" style="color:#108474;word-break:break-all;">{{ $link }}</a></p>
        @else
        <p style="margin:0 0 14px;">{{ $tr('adjunto') }}</p>
        @endif
        @if ($v['limited'])
        <p style="margin:0 0 14px;padding:12px 14px;background:#FFF4E5;border-radius:8px;">{{ $tx['primera_orientacion'] }}</p>
        @elseif ($v['low'])
        <p style="margin:0 0 14px;">{{ $tr('pocos_datos') }}</p>
        @endif
        <p style="margin:0 0 14px;color:#3B5B66;font-size:14px;">{{ $tr('informativa') }}</p>
        <p style="margin:0 0 18px;">{{ $tr('vender') }}</p>
    </td></tr>
    @else
    <tr><td style="padding:32px 32px 8px;font-size:15px;line-height:1.6;">
        <p style="margin:0 0 14px;">{{ $tx['hola'] }}</p>
        <p style="margin:0 0 14px;">{!! $bold('recibida', ['ref' => $valuation->reference], $v['address']) !!}</p>
        @if ($v['no_data'])
        <p style="margin:0 0 14px;">{{ $tx['sin_datos'] }}</p>
        @else
        @if ($v['reason'] !== '')
        <p style="margin:0 0 14px;">{{ $v['reason'] }}</p>
        @endif
        <p style="margin:0 0 14px;">{{ $tr('revisaremos') }}</p>
        @endif
        <p style="margin:0 0 18px;">{{ $tr('elegir_dia') }}:</p>
    </td></tr>
    @endif
    @if ($v['booking'] !== null)
    <tr><td style="padding:0 32px 18px;">
        <a href="{{ $v['booking'] }}" style="display:inline-block;background:#108474;border-radius:999px;color:#FFFFFF;text-decoration:none;padding:14px 24px;font-weight:bold;font-size:15px;">{{ $tr('boton') }}</a>
    </td></tr>
    @endif
    <tr><td style="padding:0 32px 18px;font-size:15px;line-height:1.6;">
        <p style="margin:0 0 14px;">{{ $tx['llamada'] }}</p>
        <p style="margin:0;">{{ $tr('saludo') }}<br>{{ $tx['firma'] }}</p>
    </td></tr>
    <tr><td style="padding:8px 32px 28px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#E6F3F1;border-radius:14px;">
            <tr><td style="padding:22px 24px;color:#0B3C4D;">
                <p style="margin:0 0 6px;font-size:11px;letter-spacing:2px;font-weight:bold;color:#B84A00;">{{ $tx['venta']['eyebrow'] }}</p>
                <p style="margin:0 0 8px;font-family:Manrope,Arial,sans-serif;font-size:20px;line-height:1.25;font-weight:800;color:#094D43;">{{ $tx['venta']['title'] }}</p>
                <p style="margin:0 0 14px;font-size:15px;line-height:1.5;color:#0B3C4D;">{{ $tx['venta']['lead'] }}</p>
                @foreach ($tx['venta']['pillars'] as [$icon, $title, $text])
                <p style="margin:0 0 10px;font-size:14px;line-height:1.5;color:#0B3C4D;"><strong style="color:#094D43;">{{ $title }}.</strong> {{ $text }}</p>
                @endforeach
            </td></tr>
        </table>
    </td></tr>
    <tr><td style="padding:0 32px 26px;font-size:12px;line-height:1.5;color:#3B5B66;">
        {!! nl2br(e($tx['pie'])) !!}
    </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
