<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Models\MailSetting;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Pie de correo» of each staff member in a company: inserted (editable) at the end of every reply written in
 * «Correo entrante». Until they save their own, a default built from the panel's data: name, company, phone,
 * sender address (Outgoing mail) and web.
 */
final class MailSignature extends Model
{
    protected $table = 'clarto_mail_signatures';

    protected $guarded = ['id'];

    public static function htmlFor(User $user, int|string $teamId): string
    {
        $saved = self::query()->where('team_id', $teamId)->where('user_id', $user->getKey())->value('html');

        return filled($saved) ? (string) $saved : self::defaultHtml($user);
    }

    public static function store(User $user, int|string $teamId, string $html): void
    {
        self::query()->updateOrCreate(['team_id' => $teamId, 'user_id' => $user->getKey()], ['html' => InboundMails::sanitize($html)]);
    }

    /**
     * Identity v2.0: the company footer the owner saved for the team (config clarto.pie_correo), ordered like the
     * manual's signature — the person's name first, then CLARTO SOLUTIONS, claim and activity, «T. · E. · web», offices
     * and the confidentiality notice. Only tags the reply editor keeps (no styles or images: the sanitizer drops them)
     * and no tel: link (not an allowed scheme), so the phone is plain text.
     */
    public static function defaultHtml(User $user): string
    {
        $site = rescue(fn () => app(\Liberu\Foundation\Settings\Settings\SiteSettings::class), null, report: false);
        $pie = (array) config('clarto.pie_correo');
        $email = (string) (config('clarto.empresa.correo') ?: rescue(fn () => MailSetting::query()->value('from_address'), null, report: false) ?: ($site->site_email ?? config('mail.from.address')));
        $phone = (string) (self::siteValue($site, 'site_phone') ?: config('clarto.empresa.telefono'));
        $web = (string) ($pie['web'] ?? Str::after($email, '@'));
        $e = fn (?string $s) => e((string) $s);
        $contact = array_filter([
            filled($phone) ? 'T. '.$e($phone) : null,
            filled($email) ? 'E. <a href="mailto:'.$e($email).'">'.$e($email).'</a>' : null,
            filled($web) ? '<a href="https://'.$e($web).'">'.$e($web).'</a>' : null,
        ]);
        $lines = array_filter([
            '<strong>'.$e($user->name).'</strong>',
            '<strong>'.$e($pie['marca'] ?? config('app.name')).'</strong>',
            $e($pie['lema'] ?? null),
            $e($pie['actividad'] ?? null),
            implode(' · ', $contact),
        ]);
        $html = '<p>--<br>'.implode('<br>', $lines).'</p>';
        if (filled($pie['oficinas'] ?? null)) {
            $html .= '<p><small>'.$e($pie['oficinas']).'</small></p>';
        }
        if (filled($pie['aviso'] ?? null)) {
            $privacy = (string) ($pie['privacidad'] ?? '');
            $html .= '<p><small>'.$e($pie['aviso']).($privacy !== '' ? ' <a href="'.$e($privacy).'">'.$e(Str::after($privacy, '://')).'</a>.' : '').'</small></p>';
        }

        return $html;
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
