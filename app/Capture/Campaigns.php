<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Campaign;
use App\Capture\Models\Event;
use App\Capture\Models\Line;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use App\Casafari\Models\Area;
use App\Casafari\Models\Lead;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/** Campaigns: what they need before being turned on, whom they would write to, and putting their messages in the queue. */
final class Campaigns
{
    /** Cancelled for these, a message is not taken up again. */
    private const FINAL = ['baja', 'ha_respondido', 'fin_de_secuencia', 'datos_retirados'];

    /**
     * What is still missing before it can be turned on, in words.
     *
     * @return list<string>
     */
    public static function missing(Campaign $campaign): array
    {
        $settings = Settings::forTeam($campaign->team_id);
        $t = fn (string $key, array $r = []): string => __('captacion.campanas.falta.'.$key, $r);
        $missing = [];
        foreach ($campaign->perfiles as $profile) {
            foreach (['inicial', ...($campaign->seguimiento_dias !== null && Profiles::rules($settings, $profile)['seguimiento'] ? ['seguimiento'] : [])] as $stage) {
                if (Text::approved($campaign->team_id, $stage, $campaign->idioma, $profile, $campaign->getKey()) === null) {
                    $missing[] = $t('texto', ['etapa' => mb_strtolower(__('captacion.etapas.'.$stage)), 'perfil' => __('captacion.perfiles.'.$profile)]);
                }
            }
        }
        $missing = [...$missing, ...array_map($t, self::missingNotice($settings))];
        if (Clock::next(now(), $campaign->dias, $campaign->ventanas) === null) {
            $missing[] = $t('horario');
        }

        return $missing;
    }

    /**
     * What the law wants in a first message: where their data is explained and how to say no. Asked again before each one.
     *
     * @return list<string>
     */
    public static function missingNotice(Settings $settings): array
    {
        return [...(blank($settings->get('privacidad_url')) ? ['privacidad'] : []), ...(str_contains(mb_strtoupper((string) $settings->get('pie_inicial')), 'BAJA') ? [] : ['pie'])];
    }

    /** @throws CaptureException */
    public static function activate(Campaign $campaign): void
    {
        $missing = self::missing($campaign);
        if ($missing !== []) {
            throw new CaptureException(implode(' ', $missing));
        }
        $campaign->forceFill(['estado' => 'activa', 'activada_en' => now(), 'activada_por' => auth()->id()])->save();
        Event::log($campaign->team_id, 'campana', $campaign->nombre, from: null, to: 'activa');
    }

    /** Paused or put away: what was waiting is not sent any more. */
    public static function halt(Campaign $campaign, string $state): int
    {
        $from = $campaign->estado;
        $campaign->forceFill(['estado' => $state])->save();
        $cancelled = self::cancelPending($campaign, 'campana_parada');
        Event::log($campaign->team_id, 'campana', $campaign->nombre, from: $from, to: $state);

        return $cancelled;
    }

    public static function cancelPending(Campaign $campaign, string $why): int
    {
        // Appointments, mandates and whatever has been agreed with the owner go on: they are not the campaign's any more.
        return $campaign->messages()->where('estado', 'pendiente')->whereIn('etapa', ['inicial', 'seguimiento'])->update(['estado' => 'cancelado', 'motivo' => $why, 'updated_at' => now()]);
    }

    /** A draft with the same settings and its own copy of its texts, also as drafts. */
    public static function copy(Campaign $campaign): Campaign
    {
        return DB::transaction(function () use ($campaign): Campaign {
            $copy = $campaign->fresh()->replicate(['activada_en', 'activada_por'])->fill(['nombre' => mb_strimwidth(__('captacion.campanas.copia_de', ['nombre' => $campaign->nombre]), 0, 118, '…'), 'estado' => 'borrador']);
            $copy->save();
            foreach ($campaign->texts()->where('estado', 'aprobado')->get() as $text) {
                Text::draft([...$text->only([...Text::KEY, 'elemento', 'cuerpo']), 'campaign_id' => $copy->getKey()]);
            }

            return $copy;
        });
    }

    public static function covers(Campaign $campaign, Opportunity $on): bool
    {
        if (! in_array($on->perfil, $campaign->perfiles, true)) {
            return false;
        }

        return blank($campaign->zonas) || $on->prueba || Area::query()->where('team_id', $campaign->team_id)->whereKey($campaign->zonas)->get()->contains(fn (Area $area): bool => in_array($on->ine, $area->municipios, true));
    }

    /**
     * Whom it would write to right now and why not to the others. It writes nothing.
     *
     * @return array{total: int, listos: int, motivos: array<string, int>}
     */
    public static function simulate(Campaign $campaign): array
    {
        $settings = Settings::forTeam($campaign->team_id);
        $why = [];
        $total = 0;
        foreach (Opportunity::query()->where('team_id', $campaign->team_id)->whereIn('perfil', $campaign->perfiles)->whereIn('estado', ['elegible', 'pendiente_permiso', 'autorizado'])->with('lead')->lazyById(200) as $on) {
            if (! self::covers($campaign, $on)) {
                continue;
            }
            $total++;
            $reason = $on->refusal() ?? (self::busy($on) || self::written($settings, $on) ? 'ya_en_secuencia' : (self::compose($campaign, $on, 'inicial')['falta'] !== [] ? 'faltan_datos' : 'listo'));
            $why[$reason] = ($why[$reason] ?? 0) + 1;
        }
        arsort($why);

        return ['total' => $total, 'listos' => $why['listo'] ?? 0, 'motivos' => array_diff_key($why, ['listo' => 1])];
    }

    /** Puts the first message of whoever may be written to in the queue, once each. Another advert of somebody already being written to does not wait for anything: it is lost. */
    public static function plan(Settings $settings): int
    {
        $campaigns = Campaign::query()->where('team_id', $settings->team_id)->where('estado', 'activa')->orderBy('id')->get();
        $planned = 0;
        foreach ($campaigns->isEmpty() ? [] : Opportunity::query()->where('team_id', $settings->team_id)->where('estado', 'autorizado')->with('lead')->lazyById(200) as $on) {
            if ($planned >= 100) {
                break;
            }
            $campaign = $campaigns->first(fn (Campaign $campaign): bool => self::covers($campaign, $on));
            if ($campaign === null || $on->refusal() !== null || self::written($settings, $on)) {
                continue;
            }
            if (self::busy($on)) {
                Funnel::move($on, 'perdido', 'mismo_propietario');

                continue;
            }
            $planned += self::queue($settings, $campaign, $on, 'inicial', now()) ? 1 : 0;
        }

        return $planned;
    }

    public static function queue(Settings $settings, Campaign $campaign, Opportunity $on, string $stage, Carbon $from): bool
    {
        $at = Clock::next($from, $campaign->dias, $campaign->ventanas);
        $made = $at === null ? null : Message::query()->firstOrCreate(['clave' => self::key($settings, $stage.':'.$campaign->getKey().':'.$on->getKey())],
            ['team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'campaign_id' => $campaign->getKey(), 'etapa' => $stage, 'enviar_en' => $at]);
        if ($made === null) {
            return false;
        }
        if (! $made->wasRecentlyCreated) {
            // It never went out and what held it back is over: the campaign goes on, the permission is there again...
            if ($made->estado !== 'cancelado' || in_array($made->motivo, self::FINAL, true) || ($made->motivo === 'faltan_datos' && self::compose($campaign, $on, $stage)['falta'] !== [])) {
                return false;
            }
            $made->forceFill(['estado' => 'pendiente', 'motivo' => null, 'enviar_en' => $at])->save();
        }
        $on->forceFill(['campaign_id' => $campaign->getKey()])->save();

        return true;
    }

    /** What was simulated does not count when it is for real. */
    public static function key(Settings $settings, string $key): string
    {
        return ($settings->get('simulacion') ? 'sim'.$settings->version.':' : '').$key;
    }

    /** The same owner is already in a sequence, for this home or for another. */
    public static function busy(Opportunity $on): bool
    {
        return $on->telefono_hash !== null && Opportunity::query()->where('team_id', $on->team_id)->where('telefono_hash', $on->telefono_hash)->whereKeyNot($on->getKey())
            ->where(fn ($q) => $q->whereIn('estado', Funnel::BUSY)->orWhereHas('messages', fn ($q) => $q->whereIn('estado', ['pendiente', 'enviando']))
                ->orWhere(fn ($q) => $q->where('estado', 'autorizado')->whereHas('messages', fn ($q) => $q->where('estado', 'error'))))->exists();
    }

    /** Another first message is waiting, went out or may have arrived, whatever its campaign: nobody gets two. */
    public static function written(Settings $settings, Opportunity $on, ?Message $but = null): bool
    {
        return $on->messages()->where('etapa', 'inicial')->where('estado', '!=', 'cancelado')->where('clave', 'like', self::key($settings, 'inicial:').'%')->when($but, fn ($q) => $q->whereKeyNot($but->getKey()))->exists();
    }

    /**
     * The message as it would be read, with the approved version of its text. What it needs and is not known is said, never
     * made up.
     *
     * @param  array<string, ?string>  $more
     * @return array{texto: ?Text, cuerpo: string, falta: list<string>}
     */
    public static function compose(?Campaign $campaign, Opportunity $on, string $stage, array $more = [], ?Text $text = null): array
    {
        $settings = Settings::forTeam($on->team_id);
        $text ??= Text::approved($on->team_id, $stage, $campaign->idioma ?? 'es', $on->perfil, $campaign?->getKey(), (int) $on->getKey(), $on->analisis['objecion'] ?? null);
        if ($text === null) {
            return ['texto' => null, 'cuerpo' => '', 'falta' => ['texto']];
        }
        $values = [...self::values($settings, $on, $text), ...$more];
        $missing = [];
        $body = $text->cuerpo.($stage === 'inicial' && filled($settings->get('pie_inicial')) ? "\n\n".$settings->get('pie_inicial') : '');
        // «[[ with {this}|otherwise ]]»
        $body = (string) preg_replace_callback('/\[\[([^\[\]|]*)(?:\|([^\[\]]*))?\]\]/u', function (array $m) use ($values): string {
            preg_match_all('/\{([a-z_]+)\}/', $m[1], $asked);

            return array_any($asked[1], fn (string $key): bool => blank($values[$key] ?? null)) ? ($m[2] ?? '') : $m[1];
        }, $body);
        $body = (string) preg_replace_callback('/\{([a-z_]+)\}/', function (array $m) use ($values, &$missing): string {
            if (blank($values[$m[1]] ?? null)) {
                $missing[] = $m[1];

                return $m[0];
            }

            return (string) $values[$m[1]];
        }, $body);
        $body = str_replace([' de el ', ' a el '], [' del ', ' al '], $body);   // «de {el_inmueble}» → «del piso»

        return ['texto' => $text, 'cuerpo' => $body, 'falta' => array_values(array_unique($missing))];
    }

    /** @return array<string, ?string> */
    private static function values(Settings $settings, Opportunity $on, Text $text): array
    {
        $lead = $on->lead;
        $euros = fn (?float $amount): ?string => $amount === null ? null : number_format($amount, 0, ',', '.').' €';
        $days = $lead?->visto_en === null ? null : (int) $lead->visto_en->diffInDays(now(Clock::TZ)->startOfDay());
        $home = Lang::has('captacion.inmuebles.'.$lead?->tipo) ? __('captacion.inmuebles.'.$lead?->tipo) : __('captacion.inmuebles.otro');

        return [
            'nombre' => filled($on->person()) ? (string) str((string) $on->person())->trim()->before(' ') : null,
            // The INE's «Sagunt/Sagunto» and CASAFARI's «Área de Puig», as somebody would say them.
            'municipio' => (string) str((string) $on->town())->afterLast('/')->replaceStart('Área de ', ''),
            'inmueble' => $lead?->titulo, 'portal' => Lead::portalName($lead?->portal), 'enlace_anuncio' => $lead?->url,
            'tipo_inmueble' => $home, 'el_inmueble' => __('captacion.inmuebles_articulo.'.(in_array($home, (array) __('captacion.inmuebles_femeninos'), true) ? 'ella' : 'el'), ['inmueble' => $home]),
            'dias_publicado' => $days === null ? null : trans_choice('captacion.dias', $days, ['n' => $days]), 'fecha_publicacion' => $lead?->visto_en?->format('d/m/Y'),
            'perfil' => $on->perfil === null ? null : __('captacion.perfiles.'.$on->perfil),
            'precio_anterior' => $euros($lead?->precio_antes), 'precio_actual' => $euros($lead?->precio), 'servicio' => $on->servicio?->activo ? $on->servicio->nombre : null,
            'enlace_privacidad' => $settings->get('privacidad_url'), 'web_clarto' => $settings->get('web'), 'comercial' => $on->responsable?->name,
            'enlace_datos' => ($on->encargo['enlace'] ?? null), 'enlace_propuestas' => str_contains($text->cuerpo, '{enlace_propuestas}') ? SalesDocument::link($on->team_id) : null, 'enlace_firma' => Mandates::signLink($on), 'motivacion' => $on->motivacion,
        ];
    }

    /** Is there anywhere to send from? */
    public static function lineReady(int $teamId): bool
    {
        return Line::query()->where('team_id', $teamId)->first()?->ready() ?? false;
    }
}
