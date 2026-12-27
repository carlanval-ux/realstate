<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use Illuminate\Support\Carbon;

/**
 * What is written by itself after each thing: the call, a proposal, the data of the mandate, its signature. The days are
 * the company's («Ajustes») and one starts where another ends: nobody is in two at the same time. Everything goes through
 * Sender, which asks again before each message.
 */
final class Sequences
{
    /** By e-mail too when there is one: what the owner has asked for or agreed, never promotion. */
    public const BOTH = ['cita', 'recordatorio', Proposals::STAGE, 'datos', 'datos_1', 'datos_2', 'datos_3', 'firma', 'firma_1', 'firma_2', 'firma_3', 'firmado'];

    /** Which one a stage belongs to. */
    public static function of(string $stage): ?string
    {
        return array_find_key(Settings::DEFAULTS['secuencias'], fn (array $steps): bool => isset($steps[$stage]));
    }

    public static function start(Opportunity $on, string $which): void
    {
        self::stopAll($on, 'otra_secuencia');
        $settings = Settings::forTeam($on->team_id);
        $run = $on->getKey().':'.$which.':'.now()->getTimestamp();
        foreach ((array) ($settings->get('secuencias')[$which] ?? []) as $stage => $days) {
            if ($days === null || $days === '' || ! isset(Settings::DEFAULTS['secuencias'][$which][$stage])) {
                continue;
            }
            self::one($on, $stage, $run.':'.$stage, (int) $days === 0 ? now() : Clock::workingDaysAfter(now(), (int) $days, (array) $settings->get('dias')));
        }
    }

    public static function stop(Opportunity $on, string $which, string $why): int
    {
        return $on->messages()->where('estado', 'pendiente')->whereIn('etapa', array_keys(Settings::DEFAULTS['secuencias'][$which]))->update(['estado' => 'cancelado', 'motivo' => $why, 'updated_at' => now()]);
    }

    public static function stopAll(Opportunity $on, string $why): void
    {
        foreach (array_keys(Settings::DEFAULTS['secuencias']) as $which) {
            self::stop($on, $which, $why);
        }
    }

    /** The day they asked for: until then nothing else is written and nothing is closed. */
    public static function later(Opportunity $on, Carbon $day): void
    {
        self::stopAll($on, 'fecha_acordada');
        $settings = Settings::forTeam($on->team_id);
        $at = Clock::next($day->copy()->setTimezone(Clock::TZ)->startOfDay(), (array) $settings->get('dias'), (array) $settings->get('ventanas')) ?? $day;
        $on->messages()->where('estado', 'pendiente')->where('etapa', 'retomar')->update(['estado' => 'cancelado', 'motivo' => 'fecha_acordada', 'updated_at' => now()]);
        $on->forceFill(['seguir_en' => $at])->save();
        self::one($on, 'retomar', $on->getKey().':retomar:'.$at->toDateString().':'.now()->getTimestamp(), $at);   // the same day may be asked for again
    }

    /**
     * One message, by each way it goes. Without an approved text it is not queued.
     *
     * @param  list<string>  $by  the ways it may go
     */
    public static function one(Opportunity $on, string $stage, string $key, Carbon $when, array $by = ['whatsapp', 'email']): void
    {
        if ($on->refusal() !== null || Text::approved($on->team_id, $stage, $on->campaign->idioma ?? 'es', $on->perfil, $on->campaign_id, objection: $on->analisis['objecion'] ?? null) === null) {
            return;
        }
        $settings = Settings::forTeam($on->team_id);
        $ways = ['whatsapp', ...(in_array($stage, self::BOTH, true) && $on->email() !== null && ! self::sentByDocuseal($stage) ? ['email'] : [])];
        foreach (array_intersect($ways, $by) as $way) {
            Message::query()->firstOrCreate(['clave' => Campaigns::key($settings, $key.($way === 'email' ? ':email' : ''))],
                ['team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'campaign_id' => $on->campaign_id, 'etapa' => $stage, 'canal' => $way, 'enviar_en' => $when]);
        }
    }

    /** DocuSeal sends its own invitation: ours would be the same e-mail twice. */
    private static function sentByDocuseal(string $stage): bool
    {
        return $stage === 'firma' && config('firma.driver') === 'docuseal' && (bool) config('firma.docuseal.send_email');
    }
}
