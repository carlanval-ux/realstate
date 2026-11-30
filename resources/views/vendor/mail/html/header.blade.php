@props(['url'])
{{-- CLARTO identity v2.0: the CLARTO SOLUTIONS logo (PNG: mail clients do not show SVG), the app name as its text. --}}
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ asset('brand/clarto-solutions-correo.png') }}" width="200" height="48" alt="{{ trim(strip_tags($slot)) ?: 'CLARTO SOLUTIONS' }}" style="display: block; border: 0; height: 48px; width: 200px;">
</a>
</td>
</tr>
