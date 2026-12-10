<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>CLARTO</title>
</head>
<body style="margin:0;padding:0;background:#F6EFE2;font-family:'DM Sans',Arial,Helvetica,sans-serif;color:#0B3C4D;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $hasReport ? 'Consulta el intervalo estimado y cómo afinarlo con una visita a la vivienda.' : ($v['no_data'] ? 'No hay datos oficiales de precios para tu zona, pero el equipo de CLARTO puede preparar tu valoración.' : 'El equipo la revisará personalmente para darte una cifra fiable.') }}</div>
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
        <p style="margin:0 0 6px;font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#B84A00;font-weight:bold;">Valoración orientativa</p>
        <p style="margin:0 0 14px;">Hola, {{ $v['name'] }}:</p>
        <p style="margin:0 0 14px;">Ya tienes disponible la valoración orientativa de tu inmueble en <strong>{{ $v['address'] }}</strong> (ref. {{ $valuation->reference }}).</p>
        <p style="margin:0;">Con los datos de Catastro, las estadísticas oficiales de precios y las características que nos has indicado, estimamos que el precio de venta se sitúa:</p>
    </td></tr>
    <tr><td style="padding:14px 32px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#094D43;border-radius:14px;">
            <tr><td style="padding:18px 24px;">
                <p style="margin:0;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#FFB188;font-weight:bold;">Intervalo estimado</p>
                <p style="margin:6px 0 0;font-family:Manrope,Arial,sans-serif;font-size:28px;font-weight:800;color:#FFFFFF;">entre {{ $v['min'] }} y {{ $v['max'] }}</p>
            </td></tr>
        </table>
    </td></tr>
    <tr><td style="padding:4px 32px 8px;font-size:15px;line-height:1.6;">
        @if ($link !== null)
        <p style="margin:0 0 14px;">Puedes ver y descargar el informe completo hasta el {{ $v['until'] }}:</p>
        <p style="margin:0 0 14px;"><a href="{{ $link }}" style="display:inline-block;background:#B84A00;border-radius:999px;color:#FFFFFF;text-decoration:none;padding:14px 24px;font-weight:bold;font-size:15px;">Ver mi valoración</a></p>
        <p style="margin:0 0 14px;font-size:13px;color:#3B5B66;">Si el botón no funciona, copia este enlace en el navegador:<br><a href="{{ $link }}" style="color:#108474;word-break:break-all;">{{ $link }}</a></p>
        @endif
        @if ($v['limited'])
        <p style="margin:0 0 14px;padding:12px 14px;background:#FFF4E5;border-radius:8px;">{{ \App\Valuations\ValuationReportMail::LIMITED }}</p>
        @elseif ($v['low'])
        <p style="margin:0 0 14px;">En tu zona hay pocos datos de operaciones recientes, por eso el intervalo es amplio.</p>
        @endif
        <p style="margin:0 0 14px;color:#3B5B66;font-size:14px;">Es una estimación informativa, no una tasación oficial. El estado real de la vivienda, las reformas, la altura, la orientación y la luz, las vistas o la situación de la comunidad pueden cambiar el precio al que conviene ofrecerla.</p>
        <p style="margin:0 0 18px;">Si estás pensando en vender, podemos revisar contigo las características de la vivienda y preparar una valoración personalizada.</p>
    </td></tr>
    @else
    <tr><td style="padding:32px 32px 8px;font-size:15px;line-height:1.6;">
        <p style="margin:0 0 14px;">Hola, {{ $v['name'] }}:</p>
        <p style="margin:0 0 14px;">Hemos recibido tu solicitud de valoración del inmueble en <strong>{{ $v['address'] }}</strong> (ref. {{ $valuation->reference }}).</p>
        @if ($v['no_data'])
        <p style="margin:0 0 14px;">{{ \App\Valuations\ValuationDelivery::NO_DATA_NOTICE }}</p>
        @else
        @if ($v['reason'] !== '')
        <p style="margin:0 0 14px;">{{ $v['reason'] }}</p>
        @endif
        <p style="margin:0 0 14px;">Por eso, el equipo de CLARTO la revisará personalmente y te contactará en breve.</p>
        @endif
        <p style="margin:0 0 18px;">Si lo prefieres, puedes elegir ya el día para que visitemos la vivienda:</p>
    </td></tr>
    @endif
    @if ($v['booking'] !== null)
    <tr><td style="padding:0 32px 18px;">
        <a href="{{ $v['booking'] }}" style="display:inline-block;background:#108474;border-radius:999px;color:#FFFFFF;text-decoration:none;padding:14px 24px;font-weight:bold;font-size:15px;">Solicitar valoración personalizada</a>
    </td></tr>
    @endif
    <tr><td style="padding:0 32px 18px;font-size:15px;line-height:1.6;">
        <p style="margin:0 0 14px;">¿Te viene mejor que te llamemos por la mañana o por la tarde? Responde al WhatsApp que te hemos enviado o llámanos al {{ \App\Valuations\ReportData::PHONE }}.</p>
        <p style="margin:0;">Un saludo,<br>{{ \App\Valuations\ValuationReportMail::SIGNATURE }}</p>
    </td></tr>
    <tr><td style="padding:8px 32px 28px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#E6F3F1;border-radius:14px;">
            <tr><td style="padding:22px 24px;color:#0B3C4D;">
                <p style="margin:0 0 6px;font-size:11px;letter-spacing:2px;font-weight:bold;color:#B84A00;">{{ \App\Valuations\ValuationReportMail::SALES_EYEBROW }}</p>
                <p style="margin:0 0 8px;font-family:Manrope,Arial,sans-serif;font-size:20px;line-height:1.25;font-weight:800;color:#094D43;">{{ \App\Valuations\ValuationReportMail::SALES_TITLE }}</p>
                <p style="margin:0 0 14px;font-size:15px;line-height:1.5;color:#0B3C4D;">{{ \App\Valuations\ValuationReportMail::SALES_LEAD }}</p>
                @foreach (\App\Valuations\ValuationReportMail::SALES_PILLARS as [$icon, $title, $text])
                <p style="margin:0 0 10px;font-size:14px;line-height:1.5;color:#0B3C4D;"><strong style="color:#094D43;">{{ $title }}.</strong> {{ $text }}</p>
                @endforeach
            </td></tr>
        </table>
    </td></tr>
    <tr><td style="padding:0 32px 26px;font-size:12px;line-height:1.5;color:#3B5B66;">
        {!! nl2br(e(\App\Valuations\ValuationReportMail::footer($valuation->reference))) !!}
    </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
