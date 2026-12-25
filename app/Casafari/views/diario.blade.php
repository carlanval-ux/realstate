@use('App\Casafari\DailyReport')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<body style="margin:0;background:#f6efe2;font-family:Arial,Helvetica,sans-serif;color:#0b3c4d">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:20px 10px">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-top:4px solid #ef6500">
    <tr><td style="padding:22px 24px 6px;font-size:20px;font-weight:bold;color:#108474">{{ $title }}</td></tr>
    <tr><td style="padding:0 24px 12px;font-size:14px;line-height:1.5">
        @foreach ($daily->zonas as [$place, $result]){{ $place }}: {{ $result }}<br>@endforeach
    </td></tr>
    <tr><td style="padding:0 24px 16px"><a href="{{ $url }}" style="display:inline-block;background:#108474;color:#ffffff;text-decoration:none;font-weight:bold;font-size:15px;padding:12px 20px;border-radius:8px">{{ __('casafari.diario.abrir_pdf') }}</a>
        <p style="margin:8px 0 0;font-size:12px;color:#46626c">{{ __('casafari.diario.telefonos', ['dias' => DailyReport::LINK_DAYS]) }}</p></td></tr>
    @foreach ($leads as $lead)
        <tr><td style="padding:10px 24px;border-top:1px solid #d8ecea;font-size:14px;line-height:1.45">
            <a href="{{ $lead->url }}" style="color:#094d43;font-weight:bold">{{ $lead->titulo ?: __('casafari.particulares.ver') }}</a><br>
            {{ DailyReport::facts($lead) }}<br><span style="font-size:12px;color:#46626c">{{ $lead->exactPlace() }}</span><br><a href="{{ $lead->url }}" style="font-size:13px;color:#108474">{{ $lead->seeIt() }}</a></td></tr>
    @endforeach
    @if ($daily->nuevos > $leads->count())
        <tr><td style="padding:10px 24px;border-top:1px solid #d8ecea;font-size:14px">{{ __('casafari.diario.mas', ['n' => $daily->nuevos - $leads->count()]) }}</td></tr>
    @endif
    <tr><td style="padding:14px 24px;background:#f6efe2;font-size:12px;color:#46626c">CLARTO Solutions · {{ $web }}</td></tr>
</table></td></tr></table>
</body>
</html>
