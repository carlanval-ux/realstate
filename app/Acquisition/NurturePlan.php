<?php

declare(strict_types=1);

namespace App\Acquisition;

use App\Communications\Communications;
use App\Models\Communication;
use App\Models\WhatsAppLine;
use App\Modules\ClartoModules;
use App\Valuations\ValuationRequest;
use App\WhatsApp\Phone;
use App\WhatsApp\Waha;
use App\WhatsApp\WhatsApp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Throwable;

/**
 * WhatsApp nurture scheduled and sent by Liberu through WAHA (GHL strategy annex B.3 v2 §5, L-18…L-21). GHL keeps the
 * e-mails and the common clock: its WF-03 v2 calls POST /api/v1/ghl/nutricion with «inicio» (plan), «correo» after each
 * e-mail (the WhatsApp that follows is planned 2 or 3 working days later, 17:30–18:30 Europe/Madrid, random minute) and
 * «parada» (WF-13). Before EVERY send, ten checks (§5.2): line, working day and window, idempotency, no other message
 * today, consent and no opt-out, no WhatsApp received, not a CLARTO client, and the GHL contact (tags, DND, consent).
 * A missed window is skipped, never sent late. Stops Liberu sees itself (a WhatsApp received, «BAJA», the phone becoming
 * a client) cancel the plan at once and are told to GHL.
 * The revision_* branches (WF-14, «nutrición sin valoración», orquestacion/nutricion-sin-valoracion.md §5.3 and §6) use
 * the same clock and checks, except: «inicio» plans WR1, the GHL tag is «nutricion-revision», and they are service
 * (follow-up of the client's own request): no commercial WhatsApp consent is required.
 */
final class NurturePlan extends Model
{
    /**
     * rama => event («inicio» or the e-mail code) => [WhatsApp code, working days after it]. The revision_* branches are
     * the «nutrición sin valoración» (WF-14, requests left in «Revisión del equipo»): there «inicio» plans WR1 too.
     */
    public const SLOTS = [
        'activa' => ['c2' => ['wa1', 2], 'c3' => ['wa2', 2], 'c4' => ['wa3', 2], 'c5' => ['wa4', 2]],
        'templada' => ['c2' => ['wa_t1', 3], 'c4' => ['wa_t2', 2]],
        'fria' => ['c3' => ['wa_f1', 2]],
        'revision_activa' => ['inicio' => ['wr1', 2], 'r1' => ['wr2', 2], 'r2' => ['wr3', 2], 'r3' => ['wr4', 2]],
        'revision_templada' => ['inicio' => ['wr1', 2], 'r2' => ['wr3_t', 3]],
        'revision_fria' => ['inicio' => ['wr1', 2], 'r2' => ['wr_f', 3]],
    ];

    /** E-mail codes GHL reports: c2…c5 (WF-03 v2) and r1…r4 (WF-14). */
    public const EMAIL_CODES = ['c2', 'c3', 'c4', 'c5', 'r1', 'r2', 'r3', 'r4'];

    /** GHL tags that stop the sequence (B.3 v2 §5.2 rule 9). */
    /** Slot «omitido» reason: WAHA said the number has no WhatsApp (owner, 10/12/2026). */
    public const NO_WHATSAPP = 'Sin WhatsApp: el número no tiene WhatsApp';

    public const STOP_TAGS = ['respondio', 'cita-agendada', 'visita-realizada', 'propietario-cliente', 'cliente-clarto', 'seguimiento-largo', 'baja-whatsapp', 'baja-email', 'no-contactar'];

    private const BAJA = "\nSi no desea recibir más mensajes, responda BAJA.";

    private const FIRMA_TU = "\nEquipo CLARTO\nSi prefieres que no te escribamos, responde BAJA.";

    /**
     * Texts of annex B.3 v2 §4, approved by the owner on 21/11/2026: automated, so «Le escribimos desde CLARTO», first
     * person plural, no advisor name (D7: no visit duration; D3: the visit is free). Config
     * valoraciones.nutricion_whatsapp.textos overrides by code.
     */
    public const TEXTS = [
        'wa1' => "Hola, {nombre}. Le escribimos desde CLARTO. Un apunte sobre la valoración de su vivienda en {zona}: el intervalo es de precio de cierre, lo que se suele firmar en la notaría, no el precio de los anuncios, que suele ser más alto.\n¿Qué le ha parecido la cifra: esperaba más, menos o algo parecido? Con su respuesta le indicamos qué podría moverla en su caso.".self::BAJA,
        'wa2' => "Hola, {nombre}. Le escribimos desde CLARTO. Para decidir el precio, piense en lo que le quedará neto. Al vender suelen aparecer la plusvalía municipal (la paga quien vende y, si vende por menos de lo que pagó, puede no haber), el IRPF si hay ganancia y, si tiene hipoteca, su cancelación en la misma firma.\n¿Quiere que nuestro equipo de abogados y gestores le diga qué gastos tendría en su caso? Responda SÍ y le escribimos.".self::BAJA,
        'wa3' => "Hola, {nombre}. Le escribimos desde CLARTO. Así vendemos una vivienda: vídeos profesionales, una estrategia de precio y difusión pensada para ella, y abogados, asesores y gestores en cada paso, de los papeles a la firma. Todo empieza con una visita gratuita para fijar el precio de salida.\nSi le encaja, elija día aquí: {enlace_cita}".self::BAJA,
        'wa4' => "Hola, {nombre}. Le escribimos desde CLARTO. No queremos insistirle: si ahora no es el momento de vender su vivienda en {zona}, lo entendemos. Los precios se mueven, así que podemos guardar su valoración y escribirle más adelante para actualizarla.\n¿Qué prefiere? Responda VISITA si quiere que la veamos, o MÁS ADELANTE.".self::BAJA,
        'wa_t1' => "Hola, {nombre}. Le escribimos desde CLARTO. Como la venta de su vivienda en {zona} no es inmediata, tiene una ventaja: tiempo para saber cuánto le quedará neto. La plusvalía municipal (la paga quien vende), el IRPF si hay ganancia o la cancelación de una hipoteca se pueden calcular antes, y en algunos casos la ganancia queda exenta.\n¿Quiere que nuestro equipo de abogados y gestores le diga qué le aplicaría? Responda SÍ.".self::BAJA,
        'wa_t2' => "Hola, {nombre}. Le escribimos desde CLARTO. Para no escribirle antes de tiempo: ¿en qué mes cree que podría plantearse vender su vivienda en {zona}? Le avisaremos unas semanas antes para actualizar la valoración y preparar los papeles con calma.\nResponda con el mes (por ejemplo, «marzo») o «no lo sé».".self::BAJA,
        'wa_f1' => "Hola, {nombre}. Le escribimos desde CLARTO. Una nota sobre la valoración de su vivienda en {zona}: es una foto de hoy. Los precios se mueven, así que si algún día piensa vender, conviene actualizarla; puede pedirla de nuevo en clarto.es cuando quiera.\n¿Le surgió alguna duda al leer el informe? Escríbanos y se la resolvemos.".self::BAJA,

        // Nutrición sin valoración (nutricion-sin-valoracion.md §3.1, de tú). «code:motivo_codigo» is the variant for that
        // review reason (no_vivienda, catastro_foral); otherwise the base text. Visit offered everywhere (owner, 10/12/2026).
        'wr1' => "Hola, {nombre}. Te escribimos desde CLARTO por la valoración de tu inmueble en {zona} (ref. {referencia}).\nPara prepararla a mano nos ayudan dos cosas: la referencia catastral (viene en el recibo del IBI; basta con copiar el número, no hace falta el recibo) y 4 o 5 fotos de la vivienda.\n¿Nos las mandas por aquí cuando puedas?".self::FIRMA_TU,
        'wr1:no_vivienda' => "Hola, {nombre}. Te escribimos desde CLARTO por la valoración de tu inmueble en {zona} (ref. {referencia}).\nUn local o un terreno no se valora como un piso. Para hacerlo a mano nos ayudan la referencia catastral (viene en el recibo del IBI; basta con el número), los metros aproximados y unas fotos.\n¿Nos lo mandas por aquí cuando puedas?".self::FIRMA_TU,
        'wr1:catastro_foral' => "Hola, {nombre}. Te escribimos desde CLARTO por la valoración de tu inmueble en {zona} (ref. {referencia}).\nTu zona tiene catastro foral y no podemos consultarlo de forma automática. Nos ayudan la referencia del inmueble que aparece en el recibo de la contribución (basta con el número) y 4 o 5 fotos.\n¿Nos las mandas por aquí cuando puedas?".self::FIRMA_TU,
        'wr2' => "Hola, {nombre}. Te escribimos desde CLARTO. La forma más fiable de tener la cifra de tu vivienda en {zona} es que un asesor nuestro vaya a verla: mira el estado real, la luz y el edificio, y después recibes la valoración por escrito. Es gratis y no te compromete a nada.\nSi te encaja, elige día aquí: {enlace_cita}".self::FIRMA_TU,
        'wr2:no_vivienda' => "Hola, {nombre}. Te escribimos desde CLARTO. La forma más fiable de tener la cifra de tu inmueble en {zona} es que un asesor nuestro vaya a verlo: mira el estado real, el acceso y la superficie útil, y después recibes la valoración por escrito. Es gratis y no te compromete a nada.\nSi te encaja, elige día aquí: {enlace_cita}".self::FIRMA_TU,
        'wr3' => "Hola, {nombre}. Te escribimos desde CLARTO. Tu valoración en {zona} sigue pendiente y no queremos dejarla a medias. ¿Qué te viene mejor?\n1. Que te llamemos.\n2. Que vayamos a ver la vivienda.\nResponde 1 o 2. Y si ahora no es el momento, responde MÁS ADELANTE.".self::FIRMA_TU,
        'wr3:no_vivienda' => "Hola, {nombre}. Te escribimos desde CLARTO. Tu valoración en {zona} sigue pendiente y no queremos dejarla a medias. ¿Qué te viene mejor?\n1. Que te llamemos.\n2. Que vayamos a ver el inmueble.\nResponde 1 o 2. Y si ahora no es el momento, responde MÁS ADELANTE.".self::FIRMA_TU,
        'wr3_t' => "Hola, {nombre}. Te escribimos desde CLARTO. Como no tienes prisa por vender tu inmueble en {zona}, podemos preparar tu valoración cuando mejor te venga, para que esté al día cuando vayas a decidir.\n¿En qué mes crees que te lo plantearás? Responde con el mes (por ejemplo, «marzo») o «no lo sé».".self::FIRMA_TU,
        'wr4' => "Hola, {nombre}. Te escribimos desde CLARTO. No queremos insistir: si ahora no es momento de vender tu vivienda en {zona}, lo entendemos. Guardamos tu solicitud (ref. {referencia}) y la retomamos cuando nos digas.\n¿Qué prefieres? Responde VISITA si quieres que la veamos ya, o MÁS ADELANTE.".self::FIRMA_TU,
        'wr4:no_vivienda' => "Hola, {nombre}. Te escribimos desde CLARTO. No queremos insistir: si ahora no es momento de vender tu inmueble en {zona}, lo entendemos. Guardamos tu solicitud (ref. {referencia}) y la retomamos cuando nos digas.\n¿Qué prefieres? Responde VISITA si quieres que lo veamos ya, o MÁS ADELANTE.".self::FIRMA_TU,
        'wr_f' => "Hola, {nombre}. Te escribimos desde CLARTO. Sabemos que de momento solo quieres conocer el valor de tu inmueble en {zona}. Para eso no hace falta visita: con la referencia catastral (está en el recibo del IBI) y unas fotos podemos prepararla a mano.\n¿Nos las mandas por aquí cuando te venga bien?".self::FIRMA_TU,
    ];

    protected $table = 'clarto_whatsapp_nurture_plans';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['eventos' => 'array', 'started_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    /** @return HasMany<NurtureSlot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(NurtureSlot::class, 'plan_id')->orderBy('send_after');
    }

    /** @return BelongsTo<ValuationRequest, $this> */
    public function valuationRequest(): BelongsTo
    {
        return $this->belongsTo(ValuationRequest::class);
    }

    /**
     * Webhook from GHL (L-18): inicio | correo | parada.
     *
     * @param  array{contact_id: string, evento: string, codigo?: ?string, estado?: ?string, rama?: ?string, asesor_nombre?: ?string, ambito?: ?string}  $o
     * @return array{estado: string, motivo: ?string, http: int, fecha?: string}
     */
    public static function event(array $o): array
    {
        $contactId = $o['contact_id'];

        return Cache::lock('nutricion-wa:'.$contactId, 30)->block(10, function () use ($o, $contactId): array {
            $plan = self::query()->where('contact_id', $contactId)->where('estado', 'activo')->latest('id')->first();
            if ($o['evento'] === 'parada') {
                // «nutricion-revision» removed (WF-13, ambito=revision): only the revision plan, never the normal nurture.
                $revision = ($o['ambito'] ?? null) === 'revision' || self::isRevision($o['rama'] ?? null);
                $n = self::cancelFor($contactId, null, 'Parada en GHL', revisionOnly: $revision);

                return ['estado' => $n > 0 ? 'cancelado' : 'ignorado', 'motivo' => $n > 0 ? null : 'Sin plan activo', 'http' => 200];
            }
            if ($o['evento'] === 'inicio') {
                // The normal nurture (valuation delivered) replaces the revision one (nutricion-sin-valoracion.md §5.5).
                if ($plan !== null && self::isRevision($plan->rama) && ! self::isRevision($o['rama'])) {
                    self::cancelFor($contactId, null, 'Pasa a nutrición normal', revisionOnly: true);
                    $plan = null;
                }
                if ($plan !== null) {
                    return ['estado' => 'ignorado', 'motivo' => 'Ya hay un plan activo (segunda vivienda: no se reinicia)', 'http' => 200];
                }
                $request = ValuationRequest::query()->where('ghl_contact_id', $contactId)->latest('id')->first();
                $phone = Phone::e164((string) ($request?->contact['telefono'] ?? ''));
                if ($request === null || $phone === null) {
                    return ['estado' => 'rechazado', 'motivo' => 'El contacto no tiene una solicitud de valoración con móvil en Liberu', 'http' => 422];
                }
                $plan = self::query()->create([
                    'team_id' => $request->team_id, 'contact_id' => $contactId, 'valuation_request_id' => $request->getKey(), 'phone' => $phone,
                    'rama' => $o['rama'], 'asesor_nombre' => filled($o['asesor_nombre'] ?? null) ? mb_substr(trim((string) $o['asesor_nombre']), 0, 80) : null,
                    'estado' => 'activo', 'started_at' => now(), 'eventos' => [['evento' => 'inicio', 'rama' => $o['rama'], 'fecha' => now()->toIso8601String()]],
                ]);
                $slot = self::schedule($plan, 'inicio');   // revision_*: WR1 two working days later

                return ['estado' => 'programado', 'motivo' => null, 'http' => 200] + ($slot ? ['fecha' => $slot->send_after->timezone(self::tz())->format('Y-m-d H:i')] : []);
            }
            // correo
            if ($plan === null) {
                return ['estado' => 'ignorado', 'motivo' => 'Sin plan activo', 'http' => 200];
            }
            $codigo = (string) $o['codigo'];
            if (! collect((array) $plan->eventos)->contains(fn (array $e): bool => ($e['codigo'] ?? null) === $codigo)) {
                $plan->eventos = [...(array) $plan->eventos, ['evento' => 'correo', 'codigo' => $codigo, 'estado' => $o['estado'] ?? 'enviado', 'fecha' => now()->toIso8601String()]];
                $plan->save();
            }
            $slot = self::schedule($plan, $codigo);
            if ($slot === null) {
                return ['estado' => 'ignorado', 'motivo' => "Sin WhatsApp tras {$codigo} en la rama {$plan->rama}", 'http' => 200];
            }

            return ['estado' => 'programado', 'motivo' => null, 'http' => 200, 'fecha' => $slot->send_after->timezone(self::tz())->format('Y-m-d H:i')];
        });
    }

    /** The WhatsApp that follows $event in the plan's branch (once), or null when none does. */
    private static function schedule(self $plan, string $event): ?NurtureSlot
    {
        [$wa, $days] = self::SLOTS[$plan->rama][$event] ?? [null, 0];
        if ($wa === null) {
            return null;
        }
        $when = self::isTestPhone($plan->phone)   // test mode: one «working day» = N minutes, no window
            ? ['send_after' => now()->addMinutes($days * max(1, (int) config('valoraciones.nutricion_whatsapp.prueba_minutos', 2))), 'window_end' => now()->addMinutes($days * max(1, (int) config('valoraciones.nutricion_whatsapp.prueba_minutos', 2)) + 30)]
            : self::window(self::workingDaysAfter(self::today(), $days));

        return $plan->slots()->where('codigo', $wa)->first() ?? $plan->slots()->create(['codigo' => $wa, 'evento' => $event, 'estado' => 'programado'] + $when);
    }

    /** «Nutrición sin valoración» branch (revision_activa|revision_templada|revision_fria). */
    public static function isRevision(?string $rama): bool
    {
        return str_starts_with((string) $rama, 'revision_');
    }

    /** Cancels the active plans of a GHL contact and/or phone. Returns how many. Tags «cliente-clarto» when asked (L-20). */
    public static function cancelFor(?string $contactId, ?string $phone, string $reason, bool $tagClient = false, bool $revisionOnly = false): int
    {
        if ($contactId === null && $phone === null) {
            return 0;
        }
        $plans = self::query()->where('estado', 'activo')->where(fn ($q) => $q
            ->when($contactId !== null, fn ($q) => $q->orWhere('contact_id', $contactId))
            ->when($phone !== null, fn ($q) => $q->orWhere('phone', $phone)))
            ->when($revisionOnly, fn ($q) => $q->whereIn('rama', array_filter(array_keys(self::SLOTS), self::isRevision(...))))->get();
        foreach ($plans as $plan) {
            $plan->cancel($reason);
            if ($tagClient) {
                self::tagClient($plan->contact_id);
            }
        }

        return $plans->count();
    }

    /** «Valorar a mano» (nutricion-sin-valoracion.md §5.3.7): the request has a figure, its revision plan stops at once. */
    public static function valuedByHand(ValuationRequest $request): int
    {
        $plans = self::query()->where('valuation_request_id', $request->getKey())->where('estado', 'activo')->get()->filter(fn (self $p): bool => self::isRevision($p->rama));
        foreach ($plans as $plan) {
            $plan->cancel('Valorada a mano por el equipo');
        }

        return $plans->count();
    }

    private function cancel(string $reason): void
    {
        $this->fill(['estado' => 'cancelado', 'motivo' => $reason, 'ended_at' => now()])->save();
        $this->slots()->where('estado', 'programado')->update(['estado' => 'cancelado', 'motivo' => $reason, 'updated_at' => now()]);
    }

    /**
     * L-20 (B.3 v2 §5.3): a party (client, owner…) saved in Liberu, or a won opportunity handed off, whose phone, e-mail or
     * GHL contact belongs to a valuation contact: WhatsApp nurture cancelled and «cliente-clarto» in GHL, which stops the
     * e-mails too (WF-13) — also when there was no WhatsApp plan (e-mail-only nurture).
     */
    public static function clientLinked(?string $contactId, ?string $phone, ?string $email): void
    {
        $phone = Phone::e164((string) $phone);
        $email = filled($email) ? Str::lower(trim((string) $email)) : null;
        if ($phone === null && $email === null && blank($contactId)) {
            return;
        }
        $ids = ValuationRequest::query()->whereNotNull('ghl_contact_id')->where('created_at', '>=', now()->subMonths(24))
            ->where(fn ($q) => $q->when($phone !== null, fn ($q) => $q->orWhere('contact->telefono', $phone))->when($email !== null, fn ($q) => $q->orWhere('contact->email', $email))
                ->when(filled($contactId), fn ($q) => $q->orWhere('ghl_contact_id', $contactId)))
            ->distinct()->pluck('ghl_contact_id')->all();
        foreach (array_unique(array_filter([$contactId, ...$ids])) as $id) {
            self::cancelFor((string) $id, null, 'Cliente de CLARTO en Liberu');
            self::tagClient((string) $id);
        }
        if ($phone !== null) {
            self::cancelFor(null, $phone, 'Cliente de CLARTO en Liberu');
        }
    }

    public static function partySaved(Party $party): void
    {
        // Colaboradores never reach GoHighLevel (owner's decision), not even as «cliente-clarto».
        if (\App\Collaborators\Collaborator::ownsAddress($party->team_id, $party->phone, $party->email)) {
            return;
        }
        self::clientLinked(((array) $party->metadata)['ghl_contact_id'] ?? null, $party->phone, $party->email);
    }

    /** «cliente-clarto» + a note in GHL, once per contact (a party is saved often). */
    private static function tagClient(string $contactId): void
    {
        if (blank(config('ghl.token')) || ! Cache::add('cliente-clarto:'.$contactId, true, now()->addDays(30))) {
            return;
        }
        try {
            $ghl = new GhlClient;
            $ghl->addTags($contactId, ['cliente-clarto']);
            $ghl->note($contactId, 'Cliente de CLARTO en Liberu: la nutrición (correo y WhatsApp) se detiene.');
        } catch (Throwable $e) {
            Cache::forget('cliente-clarto:'.$contactId);   // retried on the next save
            report($e);
        }
    }

    /** Scheduled every minute in the window: at most ONE send per run (human pace on WhatsApp Web) and max_por_hora per line. */
    public static function runDue(?GhlClient $ghl = null): array
    {
        $ghl ??= new GhlClient;
        $done = ['enviado' => 0, 'omitido' => 0, 'cancelado' => 0, 'esperando' => 0];
        $sent = false;
        foreach (NurtureSlot::query()->where('estado', 'programado')->where('send_after', '<=', now())->orderBy('send_after')->limit(100)->get() as $slot) {
            Cache::lock('nutricion-wa-slot:'.$slot->getKey(), 120)->block(10, function () use ($slot, $ghl, &$done, &$sent): void {
                $slot->refresh();
                if ($slot->estado !== 'programado') {
                    return;
                }
                if (now()->gt($slot->window_end)) {   // a missed window is skipped, never sent late
                    $slot->fill(['estado' => 'omitido', 'motivo' => $slot->motivo ?: 'Ventana perdida'])->save();
                    $done['omitido']++;
                    if (str_starts_with((string) $slot->motivo, 'Línea')) {
                        rescue(fn () => $ghl->addTags($slot->plan->contact_id, ['whatsapp-error']), report: true);
                    }

                    return;
                }
                $recent = NurtureSlot::query()->where('estado', 'enviado')->where('sent_at', '>=', now()->subHour())->count();
                if ($sent || $recent >= max(1, (int) config('valoraciones.nutricion_whatsapp.max_por_hora', 30))) {
                    $done['esperando']++;

                    return;
                }
                $result = self::attempt($slot, $ghl);
                $done[$result]++;
                $sent = $sent || $result === 'enviado';
            });
        }

        return $done;
    }

    /** The ten checks of §5.2, then the send. Returns enviado | omitido | cancelado | esperando. */
    private static function attempt(NurtureSlot $slot, GhlClient $ghl): string
    {
        $plan = $slot->plan;
        $request = $plan->valuationRequest;
        $wait = function (string $why) use ($slot): string {
            $slot->forceFill(['motivo' => $why])->save();   // retried while the window is open

            return 'esperando';
        };
        $skip = function (string $why) use ($slot): string {
            $slot->fill(['estado' => 'omitido', 'motivo' => $why])->save();

            return 'omitido';
        };
        $cancel = function (string $why, bool $client = false) use ($plan): string {
            self::cancelFor($plan->contact_id, null, $why, $client);

            return 'cancelado';
        };
        if ($plan->estado !== 'activo' || $request === null) {
            $slot->fill(['estado' => 'cancelado', 'motivo' => $plan->motivo ?: 'Plan no activo'])->save();

            return 'cancelado';
        }
        // Texts waiting for CLARTO's legal review (tax content: WA2, WA-T1) are never sent until cleared in config.
        if (in_array($slot->codigo, (array) config('valoraciones.nutricion_whatsapp.revision_legal'), true)) {
            return $skip('Pendiente de revisión legal');
        }
        // 1. Module and line.
        if (ClartoModules::refusal(ClartoModules::WHATSAPP) !== null) {
            return $wait('Línea: módulo WhatsApp desactivado');
        }
        $line = WhatsAppLine::forTeam($plan->team_id);
        if (! $line->connected() && ! rescue(fn () => $line->refreshFromWaha()->connected(), false, false)) {
            return $wait('Línea WhatsApp no conectada');
        }
        $key = 'nutricion:'.$plan->contact_id.':'.$plan->getKey().':'.$slot->codigo;
        if (! self::isTestPhone($plan->phone)) {   // test mode (B.3 v2 §8): calendar and pace rules relaxed, every stop kept
            // 2. Working day and window.
            if (! self::isWorkingDay(self::today())) {
                return $skip('Día no laborable');
            }
            // 4. Nothing else to this number today (delivery, appointment, advisor) and no nurture e-mail today.
            $today = now()->timezone(self::tz())->startOfDay()->timezone(config('app.timezone'));
            if (Communication::query()->where('phone', $plan->phone)->where('direction', Communication::OUT)->where('created_at', '>=', $today)->where('idempotency_key', '!=', $key)->exists()
                || collect((array) $plan->eventos)->contains(fn (array $e): bool => ($e['evento'] ?? '') === 'correo' && ($e['estado'] ?? '') === 'enviado' && Carbon::parse($e['fecha'])->gte($today))) {
                return $skip('Ya hay otro mensaje hoy a este contacto');
            }
            // At most three automatic messages per calendar week (Monday–Sunday), both channels together (B.3 v2 §1).
            $week = now()->timezone(self::tz())->startOfWeek()->timezone(config('app.timezone'));
            $thisWeek = Communication::query()->where('phone', $plan->phone)->where('direction', Communication::OUT)->whereIn('source', ['nutricion', 'valoraciones', 'cierre'])->where('created_at', '>=', $week)->count()
                + collect((array) $plan->eventos)->filter(fn (array $e): bool => ($e['evento'] ?? '') === 'correo' && ($e['estado'] ?? '') === 'enviado' && Carbon::parse($e['fecha'])->gte($week))->count();
            if ($thisWeek >= 3) {
                return $skip('Ya hay tres mensajes esta semana');
            }
        }
        // 5. Consent and opt-out. The revision branches are the follow-up of the client's own request (service: owner,
        // nutricion-sin-valoracion.md §6 decision 1; cierre-automatico-leads.md §5): no commercial consent nor its
        // 12 months, only BAJA, DND and the stops below.
        $revision = self::isRevision($plan->rama);
        if (! $revision && ($request->consent['comercial']['whatsapp'] ?? false) !== true) {
            return $cancel('Sin consentimiento comercial por WhatsApp');
        }
        $given = $request->consent['comercial']['fecha'] ?? $request->consent['fecha'] ?? null;
        if (! $revision && $given !== null && Carbon::parse((string) $given)->lt(now()->subMonths(12))) {   // commercial consent lasts 12 months (privacy policy)
            return $cancel('Consentimiento comercial caducado (12 meses)');
        }
        if (GhlWhatsApp::optedOut($plan->team_id, $plan->phone)) {
            return $cancel('Baja de WhatsApp');
        }
        // 6. Any WhatsApp received since the plan started.
        if (Communication::query()->where('team_id', $plan->team_id)->where('channel', 'whatsapp')->where('direction', Communication::IN)
            ->where('phone', $plan->phone)->where('created_at', '>=', $plan->started_at)->exists()) {
            return $cancel('Ha respondido por WhatsApp');
        }
        // 7. Already a CLARTO client in Liberu.
        if (self::isClient($plan, $request)) {
            return $cancel('Cliente de CLARTO en Liberu', client: true);
        }
        // 7b. A number WAHA already said has no WhatsApp (delivery or nurture): never tried again.
        if (Communication::query()->where('channel', 'whatsapp')->where('phone', $plan->phone)->where('status', 'error')->where('error', 'like', '%not on WhatsApp%')->exists()) {
            return $skip(self::NO_WHATSAPP);
        }
        // 8–10. The GHL contact: still in the sequence, no stop tag, no DND, consent «Sí».
        try {
            $contact = $ghl->contact($plan->contact_id);
        } catch (Throwable $e) {
            report($e);

            return $wait('GHL no responde');
        }
        $tags = array_map('strval', (array) ($contact['tags'] ?? []));
        $stop = match (true) {
            ! in_array($revision ? 'nutricion-revision' : 'nutricion-activa', $tags, true) || ! in_array('valoracion-gratuita', $tags, true) => 'Ya no está en la nutrición (GHL)',
            array_intersect(self::STOP_TAGS, $tags) !== [] => 'Parada en GHL: '.implode(', ', array_intersect(self::STOP_TAGS, $tags)),
            ($contact['dnd'] ?? false) === true || ($contact['dndSettings']['WhatsApp']['status'] ?? null) === 'active' => 'No molestar en GHL',
            ! $revision && $ghl->value($contact, 'contact', 'consentimiento_comercial_whatsapp') !== 'Sí' => 'Sin consentimiento comercial por WhatsApp en GHL',
            default => null,
        };
        if ($stop !== null) {
            return $cancel($stop);
        }
        // Send (3. idempotent per contact, plan and code).
        try {
            $c = Communications::send($plan->team_id, null, 'whatsapp', $plan->phone, self::text($slot->codigo, $plan, $request), [
                'key' => $key, 'source' => 'nutricion', 'purpose' => $revision ? 'servicio' : 'marketing', 'consent_verified' => true, 'related' => $request,
            ]);
        } catch (Throwable $e) {
            return $skip(mb_strimwidth('No enviado: '.$e->getMessage(), 0, 250, '…'));
        }
        if ($c->status !== 'enviado' && Waha::notOnWhatsApp($c->error)) {
            return $skip(self::NO_WHATSAPP);
        }
        if ($c->status !== 'enviado') {
            return $wait(mb_strimwidth('Línea: '.($c->error ?: 'WAHA no lo aceptó'), 0, 250, '…'));
        }
        $slot->fill(['estado' => 'enviado', 'motivo' => null, 'communication_id' => $c->getKey(), 'sent_at' => now()])->save();
        if ($slot->codigo === last(array_column(array_values(self::SLOTS[$plan->rama]), 0))) {   // the last WhatsApp of its branch
            $plan->fill(['estado' => 'terminado', 'ended_at' => now()])->save();
        }
        rescue(fn () => $ghl->note($plan->contact_id, 'WhatsApp de nutrición '.strtoupper(str_replace('_', '-', $slot->codigo)).' enviado.'), report: true);

        return 'enviado';
    }

    public static function text(string $code, self $plan, ValuationRequest $request): string
    {
        // A variant for the review reason («wr1:no_vivienda») wins over the base text; config overrides either by key.
        $variant = $code.':'.(((array) $request->currentRun?->result)['codigo'] ?? '');
        $template = (string) (config('valoraciones.nutricion_whatsapp.textos.'.$variant) ?: (self::TEXTS[$variant] ?? null)
            ?: config('valoraciones.nutricion_whatsapp.textos.'.$code) ?: self::TEXTS[$code]);
        // The calendar behind val_enlace_cita; without one (owner, 21/11/2026) the visit is arranged in this same chat.
        $booking = $request->bookingUrl('whatsapp-nutricion');
        if ($booking === null) {
            $template = str_replace(
                ['Si le encaja, elija día aquí: {enlace_cita}', 'Si te encaja, elige día aquí: {enlace_cita}'],
                ['Si le encaja, responda VISITA y acordamos el día con usted.', 'Si te encaja, responde VISITA y acordamos el día contigo.'], $template);
        }

        return strtr($template, [
            '{nombre}' => strtok(trim((string) ($request->contact['nombre'] ?? '')), ' ') ?: '',
            '{zona}' => $request->municipality(),
            '{referencia}' => (string) $request->reference,
            '{enlace_cita}' => (string) $booking,
        ]);
    }

    /** §5.2 rule 7: the phone, e-mail or GHL contact belongs to a party (client, owner) or to a won opportunity in Liberu. */
    public static function isClient(self $plan, ValuationRequest $request): bool
    {
        $email = Str::lower(trim((string) ($request->contact['email'] ?? '')));

        return WhatsApp::partiesWithPhone($plan->team_id, $plan->phone)->isNotEmpty()
            || ($email !== '' && Party::query()->where('team_id', $plan->team_id)->whereRaw('lower(email) = ?', [$email])->exists())
            || Party::query()->where('team_id', $plan->team_id)->where('metadata->ghl_contact_id', $plan->contact_id)->exists()
            || GhlHandoff::query()->where('contact_id', $plan->contact_id)->whereIn('status', ['procesado', 'pendiente'])->exists();
    }

    /** Phones of the team's own test devices (NUTRICION_WA_PRUEBA_TELEFONOS): minutes instead of working days. */
    public static function isTestPhone(?string $phone): bool
    {
        return $phone !== null && in_array($phone, (array) config('valoraciones.nutricion_whatsapp.prueba_telefonos'), true);
    }

    public static function tz(): string
    {
        return (string) config('valoraciones.nutricion_whatsapp.zona', 'Europe/Madrid');
    }

    public static function today(): Carbon
    {
        return now()->timezone(self::tz())->startOfDay();
    }

    public static function isWorkingDay(Carbon $day): bool
    {
        return ! $day->isWeekend() && ! in_array($day->format('Y-m-d'), (array) config('valoraciones.nutricion_whatsapp.festivos'), true);
    }

    public static function workingDaysAfter(Carbon $day, int $n): Carbon
    {
        $d = $day->copy();
        while ($n > 0) {
            $d->addDay();
            if (self::isWorkingDay($d)) {
                $n--;
            }
        }

        return $d;
    }

    /** @return array{send_after: Carbon, window_end: Carbon} the day's window, random minute, stored in the app timezone */
    public static function window(Carbon $day): array
    {
        [$from, $to] = (array) config('valoraciones.nutricion_whatsapp.ventana', ['17:30', '18:30']);
        $start = Carbon::parse($day->format('Y-m-d').' '.$from, self::tz());
        $end = Carbon::parse($day->format('Y-m-d').' '.$to, self::tz());
        $latest = max(0, (int) $start->diffInMinutes($end) - 10);

        return ['send_after' => $start->addMinutes(random_int(0, $latest))->timezone(config('app.timezone')), 'window_end' => $end->timezone(config('app.timezone'))];
    }
}
