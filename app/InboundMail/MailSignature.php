<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Models\MailSetting;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Pie de correo» (identity v2.0): added when a reply, new e-mail or forward is sent — never inside the editor, whose
 * sanitizer would drop the logo and the styles. The person's name, an optional line of their own (role, mobile: the
 * only part saved per person, column «html» holds it as plain text), then the company block: CLARTO SOLUTIONS logo,
 * claim and activity, phone · e-mail · web, offices and the confidentiality notice. A row saved before 16/12/2026
 * holds the old HTML footer (company data only) and counts as no line.
 */
final class MailSignature extends Model
{
    protected $table = 'clarto_mail_signatures';

    protected $guarded = ['id'];

    private const GREEN = '#108474';

    private const BLUE = '#117D9B';

    private const ORANGE = '#EF6500';

    public static function line(Authenticatable $user, int|string $teamId): string
    {
        $saved = trim((string) self::query()->where('team_id', $teamId)->where('user_id', $user->getAuthIdentifier())->value('html'));

        return str_contains($saved, '<') ? '' : $saved;
    }

    public static function store(Authenticatable $user, int|string $teamId, ?string $line): void
    {
        self::query()->updateOrCreate(['team_id' => $teamId, 'user_id' => $user->getAuthIdentifier()],
            ['html' => Str::limit(trim(html_entity_decode(strip_tags((string) $line), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 300, '')]);
    }

    /** E-mail-safe HTML (table, inline styles, hosted logo). $line: preview of a line not saved yet. */
    public static function html(Authenticatable $user, int|string $teamId, ?string $line = null): string
    {
        $d = self::data($user, $teamId, $line);
        $e = fn (?string $s) => e((string) $s);
        $link = fn (string $href, string $text, string $extra = '') => '<a href="'.$e($href).'" style="color:'.self::BLUE.';text-decoration:none;'.$extra.'">'.$e($text).'</a>';
        $contact = implode(' &nbsp;·&nbsp; ', array_filter([
            filled($d['phone']) ? '<span style="color:#777">T.</span> '.$e($d['phone']) : null,
            filled($d['email']) ? $link('mailto:'.$d['email'], $d['email']) : null,
            filled($d['web']) ? $link('https://'.$d['web'], $d['web'], 'font-weight:bold;') : null,
        ]));
        $row = fn (string $style, string $content) => '<tr><td style="'.$style.'">'.$content.'</td></tr>';

        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin-top:28px;border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;color:#2b2b2b;max-width:560px">'
            .$row('padding:0 0 10px', '<div style="font-size:15px;font-weight:bold;color:'.self::GREEN.'">'.$e($d['name']).'</div>'
                .($d['line'] !== '' ? '<div style="font-size:13px;color:#555;padding-top:2px">'.$e($d['line']).'</div>' : ''))
            .$row('border-top:3px solid '.self::ORANGE.';padding:12px 0 0', '<a href="https://'.$e($d['web'] ?: 'clarto.es').'" style="text-decoration:none">'
                .'<img src="'.$e(asset('brand/clarto-solutions-correo.png')).'" width="200" height="48" alt="'.$e($d['brand']).'" style="display:block;border:0;width:200px;height:48px"></a>')
            .$row('padding:8px 0 0;font-size:13px;line-height:1.55', implode('<br>', array_filter([
                trim((filled($d['claim']) ? '<span style="font-style:italic;color:'.self::GREEN.'">'.$e($d['claim']).'</span>' : '')
                    .(filled($d['activity']) ? ' <span style="color:#555">· '.$e($d['activity']).'</span>' : '')),
                $contact,
            ])))
            .(filled($d['offices']) ? $row('padding:8px 0 0;font-size:11px;color:#777;line-height:1.45', $e($d['offices'])) : '')
            .(filled($d['notice']) ? $row('padding:8px 0 0;font-size:10px;color:#999;line-height:1.4', $e($d['notice'])
                .(filled($d['privacy']) ? ' <a href="'.$e($d['privacy']).'" style="color:#999">'.$e(Str::after($d['privacy'], '://')).'</a>.' : '')) : '')
            .'</table>';
    }

    /** The same footer as plain text (text part of the e-mail and the communication's log). */
    public static function text(Authenticatable $user, int|string $teamId): string
    {
        $d = self::data($user, $teamId);

        return implode("\n", array_filter(['--', $d['name'], $d['line'], trim($d['brand'].(filled($d['claim']) ? ' · '.$d['claim'] : '')), $d['activity'],
            implode(' · ', array_filter([filled($d['phone']) ? 'T. '.$d['phone'] : null, $d['email'], $d['web']])), $d['offices']]));
    }

    /** @return array{name: string, line: string, brand: string, claim: string, activity: string, phone: string, email: string, web: string, offices: string, notice: string, privacy: string} */
    private static function data(Authenticatable $user, int|string $teamId, ?string $line = null): array
    {
        $site = rescue(fn () => app(\Liberu\Foundation\Settings\Settings\SiteSettings::class), null, report: false);
        $pie = (array) config('clarto.pie_correo');
        $email = (string) (config('clarto.empresa.correo') ?: rescue(fn () => MailSetting::query()->value('from_address'), null, report: false) ?: ($site->site_email ?? config('mail.from.address')));

        return [
            'name' => (string) ($user->name ?? ''),
            'line' => $line !== null ? trim(strip_tags($line)) : self::line($user, $teamId),
            'brand' => (string) ($pie['marca'] ?? config('app.name')),
            'claim' => (string) ($pie['lema'] ?? ''),
            'activity' => (string) ($pie['actividad'] ?? ''),
            'phone' => (string) (self::siteValue($site, 'site_phone') ?: config('clarto.empresa.telefono')),
            'email' => $email,
            'web' => (string) ($pie['web'] ?? Str::after($email, '@')),
            'offices' => (string) ($pie['oficinas'] ?? ''),
            'notice' => (string) ($pie['aviso'] ?? ''),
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
