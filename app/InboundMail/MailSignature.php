<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Models\MailSetting;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Pie de correo» (identity v2.0) of the company mailbox (info@, a generic address: no person's name). Added when a
 * reply, new e-mail or forward is sent — never inside the editor, whose sanitizer would drop the logo and the styles:
 * CLARTO SOLUTIONS logo, claim and activity, phone · e-mail · web, offices and the confidentiality notice, all from
 * config clarto.pie_correo. (Table clarto_mail_signatures holds the old per-person footers; unused since 16/12/2026.)
 */
final class MailSignature
{
    private const GREEN = '#108474';

    private const BLUE = '#117D9B';

    private const ORANGE = '#EF6500';

    /** E-mail-safe HTML: table, inline styles, logo hosted on the panel. */
    public static function html(): string
    {
        $d = self::data();
        $e = fn (?string $s) => e((string) $s);
        $link = fn (string $href, string $text, string $extra = '') => '<a href="'.$e($href).'" style="color:'.self::BLUE.';text-decoration:none;'.$extra.'">'.$e($text).'</a>';
        $contact = implode(' &nbsp;·&nbsp; ', array_filter([
            filled($d['phone']) ? '<span style="color:#777">T.</span> '.$e($d['phone']) : null,
            filled($d['email']) ? $link('mailto:'.$d['email'], $d['email']) : null,
            filled($d['web']) ? $link('https://'.$d['web'], $d['web'], 'font-weight:bold;') : null,
        ]));
        $row = fn (string $style, string $content) => '<tr><td style="'.$style.'">'.$content.'</td></tr>';

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:28px;border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;color:#2b2b2b;max-width:560px">'
            .$row('border-top:3px solid '.self::ORANGE.';padding:14px 0 0', '<a href="https://'.$e($d['web'] ?: 'clarto.es').'" style="text-decoration:none">'
                .'<img src="'.$e(asset('brand/clarto-solutions-correo.png')).'" width="200" height="48" alt="'.$e($d['brand']).'" style="display:block;border:0;width:200px;height:48px"></a>')
            .$row('padding:8px 0 0;font-size:13px;line-height:1.55', implode('<br>', array_filter([
                trim((filled($d['claim']) ? '<span style="font-style:italic;color:'.self::GREEN.'">'.$e($d['claim']).'</span>' : '')
                    .(filled($d['activity']) ? ' <span style="color:#555">· '.$e($d['activity']).'</span>' : '')),
                $contact,
            ])))
            .(filled($d['offices']) ? $row('padding:8px 0 0;font-size:11px;color:#777;line-height:1.45', $e($d['offices'])) : '')
            .collect($d['notices'])->map(fn (string $text, string $title) => $row('padding:8px 0 0;font-size:10px;color:#999;line-height:1.4',
                '<strong style="color:#888">'.$e($title).'</strong><br>'.$e($text)
                .($title === array_key_last($d['notices']) && filled($d['privacy']) ? ' <a href="'.$e($d['privacy']).'" style="color:#999">'.$e(Str::after($d['privacy'], '://')).'</a>.' : '')))->implode('')
            .'</table>';
    }

    /** The same footer as plain text (text part of the e-mail and the communication's log). */
    public static function text(): string
    {
        $d = self::data();

        $notices = collect($d['notices'])->map(fn (string $text, string $title) => $title.': '.$text
            .($title === array_key_last($d['notices']) && filled($d['privacy']) ? ' '.$d['privacy'] : ''))->implode("\n\n");

        return implode("\n", array_filter(['--', trim($d['brand'].(filled($d['claim']) ? ' · '.$d['claim'] : '')), $d['activity'],
            implode(' · ', array_filter([filled($d['phone']) ? 'T. '.$d['phone'] : null, $d['email'], $d['web']])), $d['offices'], $notices !== '' ? "\n".$notices : null]));
    }

    /** @return array{brand: string, claim: string, activity: string, phone: string, email: string, web: string, offices: string, notices: array<string, string>, privacy: string} */
    private static function data(): array
    {
        $site = rescue(fn () => app(\Liberu\Foundation\Settings\Settings\SiteSettings::class), null, report: false);
        $pie = (array) config('clarto.pie_correo');
        $email = (string) (config('clarto.empresa.correo') ?: rescue(fn () => MailSetting::query()->value('from_address'), null, report: false) ?: ($site->site_email ?? config('mail.from.address')));

        return [
            'brand' => (string) ($pie['marca'] ?? config('app.name')),
            'claim' => (string) ($pie['lema'] ?? ''),
            'activity' => (string) ($pie['actividad'] ?? ''),
            'phone' => (string) (self::siteValue($site, 'site_phone') ?: config('clarto.empresa.telefono')),
            'email' => $email,
            'web' => (string) ($pie['web'] ?? Str::after($email, '@')),
            'offices' => (string) ($pie['oficinas'] ?? ''),
            'notices' => array_filter(array_map('strval', (array) ($pie['avisos'] ?? []))),   // title => text: confidentiality, data protection
            'privacy' => (string) ($pie['privacidad'] ?? ''),
        ];
    }

    private static function siteValue(?object $site, string $key): ?string
    {
        try {
            return $site?->{$key};
        } catch (Throwable) {
            return null;   // setting not stored yet
        }
    }
}
