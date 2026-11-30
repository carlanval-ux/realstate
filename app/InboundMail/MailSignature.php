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

    public static function defaultHtml(User $user): string
    {
        $site = rescue(fn () => app(\Liberu\Foundation\Settings\Settings\SiteSettings::class), null, report: false);
        $email = (string) (rescue(fn () => MailSetting::query()->value('from_address'), null, report: false) ?: ($site->site_email ?? config('mail.from.address')));
        $domain = Str::after($email, '@');
        $e = fn (?string $s) => e((string) $s);
        $lines = array_filter([
            '<strong>'.$e($user->name).'</strong>',
            $e(self::siteValue($site, 'site_name') ?: config('app.name')),
            filled(self::siteValue($site, 'site_phone')) ? 'Tel. '.$e(self::siteValue($site, 'site_phone')) : null,
            filled($email) ? '<a href="mailto:'.$e($email).'">'.$e($email).'</a>' : null,
            filled($domain) ? '<a href="https://'.$e($domain).'">'.$e($domain).'</a>' : null,
        ]);

        return '<p>--<br>'.implode('<br>', $lines).'</p>';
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
