<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One version of one text. The same text (campaign, profile, stage, objection, language and variant) has many versions and
 * one approved at most, the only one that is sent. Editing never touches a version: it makes the next one, as a draft.
 *
 * What depends on something not always known goes between double brackets, with what to say otherwise after the bar:
 * «Hola[[, {nombre}]]», «[[tu anuncio en {portal}|tu anuncio]]».
 *
 * @property ?int $campaign_id only for that campaign; null is the library, for all of them
 * @property ?string $perfil null is for any profile
 * @property string $etapa one of STAGES
 * @property ?string $objecion what the owner says, for the texts that answer it; one of OBJECTIONS in what follows the call
 * @property ?string $variante null is the control; «B», «C»… are tried against it
 * @property ?string $elemento the one thing the variant changes, one of ELEMENTS
 * @property string $estado one of STATES
 */
final class Text extends Model
{
    public const STAGES = ['inicial', 'seguimiento', 'entrante', 'objecion', 'cita', 'recordatorio', 'reagendar', 'retomar',
        'tras_llamada', 'seguir_1', 'seguir_2', 'seguir_3', 'propuesta_envio', 'propuesta_1', 'propuesta_2', 'propuesta_3',
        'datos', 'datos_1', 'datos_2', 'datos_3', 'firma', 'firma_1', 'firma_2', 'firma_3', 'firmado'];

    public const VARIANTS = ['B', 'C', 'D'];

    public const ELEMENTS = ['economico', 'valor', 'pregunta', 'longitud', 'personalizacion', 'honorarios'];

    /** What an owner may say on the call that holds them back: the follow-up may have a text of its own for each. */
    public const OBJECTIONS = ['honorarios', 'exclusividad', 'confianza', 'por_su_cuenta', 'precio', 'plazo'];

    public const STATES = ['borrador', 'aprobado', 'retirado'];

    public const LANGUAGES = ['es', 'ca', 'en', 'fr', 'de'];

    public const VARIABLES = ['nombre', 'portal', 'municipio', 'tipo_inmueble', 'el_inmueble', 'inmueble', 'precio_actual', 'precio_anterior', 'dias_publicado', 'fecha_publicacion', 'enlace_anuncio', 'perfil', 'servicio', 'comercial',
        'modalidad', 'fecha_cita', 'hora_cita', 'enlace_videollamada', 'telefono_llamada', 'enlace_propuesta', 'enlace_datos', 'enlace_firma', 'enlace_privacidad', 'web_clarto', 'motivacion'];

    public const KEY = ['team_id', 'campaign_id', 'perfil', 'etapa', 'objecion', 'idioma', 'variante'];

    protected $table = 'clarto_captacion_texts';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'borrador', 'version' => 1, 'idioma' => 'es'];

    protected function casts(): array
    {
        return ['aprobado_en' => 'datetime', 'version' => 'integer'];
    }

    /**
     * The next version of that text, as a draft.
     *
     * @param  array<string, mixed>  $data
     */
    public static function draft(array $data): self
    {
        $data = [...array_fill_keys(self::KEY, null), 'idioma' => 'es', ...$data];

        return DB::transaction(function () use ($data): self {
            $text = new self([...array_intersect_key($data, array_flip([...self::KEY, 'elemento', 'cuerpo'])), 'creado_por' => auth()->id()]);
            $text->version = (int) $text->versions()->max('version') + 1;
            $text->save();
            Event::log($text->team_id, 'texto', $text->label().' · v'.$text->version);

            return $text;
        });
    }

    /** From now on this version is the one sent, also in what is still waiting. */
    public function approve(): void
    {
        DB::transaction(function (): void {
            $this->versions()->where('estado', 'aprobado')->whereKeyNot($this->getKey())->update(['estado' => 'retirado']);
            $this->forceFill(['estado' => 'aprobado', 'aprobado_por' => auth()->id(), 'aprobado_en' => now()])->save();
            Event::log($this->team_id, 'texto', __('captacion.mensajes.evento_aprobado', ['texto' => $this->label(), 'v' => $this->version]));
        });
    }

    /** @return Builder<self> every version of this same text */
    public function versions(): Builder
    {
        $query = self::query();
        foreach (self::KEY as $key) {
            $this->{$key} === null ? $query->whereNull($key) : $query->where($key, $this->{$key});
        }

        return $query;
    }

    /**
     * The text to send: the campaign's before the library's, the one for what they objected before the one for any, and
     * the profile's likewise. With variants on trial each owner always gets the same one, by turns.
     */
    public static function approved(int $teamId, string $stage, string $language, ?string $profile = null, ?int $campaignId = null, int $turn = 0, ?string $objection = null): ?self
    {
        $some = self::query()->where(['team_id' => $teamId, 'etapa' => $stage, 'idioma' => $language, 'estado' => 'aprobado'])
            ->where(fn (Builder $q) => $q->whereNull('campaign_id')->orWhere('campaign_id', $campaignId))
            ->where(fn (Builder $q) => $q->whereNull('perfil')->orWhere('perfil', $profile))
            ->where(fn (Builder $q) => $q->whereNull('objecion')->orWhere('objecion', $objection))
            ->orderByRaw('campaign_id is null, objecion is null, perfil is null, variante is not null, variante')->get();
        $same = $some->where('campaign_id', $some->first()?->campaign_id)->where('objecion', $some->first()?->objecion)->where('perfil', $some->first()?->perfil)->values();

        return $same->isEmpty() ? null : $same[$turn % $same->count()];
    }

    /** Why that text cannot be used, or null: variables that do not exist, brackets left open or a phone number inside. */
    public static function problem(string $body): ?string
    {
        if (preg_match('/\[\[|\]\]/', (string) preg_replace('/\[\[[^\[\]]*\]\]/u', '', $body)) === 1) {
            return __('captacion.mensajes.corchetes');
        }
        preg_match_all('/\{([^{}]*)\}/u', $body, $found);
        $unknown = array_diff($found[1], self::VARIABLES);
        if ($unknown !== []) {
            return __('captacion.mensajes.variable_desconocida', ['v' => '{'.implode('}, {', $unknown).'}']);
        }

        return preg_match('/(?:\d[\s.\-]?){9,}/', $body) === 1 ? __('captacion.mensajes.sin_telefonos') : null;
    }

    public function label(): string
    {
        return implode(' · ', array_filter([__('captacion.etapas.'.$this->etapa), $this->perfil ? __('captacion.perfiles.'.$this->perfil) : null, $this->objecion !== null && in_array($this->objecion, self::OBJECTIONS, true) ? __('captacion.objeciones.'.$this->objecion) : $this->objecion, $this->variante ? __('captacion.mensajes.variante', ['v' => $this->variante]) : null]));
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** @return BelongsTo<User, $this> */
    public function aprobadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }
}
