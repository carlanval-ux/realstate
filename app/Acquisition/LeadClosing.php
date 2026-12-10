<?php

declare(strict_types=1);

namespace App\Acquisition;

use App\Communications\Communications;
use App\Models\Communication;
use App\Models\WhatsAppLine;
use App\Modules\ClartoModules;
use App\Valuations\GhlValuationSync;
use App\Valuations\ReportData;
use App\Valuations\ValuationRequest;
use App\WhatsApp\Phone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cierre automático de leads de valoración (orquestacion/cierre-automatico-leads.md, D1–D5 approved 10/12/2026).
 *
 * Each GHL opportunity (property) gets a closing date: request + the client's selling horizon (§2). On that date the
 * daily run (working days, 9:00) walks the tree of §3 and, if nothing stops it, plans ONE WhatsApp in the 17:30–18:30
 * window (or asks GHL for the e-mail when there is no WhatsApp). The reply is classified with simple rules (§3.2) and
 * written to `cierre_respuesta`; GHL (WF-15) sets the status, stage, loss reason, tasks and e-mails. No reply: e-mail
 * after 3 working days, «Sin respuesta» 7 days after the last message (D2). At most 2 reschedules and never past 24
 * months from the request (D3). Service message (§5): no commercial consent needed; BAJA, DND and «no-contactar» always
 * respected. Off unless CIERRE_LEADS_ACTIVO=true: until then nothing is sent and nothing is written to GHL.
 *
 * Contract with GHL (§7.4): the panel writes cierre_fecha, cierre_respuesta, cierre_rondas, situacion_comercial (opportunity),
 * cierre_inmueble (contact), the tags cierre-en-curso / cierre-correo / cierre-revisar and notes; it never sets Lost.
 */
final class LeadClosing extends Model
{
    /** The number the client answers → value of `cierre_respuesta` (SINGLE_OPTIONS in GHL). */
    public const RESPUESTAS = [1 => 'Vendido', 2 => 'Quiere vender', 3 => 'Más adelante', 4 => 'No quiere vender'];

    /** A closing message went out and a reply is awaited. */
    public const EN_CURSO = ['enviado', 'recordado', 'esperando_urgente'];

    /** plazo_venta (GHL) => [months, variant] (§2, D1); «Solo quiero conocer el valor» is counted in days. */
    public const PLAZOS = [
        'Menos de 3 meses' => [3, 'u'], 'De 3 a 6 meses' => [6, 'm'], 'De 6 a 12 meses' => [12, 'm'],
        'Más de 12 meses' => [12, 'l'], 'Solo quiero conocer el valor' => [0, 'v'], 'No indicado' => [6, 'm'],
    ];

    private const NO_VIVIENDA = ['local', 'terreno', 'nave', 'oficina', 'garaje', 'trastero', 'solar', 'parcela'];

    /**
     * Texts of §4, de tú, signed «Equipo CLARTO». Keyed by language (idioma of the GHL contact, «es · Español» → es):
     * a language without texts gets a task for Susel instead of the message (§3.3). PR #143 can add «ca» and «en».
     */
    public const TEXTS = ['es' => [
        'intro' => [
            'u' => 'Hace unos 3 meses pediste la valoración de {inmueble} y nos dijiste que querías vender pronto',
            'm' => 'Hace unos meses pediste la valoración de {inmueble}',
            'l' => 'Hace un año pediste la valoración de {inmueble} y nos dijiste que venderías más adelante',
            'v' => 'Hace un par de meses pediste la valoración de {inmueble} solo para conocer su valor',
        ],
        'pregunta' => [
            'u' => '. ¿Cómo va?',
            'm' => ' y queremos saber en qué punto estás, para no escribirte de más.',
            'l' => '. ¿Ha llegado el momento?',
            'v' => '. Por si algo ha cambiado:',
            'cuenta' => '. La última vez nos contaste que lo estabas anunciando por tu cuenta. ¿Cómo va?',
            'agencia' => '. La última vez nos contaste que lo tenías con una agencia. ¿Cómo va?',
        ],
        'opciones' => [
            'u' => "1. Ya está vendido.\n2. Sigo queriendo vender.\n3. Lo dejo para más adelante.\n4. Ya no quiero vender.",
            'm' => "1. Ya está vendido.\n2. Sigo queriendo vender.\n3. Lo dejo para más adelante.\n4. Ya no quiero vender.",
            'l' => "1. Ya está vendido.\n2. Sí, quiero vender.\n3. Todavía no, más adelante.\n4. Ya no quiero vender.",
            'v' => "1. Ya está vendido.\n2. Me estoy planteando vender.\n3. Quizá más adelante.\n4. No voy a vender.",
            'cuenta' => "1. Ya está vendido.\n2. Sigue a la venta y me vendría bien vuestra ayuda.\n3. Lo dejo para más adelante.\n4. Lo sigo llevando yo.",
            'agencia' => "1. Ya está vendido.\n2. Sigue sin venderse y quiero hablar con vosotros.\n3. Lo dejo para más adelante.\n4. Sigo con mi agencia.",
        ],
        'saludo' => 'Hola, {nombre}. Te escribimos desde CLARTO. ',
        'pie' => "Responde solo con el número.\nEquipo CLARTO\nSi prefieres que no te escribamos, responde BAJA.",
        'a1_ab' => "¡Enhorabuena, {nombre}! Gracias por contárnoslo: cerramos tu solicitud. Si no te importa, una última cosa: ¿lo vendiste con una agencia (responde A) o por tu cuenta (responde B)?\nSi necesitas ayuda con los papeles o los impuestos de la venta, aquí nos tienes. Y si te hemos entendido mal, respóndenos.\nEquipo CLARTO",
        'a1' => "¡Enhorabuena, {nombre}! Gracias por contárnoslo: cerramos tu solicitud.\nSi necesitas ayuda con los papeles o los impuestos de la venta, aquí nos tienes. Y si te hemos entendido mal, respóndenos.\nEquipo CLARTO",
        'a2' => "Perfecto, {nombre}. Se lo pasamos ahora al equipo y te llamamos muy pronto para retomarlo. Si prefieres que sea por la mañana o por la tarde, dínoslo aquí.\nEquipo CLARTO",
        'a3' => "Entendido, {nombre}. Te volvemos a escribir dentro de unos meses. Si prefieres un mes concreto, dínoslo aquí y lo apuntamos.\nEquipo CLARTO",
        'a4' => "Gracias por decírnoslo, {nombre}. Cerramos tu solicitud y no te escribiremos más sobre ella. Si algún día cambias de idea, nos tienes en este mismo número o en clarto.es. Y si te hemos entendido mal, respóndenos.\nEquipo CLARTO",
        'a0' => "Gracias, {nombre}. Lo lee ahora una persona del equipo y te contesta en breve.\nEquipo CLARTO",
        'u2' => "Perfecto, {nombre}. Si quieres vender ya, te proponemos esto: un asesor de CLARTO va a ver {inmueble}, sin coste y sin compromiso, y en esa misma visita fijamos contigo el precio de salida y revisamos los papeles. Somos abogados, consultores y gestores, y llevamos la venta hasta la firma ante notario.\nResponde con el día y si te viene mejor por la mañana o por la tarde, y lo dejamos cerrado. Si no sabemos de ti en una semana, entenderemos que ya no lo necesitas y cerraremos tu solicitud.\nEquipo CLARTO\nSi prefieres que no te escribamos, responde BAJA.",
    ]];

    protected $table = 'clarto_lead_closings';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'solicitud_at' => 'date', 'fecha' => 'date', 'fecha_ghl' => 'date', 'revisar_at' => 'date', 'pregunta_ab' => 'boolean',
            'iniciado_at' => 'datetime', 'send_after' => 'datetime', 'window_end' => 'datetime', 'enviado_at' => 'datetime', 'vence_at' => 'datetime', 'respondido_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ValuationRequest, $this> */
    public function valuationRequest(): BelongsTo
    {
        return $this->belongsTo(ValuationRequest::class);
    }

    /** The owner's switch (CIERRE_LEADS_ACTIVO, off by default) and a GHL token. */
    public static function active(): bool
    {
        return (bool) config('valoraciones.cierre.activo') && filled(config('ghl.token'));
    }

    /** §2: request + the upper limit of the declared horizon; 60 days for «only the value». */
    public static function closingDate(Carbon $request, ?string $plazo): Carbon
    {
        [$months] = self::PLAZOS[$plazo] ?? self::PLAZOS['No indicado'];

        return $months === 0 ? $request->copy()->addDays(60) : $request->copy()->addMonthsNoOverflow($months);
    }

    public static function variant(?string $plazo): string
    {
        return (self::PLAZOS[$plazo] ?? self::PLAZOS['No indicado'])[1];
    }

    /** §6.3: never past 24 months from the request. */
    public function maxDate(): Carbon
    {
        return $this->solicitud_at->copy()->addMonthsNoOverflow(24);
    }

    /**
     * GhlValuationSync, once the opportunity is known (§6.1, §6.2): a new request on the property restarts the clock
     * from it, with 0 rounds. Requests before GHL_ALTA_DESDE (L-7) never get an automatic closing.
     */
    public static function register(ValuationRequest $request, string $opportunityId, string $contactId, ?GhlClient $ghl = null): ?self
    {
        if (GhlValuationSync::origin($request) !== 'web_valoracion' || $request->created_at === null) {
            return null;
        }
        $closing = self::query()->firstOrNew(['opportunity_id' => $opportunityId]);
        if ($closing->exists && (int) $closing->valuation_request_id >= (int) $request->getKey()) {
            return $closing;   // the same request again (retry) or an older one
        }
        $plazo = GhlValuationSync::PLAZOS[$request->contact['plazo_venta'] ?? ''] ?? 'No indicado';
        $solicitud = self::day($request->created_at->copy()->timezone(NurturePlan::tz()));
        $closing->fill([
            'team_id' => $request->team_id, 'contact_id' => $contactId, 'valuation_request_id' => $request->getKey(),
            'phone' => Phone::e164((string) ($request->contact['telefono'] ?? '')), 'solicitud_at' => $solicitud, 'plazo' => $plazo,
            'variante' => self::variant($plazo), 'fecha' => self::closingDate($solicitud, $plazo), 'estado' => 'programado', 'rondas' => 0,
            'iniciado_at' => null, 'send_after' => null, 'window_end' => null, 'vence_at' => null, 'etapa' => null, 'revisar_at' => null,
            'respuesta' => null, 'respondido_at' => null, 'pregunta_ab' => false, 'motivo' => 'Solicitud '.$request->reference,
        ])->save();
        if (self::active()) {
            $closing->syncGhl($ghl ?? new GhlClient);
        }

        return $closing;
    }

    /**
     * The daily run (§7.4.3): every open closing is read from GHL; a date changed by hand or an answer set by Susel
     * wins, timers run out, and the due ones walk the tree of §3. $testOnly: the team's test phones, every minute.
     *
     * @return array<string, int>
     */
    public static function tick(?GhlClient $ghl = null, bool $testOnly = false): array
    {
        if (! self::active() || (! $testOnly && ! NurturePlan::isWorkingDay(NurturePlan::today()))) {
            return [];
        }
        $ghl ??= new GhlClient;
        $done = [];
        $query = self::query()->where('estado', '!=', 'cerrado')->orderBy('fecha')->orderBy('solicitud_at')->orderBy('id');
        $testOnly ? $query->whereIn('phone', (array) config('valoraciones.nutricion_whatsapp.prueba_telefonos')) : null;
        // ponytail: one GET per open opportunity per day; a paged /opportunities/search if they grow to thousands.
        foreach ($query->get() as $closing) {
            $result = Cache::lock('cierre:'.$closing->getKey(), 120)->block(10, function () use ($closing, $ghl): string {
                try {
                    return $closing->refresh()->step($ghl);
                } catch (Throwable $e) {
                    report($e);

                    return 'error';
                }
            });
            $done[$result] = ($done[$result] ?? 0) + 1;
        }

        return $done;
    }

    private function step(GhlClient $ghl): string
    {
        if ($this->estado === 'cerrado') {
            return 'cerrado';
        }
        $opp = $ghl->opportunity($this->opportunity_id);
        if ($opp === [] || ($opp['status'] ?? 'open') !== 'open') {   // won, lost, abandoned or deleted: archived
            $this->fill(['estado' => 'cerrado', 'send_after' => null, 'motivo' => 'Oportunidad '.($opp['status'] ?? 'no encontrada').' en GHL'])->save();

            return 'archivado';
        }
        $today = self::day();
        // §6.1: a date changed by a person in GHL wins, without limits.
        $byHand = false;
        $ghlDate = self::date($ghl->value($opp, 'opportunity', 'cierre_fecha'));
        if ($ghlDate !== null && $this->fecha_ghl !== null && $ghlDate->format('Y-m-d') !== $this->fecha_ghl->format('Y-m-d')) {
            $this->fill(['fecha' => $ghlDate, 'fecha_ghl' => $ghlDate, 'revisar_at' => null, 'etapa' => null, 'motivo' => 'Fecha cambiada a mano en GHL'])->save();
            $byHand = true;
        }
        // §7.4.3: an answer chosen by Susel (free text, or a correction) gets its clock.
        $answer = $ghl->value($opp, 'opportunity', 'cierre_respuesta');
        if ($answer !== null && $answer !== $this->respuesta && in_array($this->estado, [...self::EN_CURSO, 'sin_clasificar'], true)) {
            return $this->applyAnswer($answer, $ghl, byHand: true);
        }
        $stage = self::stageNumber($ghl, (string) ($opp['pipelineStageId'] ?? ''));

        return match ($this->estado) {
            'enviado' => $this->vence_at !== null && $this->vence_at->lte(now()) ? $this->startEmail($ghl, reminder: true) : 'esperando',
            'recordado' => $this->vence_at !== null && $this->vence_at->lte(now()) ? $this->applyAnswer('Sin respuesta', $ghl) : 'esperando',
            'esperando_urgente' => match (true) {
                $stage !== null && $stage >= 5 && $stage <= 7 => $this->reschedule($today->copy()->addDays(60), $ghl, 'La etapa ha avanzado tras el «2» urgente'),
                $this->fecha->lte($today) => $this->applyAnswer('Sin respuesta', $ghl),
                default => 'esperando',
            },
            'sin_clasificar' => 'esperando',
            default => $this->due($opp, $stage, $today, $ghl, $byHand),
        };
    }

    /** programado / aplazado: the tree of §3, in its order. @param array<string, mixed> $opp */
    private function due(array $opp, ?int $stage, Carbon $today, GhlClient $ghl, bool $byHand): string
    {
        if ($this->send_after !== null) {
            return 'planificado';
        }
        // WF-12 («más adelante» before the closing) or the advisor changed the horizon: recomputed when it changes (§2).
        $plazo = $ghl->value($opp, 'opportunity', 'plazo_venta');
        if ($plazo !== null && $plazo !== $this->plazo && isset(self::PLAZOS[$plazo]) && ! $byHand && $this->rondas === 0 && $this->respuesta === null) {
            $fecha = self::closingDate($this->solicitud_at, $plazo);
            if ($plazo === 'Más de 12 meses') {
                $fecha = $fecha->max($today->copy()->addMonthsNoOverflow(6));
            }
            $this->fill(['plazo' => $plazo, 'variante' => self::variant($plazo), 'fecha' => $fecha, 'motivo' => 'Plazo de venta cambiado en GHL: '.$plazo])->save();
        }
        $capped = $this->rondas >= 2 || $this->fecha->gte($this->maxDate()) || $today->gte($this->maxDate());
        if ($this->fecha->gt($today)) {
            // §6.3: the cap closes without a message; Susel gets a task 7 days before.
            if ($capped && $this->revisar_at === null && $this->fecha->copy()->subDays(7)->lte($today)) {
                return $this->askReview($ghl, $this->fecha, 'Esta oportunidad se cerrará el '.$this->fecha->format('d/m/Y').' (tope de '.($this->rondas >= 2 ? '2 reprogramaciones' : '24 meses').'): márcala Ganada o cambia la fecha si sigue viva');
            }
            if ($this->fecha_ghl?->format('Y-m-d') !== $this->fecha->format('Y-m-d')) {
                $this->syncGhl($ghl);
            }

            return 'pendiente';
        }

        $contact = $ghl->contact($this->contact_id);
        $tags = array_map('strval', (array) ($contact['tags'] ?? []));
        $noWhatsApp = $this->whatsAppBlocked($contact);
        // no-contactar, or no channel left at all: Lost «baja» without a message.
        if (in_array('no-contactar', $tags, true) || ($noWhatsApp && self::emailBlocked($contact))) {
            return $this->applyAnswer('Baja', $ghl);
        }
        if (array_intersect(['nutricion-activa', 'nutricion-revision'], $tags) !== [] || NurturePlan::query()->where('contact_id', $this->contact_id)->where('estado', 'activo')->exists()) {
            return $this->reschedule($today->copy()->addDays(7), $ghl, 'Nutrición en curso: se aplaza 7 días', 'aplazado');
        }
        $last = $this->lastInteraction($opp, $contact, $ghl);
        if ($last !== null && self::day($last->copy()->timezone(NurturePlan::tz()))->addDays(21)->gt($today)) {
            return $this->reschedule(self::day($last->copy()->timezone(NurturePlan::tz()))->addDays(21), $ghl, 'Conversación reciente ('.$last->timezone(NurturePlan::tz())->format('d/m').'): se aplaza 21 días', 'aplazado');
        }
        $reviewDone = $this->revisar_at !== null && $this->revisar_at->copy()->addDays(14)->lte($today) && $this->etapa === (string) ($opp['pipelineStageId'] ?? '');
        if ((($stage !== null && $stage >= 5 && $stage <= 7) || in_array('cita-agendada', $tags, true)) && ! $reviewDone) {
            $on = $today->copy()->addDays(14);

            return $this->askReview($ghl, $on, 'Plazo de venta cumplido para '.($opp['name'] ?? 'esta oportunidad').': márcala Ganada o Perdida, o cambia la «Fecha de cierre». Si no, el '.$on->format('d/m/Y').' le escribimos', (string) ($opp['pipelineStageId'] ?? ''));
        }
        if (self::query()->where('contact_id', $this->contact_id)->whereKeyNot($this->getKey())
            ->where(fn ($q) => $q->whereIn('estado', [...self::EN_CURSO, 'sin_clasificar'])->orWhereNotNull('send_after'))->exists()) {
            $this->fill(['estado' => 'aplazado', 'motivo' => 'Otro cierre en curso para el mismo contacto'])->save();

            return 'aplazado';
        }
        if ($capped) {
            if ($this->revisar_at === null) {
                $on = $today->copy()->addDays(7);

                return $this->askReview($ghl, $on, 'Esta oportunidad se cerrará el '.$on->format('d/m/Y').' (tope de reprogramaciones o 24 meses): márcala Ganada o cambia la fecha si sigue viva');
            }

            return $this->applyAnswer('No quiere vender', $ghl, note: 'Cierre: tope de 2 reprogramaciones o 24 meses desde la solicitud, sin mensaje');
        }
        $lang = Str::lower(substr((string) $ghl->value($contact, 'contact', 'idioma'), 0, 2)) ?: 'es';
        if (! isset(self::TEXTS[$lang]) && ! $reviewDone) {
            $on = $today->copy()->addDays(14);

            return $this->askReview($ghl, $on, "Plazo de venta cumplido y el cliente habla «{$lang}»: escríbele tú o márcala Ganada o Perdida. Si no, el ".$on->format('d/m/Y').' le escribimos en castellano', (string) ($opp['pipelineStageId'] ?? ''));
        }
        // §9.1: at most N new closings a day (the WhatsApp line is not the official API).
        $started = self::query()->where('iniciado_at', '>=', NurturePlan::today()->timezone(config('app.timezone')))->count();
        if (! NurturePlan::isTestPhone($this->phone) && $started >= max(1, (int) config('valoraciones.cierre.max_dia', 10))) {
            return 'tope_diario';
        }
        if ($this->phone === null || $noWhatsApp || ClartoModules::refusal(ClartoModules::WHATSAPP) !== null) {
            return $this->startEmail($ghl);
        }
        $this->fill(NurturePlan::isTestPhone($this->phone) ? ['send_after' => now(), 'window_end' => now()->addMinutes(30)] : NurturePlan::window($today));
        $this->fill(['iniciado_at' => now(), 'motivo' => 'WhatsApp de cierre planificado'])->save();

        return 'planificado';
    }

    /**
     * Every minute: the planned closing WhatsApp of the window (one per run, max_por_hora shared with the nurture), and
     * the full daily logic for the team's test phones (1 day = N minutes).
     *
     * @return array<string, int>
     */
    public static function runDue(?GhlClient $ghl = null): array
    {
        if (! self::active()) {
            return [];
        }
        $ghl ??= new GhlClient;
        $done = self::tick($ghl, testOnly: true);
        $sent = false;
        foreach (self::query()->whereNotNull('send_after')->where('send_after', '<=', now())->whereIn('estado', ['programado', 'aplazado'])->orderBy('send_after')->limit(50)->get() as $closing) {
            $result = Cache::lock('cierre:'.$closing->getKey(), 120)->block(10, function () use ($closing, $ghl, $sent): string {
                $closing->refresh();
                if ($closing->send_after === null) {
                    return 'nada';
                }
                if (now()->gt($closing->window_end)) {   // never sent late: the line failed all window long → e-mail; else tomorrow
                    if (str_starts_with((string) $closing->motivo, 'Línea')) {
                        return rescue(fn () => $closing->startEmail($ghl), 'error', report: true);
                    }
                    $closing->fill(['send_after' => null, 'window_end' => null, 'iniciado_at' => null, 'motivo' => 'Ventana perdida'])->save();

                    return 'omitido';
                }
                $recent = Communication::query()->where('channel', 'whatsapp')->where('direction', Communication::OUT)->whereIn('source', ['nutricion', 'cierre'])->where('created_at', '>=', now()->subHour())->count();
                if ($sent || $recent >= max(1, (int) config('valoraciones.nutricion_whatsapp.max_por_hora', 30))) {
                    return 'esperando';
                }

                return rescue(fn () => $closing->attempt($ghl), 'error', report: true);
            });
            $done[$result] = ($done[$result] ?? 0) + 1;
            $sent = $sent || $result === 'enviado';
        }

        return $done;
    }

    /** The checks of the nurture (§7.4.4) except the commercial consent, then the send. */
    private function attempt(GhlClient $ghl): string
    {
        $wait = function (string $why): string {
            $this->fill(['motivo' => $why])->save();   // retried while the window is open

            return 'esperando';
        };
        $tomorrow = function (string $why): string {
            $this->fill(['send_after' => null, 'window_end' => null, 'iniciado_at' => null, 'motivo' => $why])->save();   // the daily run picks it again

            return 'omitido';
        };
        $request = $this->valuationRequest;
        if ($request === null) {
            return $tomorrow('Sin solicitud en Liberu');
        }
        if (ClartoModules::refusal(ClartoModules::WHATSAPP) !== null) {
            return $wait('Línea: módulo WhatsApp desactivado');
        }
        $line = WhatsAppLine::forTeam($this->team_id);
        if (! $line->connected() && ! rescue(fn () => $line->refreshFromWaha()->connected(), false, false)) {
            return $wait('Línea WhatsApp no conectada');
        }
        $key = 'cierre:'.$this->opportunity_id.':'.$this->rondas.':'.$this->valuation_request_id;
        if (! NurturePlan::isTestPhone($this->phone)) {
            $today = NurturePlan::today()->timezone(config('app.timezone'));
            if (Communication::query()->where('phone', $this->phone)->where('direction', Communication::OUT)->where('created_at', '>=', $today)->where('idempotency_key', '!=', $key)->exists()) {
                return $tomorrow('Ya hay otro mensaje hoy a este contacto');
            }
            $week = now()->timezone(NurturePlan::tz())->startOfWeek()->timezone(config('app.timezone'));
            if (Communication::query()->where('phone', $this->phone)->where('direction', Communication::OUT)->whereIn('source', ['nutricion', 'valoraciones', 'cierre'])->where('created_at', '>=', $week)->count() >= 3) {
                return $tomorrow('Ya hay tres mensajes esta semana');
            }
        }
        if (GhlWhatsApp::optedOut($this->team_id, $this->phone)) {
            return $this->startEmail($ghl);
        }
        if (Communication::query()->where('team_id', $this->team_id)->where('channel', 'whatsapp')->where('direction', Communication::IN)->where('phone', $this->phone)->where('created_at', '>=', $this->iniciado_at ?? now()->subDay())->exists()) {
            return $tomorrow('Ha escrito por WhatsApp hoy: se revisa mañana');
        }
        try {
            $contact = $ghl->contact($this->contact_id);
        } catch (Throwable $e) {
            report($e);

            return $wait('GHL no responde');
        }
        $tags = array_map('strval', (array) ($contact['tags'] ?? []));
        if ($this->whatsAppBlocked($contact) || array_intersect(['no-contactar', 'cita-agendada', 'cliente-clarto'], $tags) !== []) {
            return $tomorrow('Cambio en GHL antes de enviar: se revisa mañana');
        }
        $this->startClosing($ghl);
        try {
            $c = Communications::send($this->team_id, null, 'whatsapp', (string) $this->phone, $this->text($ghl), [
                'key' => $key, 'source' => 'cierre', 'purpose' => 'servicio', 'related' => $request,
            ]);
        } catch (Throwable $e) {
            return $tomorrow(mb_strimwidth('No enviado: '.$e->getMessage(), 0, 250, '…'));
        }
        if ($c->status !== 'enviado') {
            return $wait(mb_strimwidth('Línea: '.($c->error ?: 'WAHA no lo aceptó'), 0, 250, '…'));
        }
        $this->fill([
            'estado' => 'enviado', 'canal' => 'whatsapp', 'enviado_at' => now(), 'send_after' => null, 'window_end' => null, 'motivo' => null,
            'vence_at' => $this->later(fn (): Carbon => Carbon::parse(NurturePlan::workingDaysAfter(NurturePlan::today(), 3)->format('Y-m-d').' 09:00', NurturePlan::tz()), 3),
            'revisar_at' => null, 'etapa' => null,
        ])->save();
        rescue(fn () => $ghl->note($this->contact_id, 'WhatsApp de cierre CI-'.strtoupper($this->variante).' enviado ('.$this->inmueble().').'), report: true);

        return 'enviado';
    }

    /** Before any closing message: empty answer (so the next one fires WF-15 again), date, rounds, cierre_inmueble and cierre-en-curso. */
    private function startClosing(GhlClient $ghl): void
    {
        $this->syncGhl($ghl, ['cierre_respuesta' => '']);
        $ghl->call('PUT', '/contacts/'.rawurlencode($this->contact_id), ['customFields' => $ghl->fieldsPayload('contact', ['cierre_inmueble' => $this->inmueble()])]);
        $ghl->removeTags($this->contact_id, ['cierre-en-curso']);
        $ghl->addTags($this->contact_id, ['cierre-en-curso']);
        $this->fill(['respuesta' => null, 'respondido_at' => null, 'pregunta_ab' => false])->save();
    }

    /** The CC e-mail by GHL (WF-15 branch c): day 0 without WhatsApp, or the reminder after 3 working days. */
    private function startEmail(GhlClient $ghl, bool $reminder = false): string
    {
        if (! $reminder) {
            $this->startClosing($ghl);
        } else {
            $ghl->call('PUT', '/contacts/'.rawurlencode($this->contact_id), ['customFields' => $ghl->fieldsPayload('contact', ['cierre_inmueble' => $this->inmueble()])]);
        }
        $ghl->removeTags($this->contact_id, ['cierre-correo']);
        $ghl->addTags($this->contact_id, ['cierre-correo']);
        $this->fill([
            'estado' => 'recordado', 'canal' => $reminder ? $this->canal : 'correo', 'enviado_at' => now(), 'iniciado_at' => $this->iniciado_at ?? now(),
            'send_after' => null, 'window_end' => null, 'vence_at' => $this->later(fn (): Carbon => now()->addDays(7), 7),
            'revisar_at' => null, 'etapa' => null, 'motivo' => $reminder ? 'Correo de recordatorio pedido a GHL' : 'Correo de cierre pedido a GHL (sin WhatsApp)',
        ])->save();
        rescue(fn () => $ghl->note($this->contact_id, $reminder ? 'Cierre: sin respuesta al WhatsApp en 3 días laborables, se envía el correo.' : 'Cierre: sin WhatsApp posible, se envía el correo de cierre ('.$this->inmueble().').'), report: true);

        return $reminder ? 'recordado' : 'correo';
    }

    /**
     * The clock of §6.2 for an answer (by the client, by Susel in GHL, or decided by the panel), written to GHL.
     * Sold, not selling, no reply and BAJA close it (the date is emptied); 2 and 3 reschedule it, up to 24 months.
     */
    public function applyAnswer(string $answer, GhlClient $ghl, bool $byHand = false, ?string $note = null): string
    {
        $today = self::day();
        $values = $byHand ? [] : ['cierre_respuesta' => $answer];
        $base = ['respuesta' => $answer, 'respondido_at' => now(), 'send_after' => null, 'window_end' => null, 'vence_at' => null, 'revisar_at' => null, 'etapa' => null];
        $result = match ($answer) {
            'Quiere vender' => $this->variante === 'u' && ! $byHand
                ? ['estado' => 'esperando_urgente', 'fecha' => $today->copy()->addDays(7), 'rondas' => $this->rondas + 1]
                : ['estado' => 'programado', 'fecha' => $today->copy()->addDays(60), 'rondas' => $this->rondas + 1],
            'Más adelante' => ['estado' => 'programado', 'fecha' => $today->copy()->addMonthsNoOverflow(6), 'rondas' => $this->rondas + 1],
            'Sin clasificar' => ['estado' => 'sin_clasificar'],
            default => ['estado' => 'cerrado'],   // Vendido, No quiere vender, Sin respuesta, Baja
        };
        $this->fill($base + $result + ['motivo' => $note ?? 'Respuesta al cierre: '.$answer.($byHand ? ' (en GHL)' : '')]);
        if ($this->estado !== 'cerrado' && $this->fecha->gt($this->maxDate())) {
            $this->fecha = $this->maxDate();
        }
        $this->save();
        $this->syncGhl($ghl, $values);
        if ($note !== null) {
            rescue(fn () => $ghl->note($this->contact_id, $note), report: true);
        }

        return Str::slug($answer, '_');
    }

    /** A new date without an answer (postponed, or the urgent «2» moving on). */
    private function reschedule(Carbon $fecha, GhlClient $ghl, string $why, string $estado = 'programado'): string
    {
        $this->fill(['estado' => $estado, 'fecha' => $fecha->min($this->maxDate())->max(self::day()), 'motivo' => $why, 'send_after' => null, 'window_end' => null])->save();
        $this->syncGhl($ghl);

        return $estado === 'aplazado' ? 'aplazado' : 'reprogramado';
    }

    /** cierre-revisar (WF-15 branch d): a task for Susel; the closing comes back on $on. */
    private function askReview(GhlClient $ghl, Carbon $on, string $why, ?string $stageId = null): string
    {
        $this->fill(['estado' => 'aplazado', 'fecha' => $on, 'revisar_at' => self::day(), 'etapa' => $stageId, 'motivo' => mb_strimwidth($why, 0, 250, '…')])->save();
        $this->syncGhl($ghl);
        $ghl->removeTags($this->contact_id, ['cierre-revisar']);
        $ghl->addTags($this->contact_id, ['cierre-revisar']);
        rescue(fn () => $ghl->note($this->contact_id, 'Cierre automático: '.$why.'.'), report: true);

        return 'revisar';
    }

    /** @param array<string, mixed> $extra */
    private function syncGhl(GhlClient $ghl, array $extra = []): void
    {
        $closed = $this->estado === 'cerrado';
        $ghl->call('PUT', '/opportunities/'.rawurlencode($this->opportunity_id), ['customFields' => $ghl->fieldsPayload('opportunity', [
            'cierre_fecha' => $closed ? '' : $this->fecha->format('Y-m-d'), 'cierre_rondas' => $this->rondas, ...$extra,
        ])]);
        $this->forceFill(['fecha_ghl' => $closed ? null : $this->fecha->copy()])->save();
    }

    /**
     * GhlWhatsApp::inbound, before «más adelante» and the forwarding (§7.4.5). True when the message was a closing
     * answer (number or A/B): the caller then neither tags «respondio-whatsapp» nor «retomar-mas-adelante».
     */
    public static function inbound(Communication $c, string $contactId): bool
    {
        $teamId = (int) $c->team_id;
        $body = (string) $c->body;
        $closing = self::query()->where('team_id', $teamId)->where('phone', $c->phone)->whereIn('estado', [...self::EN_CURSO, 'sin_clasificar'])->latest('enviado_at')->first();
        if ($closing === null) {
            $sold = self::query()->where('team_id', $teamId)->where('phone', $c->phone)->where('pregunta_ab', true)->where('respondido_at', '>=', now()->subDays(7))->latest('respondido_at')->first();
            $ab = self::ab($body);
            if ($sold === null || $ab === null) {
                return false;
            }
            $id = (int) $sold->getKey();
            $messageId = (int) $c->getKey();
            dispatch(fn () => self::soldHow($id, $ab, $contactId, $messageId, $body))->afterCommit();

            return true;
        }
        $id = (int) $closing->getKey();
        if ($closing->estado === 'esperando_urgente') {   // any message after U2: the conversation goes on (+60 days)
            dispatch(fn () => self::locked($id, fn (self $l) => $l->estado === 'esperando_urgente'
                ? $l->reschedule(self::day()->addDays(60), new GhlClient, 'Ha respondido al último mensaje urgente') : null))->afterCommit();

            return false;
        }
        if ($closing->estado === 'sin_clasificar') {
            return false;   // Susel is reading the conversation
        }
        $n = self::number($body) ?? (GhlWhatsApp::isLater($body) ? 3 : null);
        $messageId = (int) $c->getKey();
        dispatch(fn () => self::answered($id, $n, $contactId, $messageId, $body))->afterCommit();

        return $n !== null;
    }

    /** The client's answer (1–4) or free text (null: «Sin clasificar», task for Susel, A0). */
    public static function answered(int $id, ?int $n, string $contactId, int $messageId, string $body, ?GhlClient $ghl = null): void
    {
        $ghl ??= new GhlClient;
        self::locked($id, function (self $closing) use ($n, $contactId, $messageId, $body, $ghl): void {
            if (! in_array($closing->estado, ['enviado', 'recordado'], true)) {
                return;   // already answered
            }
            if ($n === null) {
                $closing->applyAnswer('Sin clasificar', $ghl);
                $closing->reply('a0', 'a0:'.$closing->rondas, $ghl);

                return;
            }
            $answer = self::RESPUESTAS[$n];
            $situation = $n === 1 ? $ghl->value($ghl->opportunity($closing->opportunity_id), 'opportunity', 'situacion_comercial') : null;
            $closing->applyAnswer($answer, $ghl);
            if ($n === 1 && ! in_array($situation, ['Anunciado por su cuenta', 'Con otra agencia', 'En exclusiva con otra agencia'], true)) {
                $closing->forceFill(['pregunta_ab' => true])->save();
            }
            $code = match ($n) {
                1 => $closing->pregunta_ab ? 'a1_ab' : 'a1',
                2 => $closing->estado === 'esperando_urgente' ? 'u2' : 'a2',
                3 => 'a3',
                4 => 'a4',
            };
            $ghl->note($contactId, "WhatsApp recibido de {$closing->phone}: {$body}\nCierre: «{$answer}». Respuesta automática ".strtoupper($code).' enviada.');
            Cache::put('ghl-wa-ultimo:'.$contactId, $messageId, now()->addDays(30));   // not forwarded again with the next message
            $closing->reply($code, $code.':'.$messageId, $ghl);
        });
    }

    /** «A» or «B» after «1» (§4.2): only situacion_comercial, no confirmation. */
    private static function soldHow(int $id, string $ab, string $contactId, int $messageId, string $body): void
    {
        $ghl = new GhlClient;
        self::locked($id, function (self $closing) use ($ab, $contactId, $messageId, $body, $ghl): void {
            if (! $closing->pregunta_ab) {
                return;
            }
            $situation = $ab === 'A' ? 'Con otra agencia' : 'Anunciado por su cuenta';
            $ghl->call('PUT', '/opportunities/'.rawurlencode($closing->opportunity_id), ['customFields' => $ghl->fieldsPayload('opportunity', ['situacion_comercial' => $situation])]);
            $closing->forceFill(['pregunta_ab' => false, 'motivo' => 'Vendido: '.$situation])->save();
            $ghl->note($contactId, "WhatsApp recibido de {$closing->phone}: {$body}\nCierre: vendido «{$situation}».");
            Cache::put('ghl-wa-ultimo:'.$contactId, $messageId, now()->addDays(30));
        });
    }

    /** BAJA (GhlWhatsApp::optOut): a closing in course ends as «Baja» (§7.4.6). */
    public static function onOptOut(int $teamId, string $phone, GhlClient $ghl): void
    {
        foreach (self::query()->where('team_id', $teamId)->where('phone', $phone)->whereIn('estado', [...self::EN_CURSO, 'sin_clasificar'])->pluck('id') as $id) {
            self::locked((int) $id, fn (self $closing) => $closing->applyAnswer('Baja', $ghl));
        }
    }

    private function reply(string $code, string $key, GhlClient $ghl): void
    {
        try {
            Communications::send($this->team_id, null, 'whatsapp', (string) $this->phone, $this->render(self::TEXTS['es'][$code]), [
                'key' => 'cierre-resp:'.$this->getKey().':'.$key, 'source' => 'cierre', 'purpose' => 'servicio', 'related' => $this->valuationRequest,
            ]);
        } catch (Throwable $e) {
            report($e);   // the answer itself is saved
        }
    }

    /** @param \Closure(self): mixed $fn */
    private static function locked(int $id, \Closure $fn): void
    {
        Cache::lock('cierre:'.$id, 120)->block(20, function () use ($id, $fn): void {
            $closing = self::query()->find($id);
            if ($closing !== null) {
                $fn($closing);
            }
        });
    }

    /**
     * §3.2: a number 1–4 at the start of the message, alone or followed by text («1», «1.», «1 - ya está», «opción 2»,
     * «la 3», «1️⃣»). Loose words («vendido», «no») are never read.
     */
    public static function number(string $text): ?int
    {
        $t = (string) preg_replace('/([1-4])\x{FE0F}?\x{20E3}/u', '$1', $text);
        $t = trim(Str::lower(Str::ascii($t)), " \t\n\r*_-.");

        return preg_match('/^(?:(?:la|el)\s+)?(?:(?:opcion|numero|n)\s*[.:]?\s*)?([1-4])(?![0-9])/', $t, $m) === 1 ? (int) $m[1] : null;
    }

    /** «A» or «B» alone (the second step of answer 1). */
    public static function ab(string $text): ?string
    {
        return preg_match('/^\s*\(?([ab])\)?\s*[.!]?\s*$/i', $text, $m) === 1 ? strtoupper($m[1]) : null;
    }

    /** The closing WhatsApp (§4.1): variant by horizon, opening and options by commercial situation. */
    public function text(?GhlClient $ghl = null): string
    {
        $t = self::TEXTS['es'];
        $situation = $ghl !== null ? rescue(fn () => $ghl->value($ghl->opportunity($this->opportunity_id), 'opportunity', 'situacion_comercial'), null, report: false) : null;
        $kind = match ($situation) {
            'Anunciado por su cuenta' => 'cuenta',
            'Con otra agencia', 'En exclusiva con otra agencia' => 'agencia',
            default => $this->variante,
        };

        return $this->render($t['saludo'].$t['intro'][$this->variante].$t['pregunta'][$kind]."\n".$t['opciones'][$kind]."\n".$t['pie']);
    }

    private function render(string $template): string
    {
        $name = strtok(trim((string) ($this->valuationRequest?->contact['nombre'] ?? '')), ' ') ?: '';

        return strtr($name === '' ? str_replace(', {nombre}', '', $template) : $template, ['{nombre}' => $name, '{inmueble}' => $this->inmueble()]);
    }

    /** «tu vivienda de Calle Mayor 12 (Sagunto)»; «tu inmueble» for premises and land; «tu vivienda en Sagunto» without address. */
    public function inmueble(): string
    {
        $r = $this->valuationRequest;
        if ($r === null) {
            return 'tu vivienda';
        }
        $other = in_array(Str::lower((string) ($r->property['tipo'] ?? '')), self::NO_VIVIENDA, true) || (((array) $r->currentRun?->result)['codigo'] ?? null) === 'no_vivienda';
        $noun = $other ? 'tu inmueble' : 'tu vivienda';
        $street = $r->address() === '—' ? '' : trim(ReportData::readable($r->address())[0]);
        $zona = $r->municipality();

        return $street !== '' ? $noun.' de '.$street.($zona !== '' ? " ({$zona})" : '') : trim($noun.($zona !== '' ? ' en '.$zona : ''));
    }

    /** @param array<string, mixed> $contact */
    private function whatsAppBlocked(array $contact): bool
    {
        return $this->phone === null || ($contact['dnd'] ?? false) === true || ($contact['dndSettings']['WhatsApp']['status'] ?? null) === 'active'
            || in_array('baja-whatsapp', array_map('strval', (array) ($contact['tags'] ?? [])), true) || GhlWhatsApp::optedOut($this->team_id, $this->phone);
    }

    /** @param array<string, mixed> $contact */
    private static function emailBlocked(array $contact): bool
    {
        return blank($contact['email'] ?? null) || ($contact['dnd'] ?? false) === true || ($contact['dndSettings']['Email']['status'] ?? null) === 'active'
            || in_array('baja-email', array_map('strval', (array) ($contact['tags'] ?? [])), true);
    }

    /**
     * Last real interaction (§3.3): a WhatsApp received or sent by hand from the panel, GHL's ultimo_contacto_fecha, or
     * a stage change.
     *
     * @param  array<string, mixed>  $opp
     * @param  array<string, mixed>  $contact
     */
    private function lastInteraction(array $opp, array $contact, GhlClient $ghl): ?Carbon
    {
        $whatsApp = $this->phone === null ? null : Communication::query()->where('team_id', $this->team_id)->where('channel', 'whatsapp')->where('phone', $this->phone)
            ->where(fn ($q) => $q->where('direction', Communication::IN)->orWhere(fn ($q) => $q->where('direction', Communication::OUT)->where('source', 'panel')))->max('created_at');
        $dates = array_filter([
            $whatsApp !== null ? Carbon::parse((string) $whatsApp) : null,
            self::date($ghl->value($contact, 'contact', 'ultimo_contacto_fecha')),
            filled($opp['lastStageChangeAt'] ?? null) ? rescue(fn () => Carbon::parse((string) $opp['lastStageChangeAt']), null, false) : null,
        ]);

        return $dates === [] ? null : max($dates);
    }

    /** Pipeline stage number (1 «Solicitud recibida» … 9 «Seguimiento a largo plazo»), by position in GHL. */
    private static function stageNumber(GhlClient $ghl, string $stageId): ?int
    {
        $map = Cache::remember('ghl:etapas:'.config('ghl.pipeline_id'), now()->addHours(6), function () use ($ghl): array {
            foreach ((array) ($ghl->get('/opportunities/pipelines?locationId='.rawurlencode((string) config('ghl.location_id')))['pipelines'] ?? []) as $p) {
                if (($p['id'] ?? null) === config('ghl.pipeline_id')) {
                    $stages = collect((array) ($p['stages'] ?? []))->sortBy('position')->values();

                    return $stages->mapWithKeys(fn (array $s, int $i): array => [(string) $s['id'] => $i + 1])->all();
                }
            }

            return [];
        });

        return $map[$stageId] ?? null;
    }

    /**
     * A calendar day (today in Europe/Madrid by default) as midnight in the app timezone, like the «date» casts: so dates
     * compare as days whatever the timezones.
     */
    private static function day(?Carbon $local = null): Carbon
    {
        return Carbon::parse(($local ?? NurturePlan::today())->format('Y-m-d'));
    }

    /** A GHL date («2026-12-10», ISO or epoch ms) as a day in Europe/Madrid. */
    private static function date(?string $value): ?Carbon
    {
        return match (true) {
            $value === null => null,
            ctype_digit($value) => self::day(Carbon::createFromTimestampMs((int) $value)->timezone(NurturePlan::tz())),
            preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => Carbon::parse($value),
            default => rescue(fn () => self::day(Carbon::parse($value)->timezone(NurturePlan::tz())), null, false),   // ISO: midnight UTC is still that day here
        };
    }

    /** Real delay, or N «days» of prueba_minutos for the team's test phones (B.3 v2 §8). */
    private function later(\Closure $real, int $days): Carbon
    {
        // Eloquent stores the wall-clock time as is: a Madrid time must be converted, or 9:00 is saved as 9:00 UTC.
        return (NurturePlan::isTestPhone($this->phone) ? now()->addMinutes($days * max(1, (int) config('valoraciones.nutricion_whatsapp.prueba_minutos', 2))) : $real())
            ->timezone(config('app.timezone'));
    }

    /**
     * D5 (§7.4.7): the open opportunities that already exist get their date; the overdue ones are spread over 4 weeks
     * (20 working days from tomorrow), oldest request first, at most max_dia a day. $simulate: nothing is written.
     *
     * @return list<array{oportunidad: string, referencia: string, solicitud: string, plazo: string, fecha: string, asignada: string, accion: string}>
     */
    public static function backfill(bool $simulate, ?GhlClient $ghl = null): array
    {
        $ghl ??= new GhlClient;
        $today = self::day();
        $rows = [];
        $latest = ValuationRequest::query()->whereNotNull('ghl_opportunity_id')->whereNotNull('ghl_contact_id')->orderBy('id')->get()->keyBy('ghl_opportunity_id');
        foreach ($latest as $oppId => $request) {
            $closing = self::query()->where('opportunity_id', $oppId)->first();
            if (($closing !== null && $closing->estado !== 'programado') || GhlValuationSync::origin($request) !== 'web_valoracion') {
                continue;
            }
            try {
                $opp = $ghl->opportunity((string) $oppId);
            } catch (Throwable $e) {
                $rows[] = self::row((string) $oppId, $request, null, null, 'error al leer GHL: '.mb_strimwidth($e->getMessage(), 0, 60, '…'));

                continue;
            }
            if (($opp['status'] ?? 'open') !== 'open' || $opp === []) {
                continue;
            }
            $plazo = $ghl->value($opp, 'opportunity', 'plazo_venta') ?? (GhlValuationSync::PLAZOS[$request->contact['plazo_venta'] ?? ''] ?? 'No indicado');
            $plazo = isset(self::PLAZOS[$plazo]) ? $plazo : 'No indicado';
            $solicitud = self::day($request->created_at->copy()->timezone(NurturePlan::tz()));
            $fecha = $closing?->fecha ?? self::closingDate($solicitud, $plazo);
            $rows[] = self::row((string) $oppId, $request, $plazo, $fecha, $fecha->lte($today) ? 'vencida' : 'fecha') + ['_req' => $request, '_closing' => $closing, '_sol' => $solicitud, '_fecha' => $fecha];
        }
        // Overdue: oldest request first, ceil(n / 20) a day (max max_dia), working days from tomorrow.
        $overdue = array_keys(array_filter($rows, fn (array $r): bool => $r['accion'] === 'vencida'));
        usort($overdue, fn (int $a, int $b): int => $rows[$a]['_sol'] <=> $rows[$b]['_sol']);
        $perDay = min(max(1, (int) config('valoraciones.cierre.max_dia', 10)), max(1, (int) ceil(count($overdue) / 20)));
        $day = $today->copy();
        foreach ($overdue as $i => $k) {
            if ($i % $perDay === 0) {
                $day = NurturePlan::workingDaysAfter($day, 1);
            }
            $rows[$k]['_fecha'] = $day->copy();
            $rows[$k]['asignada'] = $day->format('Y-m-d');
        }
        foreach ($rows as $k => $r) {
            if ($simulate || ! isset($r['_req'])) {
                continue;
            }
            $closing = $r['_closing'] ?? self::register($r['_req'], $r['oportunidad'], (string) $r['_req']->ghl_contact_id, $ghl);
            if ($closing === null) {
                continue;
            }
            $closing->fill(['plazo' => $r['plazo'], 'variante' => self::variant($r['plazo']), 'fecha' => $r['_fecha'], 'motivo' => 'Puesta en marcha (D5)'])->save();
            rescue(fn () => $closing->syncGhl($ghl), report: true);
        }

        return array_map(fn (array $r): array => array_diff_key($r, array_flip(['_req', '_closing', '_sol', '_fecha'])), $rows);
    }

    /** @return array{oportunidad: string, referencia: string, solicitud: string, plazo: string, fecha: string, asignada: string, accion: string} */
    private static function row(string $oppId, ValuationRequest $request, ?string $plazo, ?Carbon $fecha, string $accion): array
    {
        return ['oportunidad' => $oppId, 'referencia' => (string) $request->reference, 'solicitud' => (string) $request->created_at?->timezone(NurturePlan::tz())->format('Y-m-d'),
            'plazo' => (string) $plazo, 'fecha' => (string) $fecha?->format('Y-m-d'), 'asignada' => (string) $fecha?->format('Y-m-d'), 'accion' => $accion];
    }
}
