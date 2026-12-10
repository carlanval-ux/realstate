<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Acquisition\LeadClosing;
use App\Acquisition\NurturePlan;
use App\Models\Communication;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Cierre automático de leads (orquestacion/cierre-automatico-leads.md) with a SIMULATED GoHighLevel and WAHA (Http::fake):
 * dates by horizon, the 21-day postponement, every answer, no answer (e-mail, then «Sin respuesta»), the caps (2 rounds,
 * 24 months), the exceptions and the D5 spread. Runs in a rolled-back transaction: nothing is kept, nothing is sent.
 *
 *   php artisan clarto:cierre-prueba
 */
final class TestLeadClosings extends Command
{
    protected $signature = 'clarto:cierre-prueba';

    protected $description = 'Test the automatic closing of valuation leads with simulated GHL and WAHA (nothing is kept)';

    private int $pass = 0;

    private int $fail = 0;

    /** @var array<string, array<string, mixed>> */
    private array $contacts = [];

    /** @var array<string, array<string, mixed>> */
    private array $opps = [];

    /** @var list<array{contact: string, body: string}> */
    private array $notes = [];

    /** @var list<array<string, mixed>> */
    private array $wahaSends = [];

    private int $writes = 0;

    private int $n = 0;

    private Team $team;

    public function handle(): int
    {
        config([
            'ghl.token' => 'pit-prueba', 'ghl.location_id' => 'LOC-CLARTO', 'ghl.pipeline_id' => 'PIPE-CAPTACION', 'ghl.api_url' => 'https://services.leadconnectorhq.com',
            'ghl.fields' => [], 'ghl.contact_fields' => [], 'valoraciones.ghl.fields' => [], 'ghl.alta_desde' => null,
            'cache.default' => 'array', 'queue.default' => 'sync', 'whatsapp.url' => 'http://waha-prueba.test',
            'valoraciones.cierre.activo' => false, 'valoraciones.cierre.max_dia' => 10, 'valoraciones.nutricion_whatsapp.prueba_telefonos' => [],
        ]);
        Cache::flush();
        Mail::fake();
        Queue::fake([CallQueuedClosure::class]);
        Http::swap(new Factory(app('events')));
        Http::preventStrayRequests();
        Http::fake(fn ($request) => str_contains($request->url(), 'waha-prueba.test') ? $this->waha($request) : $this->ghl($request));

        DB::beginTransaction();
        try {
            $this->team = Team::query()->oldest()->firstOrFail();
            \App\Models\WhatsAppLine::forTeam($this->team->getKey())->forceFill(['status' => 'WORKING'])->save();
            \App\Modules\ClartoModules::enable('whatsapp');   // rolled back with the rest
            $this->switchOff();
            config(['valoraciones.cierre.activo' => true]);
            $this->dates();
            $this->answers();
            $this->noReply();
            $this->exceptions();
            $this->caps();
            $this->dailyCap();
            $this->backfill();
        } finally {
            Carbon::setTestNow();
            DB::rollBack();
        }
        $this->line(sprintf('RESULT: %d passed, %d failed (GoHighLevel and WAHA simulated with Http::fake; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function switchOff(): void
    {
        [$closing] = $this->lead('3_6m', '2026-08-08');
        $before = $this->writes;
        $this->check('Interruptor · apagado por defecto (CIERRE_LEADS_ACTIVO): se guarda la fecha en Liberu, pero ni se escribe en GHL ni corren el reloj ni los envíos',
            config('valoraciones.cierre.activo') === false && $closing?->fecha->format('Y-m-d') === '2027-02-08' && $this->writes === $before
            && LeadClosing::tick() === [] && LeadClosing::runDue() === [] && $this->of($closing->opportunity_id, 'cierre_fecha') === null);
        $closing?->forceFill(['estado' => 'cerrado'])->save();
    }

    /** D1: request + upper limit of the horizon; 60 days for «only the value»; written to GHL with 0 rounds. */
    private function dates(): void
    {
        $base = Carbon::parse('2026-01-15', 'Europe/Madrid');
        $got = [];
        foreach (['Menos de 3 meses', 'De 3 a 6 meses', 'De 6 a 12 meses', 'Más de 12 meses', 'Solo quiero conocer el valor', 'No indicado'] as $plazo) {
            $got[] = LeadClosing::closingDate($base, $plazo)->format('Y-m-d').':'.LeadClosing::variant($plazo);
        }
        $this->check('D1 · fecha de cierre por plazo: <3 m → 3 meses (U), 3–6 → 6 (M), 6–12 → 12 (M), >12 → 12 (L), solo valor → 60 días (V), no indicado → 6 (M)',
            $got === ['2026-04-15:u', '2026-07-15:m', '2027-01-15:m', '2027-01-15:l', '2026-03-16:v', '2026-07-15:m']);
        [$closing, , , $opp, $request] = $this->lead('menos_3m', '2026-11-08');
        $this->check('D1 · al sincronizar: registro con la fecha y escrita en GHL (cierre_fecha, cierre_rondas 0)',
            $closing?->fecha->format('Y-m-d') === '2027-02-08' && $closing->variante === 'u' && $this->of($opp, 'cierre_fecha') === '2027-02-08' && $this->of($opp, 'cierre_rondas') === '0');
        $closing->forceFill(['rondas' => 1])->save();
        $newer = $this->request('3_6m', '2026-12-01', (string) $request->contact['telefono'], 'CL MAYOR 12');
        $newer->forceFill(['ghl_contact_id' => $request->ghl_contact_id, 'ghl_opportunity_id' => $opp])->save();
        LeadClosing::register($newer, $opp, (string) $request->ghl_contact_id);
        $closing->refresh();
        $this->check('§6.2 · nueva solicitud sobre el mismo inmueble: la fecha se recalcula desde ella y las rondas vuelven a 0',
            $closing->fecha->format('Y-m-d') === '2027-06-01' && $closing->rondas === 0 && $closing->valuation_request_id === $newer->getKey() && $this->of($opp, 'cierre_fecha') === '2027-06-01');
        $closing->forceFill(['estado' => 'cerrado'])->save();
    }

    /** Due on Monday 8/2/2027: tick at 9:00 plans the WhatsApp; it goes out in the window; each answer. */
    private function answers(): void
    {
        $L = [];
        $L[1] = $this->lead('3_6m', '2026-08-08');
        $L[2] = $this->lead('3_6m', '2026-08-08');
        $L[3] = $this->lead('menos_3m', '2026-11-08');
        $L[4] = $this->lead('menos_3m', '2026-11-08');
        $L[5] = $this->lead('mas_12m', '2026-02-08');
        $L[6] = $this->lead('solo_informacion', '2026-12-10');
        $L[7] = $this->lead('', '2026-08-08');
        $L[8] = $this->lead('3_6m', '2026-08-08', ['situacion' => 'Con otra agencia']);
        $L[9] = $this->lead('3_6m', '2026-08-08');
        $L[10] = $this->lead('3_6m', '2026-08-08');
        $this->at('2027-02-08 09:00');
        $tick = LeadClosing::tick();
        $planned = LeadClosing::query()->whereIn('id', array_map(fn ($l) => $l[0]->getKey(), $L))->whereNotNull('send_after')->get();
        $this->check('§7.4.3 · tarea diaria (lunes 9:00): los 10 cierres vencidos quedan planificados en la ventana 17:30–18:30, sin consentimiento comercial (servicio)',
            ($tick['planificado'] ?? 0) === 10 && $planned->count() === 10
            && $planned->every(fn (LeadClosing $c): bool => preg_match('/^(17:[3-5]\d|18:[0-2]\d)$/', $c->send_after->timezone('Europe/Madrid')->format('H:i')) === 1));
        $this->at('2027-02-08 12:00');
        LeadClosing::runDue();
        $early = count($this->wahaSends);
        $this->at('2027-02-08 18:25');
        for ($i = 0; $i < 12; $i++) {
            LeadClosing::runDue();
        }
        $text = fn (int $k): string => $this->texts($L[$k][2])[0] ?? '';
        $c1 = Communication::query()->where('phone', $L[1][2])->where('source', 'cierre')->first();
        $this->check('§4.1 · antes de la ventana no sale; en la ventana, un WhatsApp por cierre, registrado como servicio (purpose servicio, source cierre)',
            $early === 0 && collect($L)->every(fn ($l): bool => count($this->texts($l[2])) === 1) && $c1?->purpose === 'servicio');
        $this->check('§4.1 · CI-M de tú: nombre, «tu vivienda de Calle Mayor 12 (…)», 4 opciones, «Responde solo con el número», firma y BAJA',
            str_starts_with($text(1), 'Hola, Ana. Te escribimos desde CLARTO. Hace unos meses pediste la valoración de tu vivienda de Calle Mayor 12 (')
            && str_contains($text(1), "para no escribirte de más.\n1. Ya está vendido.\n2. Sigo queriendo vender.\n3. Lo dejo para más adelante.\n4. Ya no quiero vender.\nResponde solo con el número.\nEquipo CLARTO\nSi prefieres que no te escribamos, responde BAJA.")
            && mb_strlen($text(1)) <= 450);
        $this->check('§4.1 · variantes: CI-U «hace unos 3 meses… vender pronto», CI-L «¿Ha llegado el momento?», CI-V «solo para conocer su valor», con otra agencia «Sigo con mi agencia»',
            str_contains($text(3), 'Hace unos 3 meses pediste la valoración') && str_contains($text(5), 'Hace un año') && str_contains($text(5), '2. Sí, quiero vender.')
            && str_contains($text(6), 'solo para conocer su valor. Por si algo ha cambiado:') && str_contains($text(8), 'lo tenías con una agencia. ¿Cómo va?') && str_contains($text(8), '4. Sigo con mi agencia.'));
        $contact1 = $this->contacts[$L[1][1]];
        $this->check('§7.4.4 · antes de enviar: cierre_respuesta vaciado, cierre_inmueble en el contacto, etiqueta cierre-en-curso y nota',
            $this->of($L[1][3], 'cierre_respuesta') === '' && str_starts_with((string) $this->cf($L[1][1], 'cierre_inmueble'), 'tu vivienda de Calle Mayor 12')
            && in_array('cierre-en-curso', $contact1['tags'], true) && $this->noted($L[1][1], 'WhatsApp de cierre CI-M enviado') && $L[1][0]->refresh()->estado === 'enviado');

        // Answers (Monday evening).
        $this->at('2027-02-08 19:10');
        foreach ([1 => '1', 2 => '2.', 3 => 'opción 2', 4 => 'Opción 2', 5 => 'la 3', 6 => 'MÁS ADELANTE', 7 => '4 - ya no', 8 => '1️⃣', 9 => 'Lo vendimos en septiembre con otra inmobiliaria', 10 => 'BAJA'] as $k => $body) {
            $this->in($L[$k][2], $body);
        }
        $this->closures();
        $c = fn (int $k): LeadClosing => $L[$k][0]->refresh();
        $last = fn (int $k): string => (string) last($this->texts($L[$k][2]));
        $noTag = fn (int $k): bool => ! in_array('respondio-whatsapp', $this->contacts[$L[$k][1]]['tags'], true) && ! in_array('retomar-mas-adelante', $this->contacts[$L[$k][1]]['tags'], true);
        $this->check('§3.1 · «1» (situación desconocida): Vendido, cerrado, fecha vaciada en GHL, A1 con la pregunta A/B, sin respondio-whatsapp',
            $this->of($L[1][3], 'cierre_respuesta') === 'Vendido' && $c(1)->estado === 'cerrado' && $this->of($L[1][3], 'cierre_fecha') === '' && str_contains($last(1), '(responde A) o por tu cuenta (responde B)') && $noTag(1));
        $this->check('§3.1 · «1️⃣» con la situación ya conocida (otra agencia): Vendido y A1 sin la pregunta A/B',
            $this->of($L[8][3], 'cierre_respuesta') === 'Vendido' && str_starts_with($last(8), '¡Enhorabuena, Ana!') && ! str_contains($last(8), 'responde A'));
        $this->check('§3.1 · «2.» no urgente: Quiere vender, fecha hoy + 60 días, ronda 1, A2',
            $this->of($L[2][3], 'cierre_respuesta') === 'Quiere vender' && $c(2)->fecha->format('Y-m-d') === '2027-04-09' && $c(2)->rondas === 1 && $this->of($L[2][3], 'cierre_rondas') === '1'
            && str_starts_with($last(2), 'Perfecto, Ana. Se lo pasamos ahora al equipo') && $noTag(2));
        $this->check('§4.3 · «opción 2» urgente: U2 en lugar de A2 (visita sin coste, aviso de la semana), espera urgente con fecha hoy + 7',
            $c(3)->estado === 'esperando_urgente' && $c(3)->fecha->format('Y-m-d') === '2027-02-15' && str_contains($last(3), 'un asesor de CLARTO va a ver tu vivienda de Calle Mayor 12')
            && str_contains($last(3), 'Si no sabemos de ti en una semana'));
        $this->check('§3.1 · «la 3» y «MÁS ADELANTE»: Más adelante, fecha hoy + 6 meses, ronda 1, A3, sin retomar-mas-adelante (no compite con WF-12)',
            $this->of($L[5][3], 'cierre_respuesta') === 'Más adelante' && $c(5)->fecha->format('Y-m-d') === '2027-08-08' && $c(5)->rondas === 1
            && $this->of($L[6][3], 'cierre_respuesta') === 'Más adelante' && str_starts_with($last(6), 'Entendido, Ana.') && $noTag(5) && $noTag(6));
        $this->check('§3.1 · «4 - ya no»: No quiere vender, cerrado, A4', $this->of($L[7][3], 'cierre_respuesta') === 'No quiere vender' && $c(7)->estado === 'cerrado' && str_starts_with($last(7), 'Gracias por decírnoslo, Ana.'));
        $this->check('§3.1 · texto libre: Sin clasificar (tarea a Susel en WF-15), A0, y el camino de hoy (nota + respondio-whatsapp para WF-04)',
            $this->of($L[9][3], 'cierre_respuesta') === 'Sin clasificar' && $c(9)->estado === 'sin_clasificar' && str_starts_with($last(9), 'Gracias, Ana. Lo lee ahora una persona')
            && in_array('respondio-whatsapp', $this->contacts[$L[9][1]]['tags'], true) && $this->noted($L[9][1], 'Lo vendimos en septiembre'));
        $this->check('§3.1 · BAJA: Baja en cierre_respuesta, cerrado, DND de WhatsApp y confirmación de tú',
            $this->of($L[10][3], 'cierre_respuesta') === 'Baja' && $c(10)->estado === 'cerrado' && ($this->contacts[$L[10][1]]['dndSettings']['WhatsApp']['status'] ?? '') === 'active'
            && $last(10) === 'Hecho. No te enviaremos más mensajes por WhatsApp. Equipo CLARTO');
        $this->in($L[1][2], 'A');
        $this->closures();
        $this->check('§4.2 · «A» tras el «1»: solo escribe situacion_comercial «Con otra agencia», sin confirmación', $this->of($L[1][3], 'situacion_comercial') === 'Con otra agencia' && count($this->texts($L[1][2])) === 2);
        $this->check('§3.2 · reglas: «10 de enero», «vendido» y «no» no se interpretan; «*3*», «Opcion 4», «2) sí» sí',
            LeadClosing::number('10 de enero') === null && LeadClosing::number('vendido') === null && LeadClosing::number('no') === null
            && LeadClosing::number('*3*') === 3 && LeadClosing::number('Opcion 4') === 4 && LeadClosing::number('2) sí') === 2 && LeadClosing::ab(' b ') === 'B');

        // Next day: the urgent one that answers again → +60; Susel classifies the free text by hand in GHL.
        $this->at('2027-02-09 10:00');
        $this->in($L[4][2], 'El martes por la tarde');
        $this->closures();
        $this->opps[$L[9][3]]['customFields'] = $this->merge($this->opps[$L[9][3]]['customFields'], [['id' => 'of-cierre_respuesta', 'fieldValue' => 'Más adelante']]);
        $this->at('2027-02-10 09:00');
        LeadClosing::tick();
        $this->check('§3.1 · urgente que responde tras U2: fecha hoy + 60 y vuelve a programado; su mensaje sigue el camino de hoy (respondio-whatsapp)',
            $c(4)->estado === 'programado' && $c(4)->fecha->format('Y-m-d') === '2027-04-10' && in_array('respondio-whatsapp', $this->contacts[$L[4][1]]['tags'], true));
        $this->check('§7.4.3 · Susel elige «Más adelante» en GHL para el texto libre: el panel aplica su reloj (hoy + 6 meses, ronda 1)',
            $c(9)->estado === 'programado' && $c(9)->fecha->format('Y-m-d') === '2027-08-10' && $c(9)->rondas === 1);
        $this->at('2027-02-15 09:00');
        LeadClosing::tick();
        $this->check('§3.1 · urgente sin respuesta ni avance de etapa en 7 días: «Sin respuesta» (Perdida en WF-15)', $c(3)->estado === 'cerrado' && $this->of($L[3][3], 'cierre_respuesta') === 'Sin respuesta');
        $this->closeAll();
    }

    /** D2: WhatsApp, e-mail after 3 working days, «Sin respuesta» 7 days after the last message; no WhatsApp → e-mail at once. */
    private function noReply(): void
    {
        [$a, $ca, $pa, $oa] = $this->lead('3_6m', '2026-08-22');
        [$b, $cb, $pb, $ob] = $this->lead('3_6m', '2026-08-22', ['tags' => ['baja-whatsapp']]);
        [$d, , $pd, $od] = $this->lead('3_6m', '2026-08-22', ['tags' => ['no-contactar']]);
        $this->at('2027-02-22 09:00');
        LeadClosing::tick();
        $this->at('2027-02-22 18:25');
        LeadClosing::runDue();
        $this->check('D2 · sin WhatsApp posible (baja-whatsapp previa): correo de cierre el día 0 (cierre-correo), nada por WhatsApp',
            $b->refresh()->estado === 'recordado' && $b->canal === 'correo' && in_array('cierre-correo', $this->contacts[$cb]['tags'], true) && $this->texts($pb) === []);
        $this->check('§3 · no-contactar: Baja sin mensaje', $d->refresh()->estado === 'cerrado' && $this->of($od, 'cierre_respuesta') === 'Baja' && $this->texts($pd) === []);
        $this->at('2027-02-24 09:00');
        LeadClosing::tick();
        $still = $a->refresh()->estado;
        $this->at('2027-02-25 09:00');
        LeadClosing::tick();
        $this->check('D2 · sin respuesta: el martes y el miércoles sigue esperando; a los 3 días laborables, correo de recordatorio (cierre-correo)',
            $still === 'enviado' && $a->refresh()->estado === 'recordado' && in_array('cierre-correo', $this->contacts[$ca]['tags'], true) && count($this->texts($pa)) === 1);
        $this->at('2027-03-03 09:00');
        LeadClosing::tick();
        $waiting = $a->refresh()->estado;
        $this->at('2027-03-04 09:00');
        LeadClosing::tick();
        $this->check('D2 · a los 7 días del último mensaje: «Sin respuesta», cerrado y fecha vaciada (unos 10 días en total)',
            $waiting === 'recordado' && $a->refresh()->estado === 'cerrado' && $this->of($oa, 'cierre_respuesta') === 'Sin respuesta' && $this->of($oa, 'cierre_fecha') === '');
        $this->closeAll();
    }

    /** §3.3: appointment/stages 5–7, won, nurture, active conversation, several properties, a date changed by hand, language. */
    private function exceptions(): void
    {
        $s = '2026-09-01';   // 3–6 months → due Monday 1/3/2027
        [$e1, $c1, $p1, $o1] = $this->lead('3_6m', $s, ['stage' => 'S5']);
        [, $c2] = $this->lead('3_6m', $s, ['tags' => ['cita-agendada']]);
        [$e3, $c3] = $this->lead('3_6m', $s, ['status' => 'won']);
        [$e4] = $this->lead('3_6m', $s, ['tags' => ['nutricion-activa']]);
        [$e5, , $p5] = $this->lead('3_6m', $s);
        [$e5b, , $p5b] = $this->lead('3_6m', $s);
        [$e5c, , $p5c] = $this->lead('3_6m', $s);
        [$m1, $mc, $mp, $mo1, $mr] = $this->lead('3_6m', $s);
        [$m2, , , $mo2] = $this->lead('3_6m', $s, ['contact' => $mc, 'phone' => $mp, 'address' => 'CL NUEVA 3']);
        [$e7, , , $o7] = $this->lead('mas_12m', '2026-06-01');
        [$e8, $c8] = $this->lead('3_6m', $s, ['idioma' => 'en · English']);
        $this->at('2027-02-20 12:00');
        $this->in($p5, 'Gracias, lo hablamos');
        $this->closures();
        $this->at('2027-02-25 12:00');
        \App\Communications\Communications::record($this->team->getKey(), 'whatsapp', Communication::OUT, ['phone' => $p5b, 'body' => 'Mensaje del asesor', 'source' => 'panel']);
        \App\Communications\Communications::record($this->team->getKey(), 'whatsapp', Communication::OUT, ['phone' => $p5c, 'body' => 'Nutrición', 'source' => 'nutricion']);
        $this->opps[$o7]['customFields'] = $this->merge($this->opps[$o7]['customFields'], [['id' => 'of-cierre_fecha', 'fieldValue' => '2027-03-01']]);   // Susel, by hand
        $this->at('2027-03-01 09:00');
        LeadClosing::tick();
        $this->check('§3.3 · etapas 5–7: cierre-revisar (tarea a Susel), nada automático, fecha + 14 días',
            $e1->refresh()->send_after === null && in_array('cierre-revisar', $this->contacts[$c1]['tags'], true) && $e1->fecha->format('Y-m-d') === '2027-03-15' && $this->of($o1, 'cierre_fecha') === '2027-03-15');
        $this->check('§3.3 · cita-agendada: también cierre-revisar', in_array('cierre-revisar', $this->contacts[$c2]['tags'], true));
        $this->check('§3.3 · encargo firmado (Ganada): nada, el registro se archiva', $e3->refresh()->estado === 'cerrado' && ! in_array('cierre-revisar', $this->contacts[$c3]['tags'], true) && ! in_array('cierre-en-curso', $this->contacts[$c3]['tags'], true));
        $this->check('§2 · nutrición activa: se aplaza 7 días', $e4->refresh()->estado === 'aplazado' && $e4->fecha->format('Y-m-d') === '2027-03-08');
        $this->check('§6.2 · conversación activa: WhatsApp recibido el 20/2 → aplazado al 13/3 (+21, aplazamiento, no reinicio); enviado a mano desde el panel el 25/2 → 18/3; un automático no cuenta',
            $e5->refresh()->fecha->format('Y-m-d') === '2027-03-13' && $e5->estado === 'aplazado' && $e5b->refresh()->fecha->format('Y-m-d') === '2027-03-18'
            && $e5c->refresh()->send_after !== null && $e5->rondas === 0);
        $this->check('§3.3 · varios inmuebles del mismo contacto: un solo cierre en curso; el segundo espera', ($m1->refresh()->send_after !== null) xor ($m2->refresh()->send_after !== null)
            && in_array('Otro cierre en curso para el mismo contacto', [$m1->motivo, $m2->motivo], true));
        $this->check('§6.1 · fecha cambiada a mano en GHL (adelantada al 1/3): manda la de GHL y se planifica', $e7->refresh()->send_after !== null && $e7->fecha->format('Y-m-d') === '2027-03-01');
        $this->check('§3.3 · idioma «en»: tarea a Susel en lugar del mensaje', in_array('cierre-revisar', $this->contacts[$c8]['tags'], true) && $e8->refresh()->send_after === null);
        $this->at('2027-03-01 18:25');
        for ($i = 0; $i < 6; $i++) {
            LeadClosing::runDue();
        }
        $first = $m1->refresh()->estado === 'enviado' ? [$m1, $mo1, 'Calle Mayor 12'] : [$m2, $mo2, 'Calle Nueva 3'];
        $second = $first[0]->is($m1) ? $m2 : $m1;
        $this->check('§3.3 · varios inmuebles: el texto nombra el inmueble del cierre', str_contains((string) last($this->texts($mp)), 'tu vivienda de '.$first[2]));
        $this->at('2027-03-01 19:00');
        $this->in($mp, '4');
        $this->closures();
        $this->at('2027-03-02 09:00');
        LeadClosing::tick();
        $this->check('§3.3 · resuelto el primero (respuesta «4» a ese inmueble), el segundo sigue: su conversación de ayer lo aplaza 21 días',
            $this->of($first[1], 'cierre_respuesta') === 'No quiere vender' && $second->refresh()->estado === 'aplazado' && $second->fecha->format('Y-m-d') === '2027-03-22');
        $this->at('2027-03-15 09:00');
        LeadClosing::tick();
        $this->check('§3.3 · etapas 5–7: a los 14 días sin cambios (etapa, estado, fecha) se envía el cierre normal', $e1->refresh()->send_after !== null);
        $this->closeAll();
    }

    /** D3: at most 2 rounds, never past 24 months; a task 7 days before; Lost «Decide no vender» without a message. */
    private function caps(): void
    {
        [$r2, $c2, $p2, $o2] = $this->lead('3_6m', '2026-10-12');   // due Monday 12/4/2027
        $r2->forceFill(['rondas' => 2])->save();
        [$old, $cold, $pold, $oold] = $this->lead('3_6m', '2025-03-01');   // 24 months on 1/3/2027
        $this->at('2027-04-05 09:00');
        LeadClosing::tick();
        $this->check('D3 · 2 rondas hechas: 7 días antes, cierre-revisar (tarea «se cerrará el 12/04/2027») y nada enviado',
            in_array('cierre-revisar', $this->contacts[$c2]['tags'], true) && $this->noted($c2, 'se cerrará el 12/04/2027') && $r2->refresh()->send_after === null);
        $this->check('D3 · 24 meses desde la solicitud: sin mensaje, tarea a Susel y cierre a los 7 días',
            in_array('cierre-revisar', $this->contacts[$cold]['tags'], true) && $old->refresh()->fecha->format('Y-m-d') === '2027-04-12' && $old->send_after === null);
        $this->at('2027-04-12 09:00');
        LeadClosing::tick();
        $this->check('D3 · al llegar la fecha: «No quiere vender» (Perdida en WF-15) sin ningún WhatsApp',
            $r2->refresh()->estado === 'cerrado' && $this->of($o2, 'cierre_respuesta') === 'No quiere vender' && $old->refresh()->estado === 'cerrado' && $this->texts($p2) === [] && $this->texts($pold) === []);
        [$clamp] = $this->lead('3_6m', '2025-06-01');
        $clamp->forceFill(['estado' => 'enviado'])->save();
        $clamp->applyAnswer('Más adelante', new \App\Acquisition\GhlClient);
        $this->check('D3 · «más adelante» cerca del tope: la fecha nueva nunca pasa de 24 meses desde la solicitud', $clamp->refresh()->fecha->format('Y-m-d') === '2027-06-01');
        $this->closeAll();
    }

    /** §9.1: at most 10 new closings a day. */
    private function dailyCap(): void
    {
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $ids[] = $this->lead('3_6m', '2026-10-19')[0]->getKey();   // due Monday 19/4/2027
        }
        $this->at('2027-04-19 09:00');
        $tick = LeadClosing::tick();
        $this->check('§9.1 · tope diario: de 12 vencidos el mismo día, 10 planificados y 2 esperan al día siguiente',
            LeadClosing::query()->whereIn('id', $ids)->whereNotNull('send_after')->count() === 10 && ($tick['tope_diario'] ?? 0) === 2);
        $this->closeAll();
    }

    /** D5: existing open opportunities; overdue ones spread over 4 weeks, oldest first, --simular writes nothing. */
    private function backfill(): void
    {
        $this->at('2027-05-03 10:00');   // Monday
        $mine = [];
        for ($i = 0; $i < 25; $i++) {
            $mine[] = $this->lead('3_6m', Carbon::parse('2025-08-01')->addDays($i * 7)->format('Y-m-d'), ['register' => false])[3];   // all overdue
        }
        $future = $this->lead('3_6m', '2027-04-01', ['register' => false])[3];
        $won = $this->lead('3_6m', '2026-01-01', ['register' => false, 'status' => 'won'])[3];
        config(['ghl.alta_desde' => '2024-01-01']);
        $previa = $this->lead('3_6m', '2023-11-01', ['register' => false])[3];
        $before = [$this->writes, LeadClosing::query()->count()];
        $rows = collect(LeadClosing::backfill(true))->keyBy('oportunidad');
        $this->check('D5 · --simular: lista las 26 abiertas (25 vencidas), sin la ganada ni la anterior a GHL_ALTA_DESDE, y no escribe nada (ni Liberu ni GHL)',
            collect($mine)->every(fn ($o) => ($rows[$o]['accion'] ?? '') === 'vencida') && ($rows[$future]['accion'] ?? '') === 'fecha'
            && ! $rows->has($won) && ! $rows->has($previa) && [$this->writes, LeadClosing::query()->count()] === $before);
        LeadClosing::backfill(false);
        $dates = collect($mine)->map(fn ($o) => LeadClosing::query()->where('opportunity_id', $o)->value('fecha'))->map(fn ($d) => Carbon::parse($d)->format('Y-m-d'));
        $perDay = $dates->countBy();
        $this->check('D5 · puesta en marcha: 25 vencidas repartidas desde mañana en días laborables, 2 al día como máximo (25/20), dentro de 4 semanas, la más antigua primero, fecha escrita en GHL',
            $dates->first() === '2027-05-04' && $perDay->max() <= 2 && $dates->last() <= NurturePlan::workingDaysAfter(Carbon::parse('2027-05-03', 'Europe/Madrid'), 20)->format('Y-m-d')
            && $dates->values()->all() === $dates->sort()->values()->all() && $this->of($mine[0], 'cierre_fecha') === '2027-05-04'
            && LeadClosing::query()->where('opportunity_id', $future)->value('fecha') !== null && LeadClosing::query()->where('opportunity_id', $won)->doesntExist());
        config(['ghl.alta_desde' => null]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A valuation request + simulated GHL contact and opportunity (stage 3 «Valoración entregada») + its closing.
     *
     * @param  array<string, mixed>  $o
     * @return array{0: ?LeadClosing, 1: string, 2: string, 3: string, 4: \App\Valuations\ValuationRequest}
     */
    private function lead(string $plazo, string $solicitud, array $o = []): array
    {
        $this->n++;
        $phone = $o['phone'] ?? '+3460098'.str_pad((string) $this->n, 4, '0', STR_PAD_LEFT);
        $contactId = $o['contact'] ?? 'CT-'.$this->n;
        $oppId = 'OPP-'.$this->n;
        $r = $this->request($plazo, $solicitud, $phone, $o['address'] ?? 'CL MAYOR 12');
        $r->forceFill(['ghl_contact_id' => $contactId, 'ghl_opportunity_id' => $oppId])->save();
        $this->contacts[$contactId] ??= ['id' => $contactId, 'locationId' => 'LOC-CLARTO', 'email' => "prueba.cierre{$this->n}@example.com", 'phone' => $phone,
            'tags' => ['valoracion-gratuita', ...($o['tags'] ?? [])], 'customFields' => isset($o['idioma']) ? [['id' => 'cf-idioma', 'value' => $o['idioma']]] : [], 'dndSettings' => []];
        $this->opps[$oppId] = ['id' => $oppId, 'name' => 'Valoración · Sagunto #'.$this->n, 'status' => $o['status'] ?? 'open', 'contactId' => $contactId, 'pipelineId' => 'PIPE-CAPTACION',
            'pipelineStageId' => $o['stage'] ?? 'S3', 'lastStageChangeAt' => Carbon::parse($solicitud)->addDay()->toIso8601String(),
            'customFields' => array_values(array_filter([
                ['id' => 'of-plazo_venta', 'fieldValue' => \App\Valuations\GhlValuationSync::PLAZOS[$plazo] ?? 'No indicado'],
                isset($o['situacion']) ? ['id' => 'of-situacion_comercial', 'fieldValue' => $o['situacion']] : null,
            ]))];

        return [($o['register'] ?? true) ? LeadClosing::register($r, $oppId, $contactId) : null, $contactId, $phone, $oppId, $r];
    }

    private function request(string $plazo, string $solicitud, string $phone, string $address): \App\Valuations\ValuationRequest
    {
        $r = \App\Valuations\ValuationRequest::query()->create([
            'request_id' => (string) Str::uuid(), 'team_id' => $this->team->getKey(), 'operation' => 'venta', 'status' => 'estimada',
            'property' => ['confirmado_por_usuario' => true, 'direccion_confirmada' => $address, 'municipio' => 'SAGUNTO / SAGUNT', 'codigo_postal' => '46520', 'tipo' => 'piso'],
            'contact' => ['nombre' => 'Ana Ficticia PRUEBA', 'email' => 'prueba.cierre@example.com', 'telefono' => $phone, 'plazo_venta' => $plazo],
            // No commercial box: the closing is service (§5).
            'consent' => ['version' => '2026-11-24', 'fecha' => $solicitud, 'comercial' => ['email' => false, 'whatsapp' => false]],
        ]);
        $r->forceFill(['reference' => 'VAL-C'.str_pad((string) $r->getKey(), 5, '0', STR_PAD_LEFT), 'created_at' => Carbon::parse($solicitud.' 10:00', 'Europe/Madrid')])->save();

        return $r->refresh();
    }

    private function at(string $local): void
    {
        Carbon::setTestNow(Carbon::parse($local, 'Europe/Madrid')->timezone(config('app.timezone')));
    }

    private function in(string $phone, string $body): void
    {
        Communication::query()->create(['team_id' => $this->team->getKey(), 'channel' => 'whatsapp', 'direction' => Communication::IN, 'phone' => $phone, 'body' => $body,
            'status' => 'recibido', 'idempotency_key' => 'in:prueba:'.Str::uuid(), 'provider_id' => (string) Str::uuid(), 'sent_at' => now()]);
    }

    /** The queued closures (afterCommit never fires inside the rolled-back transaction). */
    private function closures(): void
    {
        foreach (Queue::pushed(CallQueuedClosure::class) as $job) {
            app()->call([$job, 'handle']);
        }
        Queue::fake([CallQueuedClosure::class]);
    }

    private function closeAll(): void
    {
        LeadClosing::query()->update(['estado' => 'cerrado', 'send_after' => null]);
    }

    private function of(string $oppId, string $key): ?string
    {
        $v = collect($this->opps[$oppId]['customFields'] ?? [])->firstWhere('id', 'of-'.$key)['fieldValue'] ?? null;

        return $v === null ? null : (string) $v;
    }

    private function cf(string $contactId, string $key): ?string
    {
        return collect($this->contacts[$contactId]['customFields'] ?? [])->firstWhere('id', 'cf-'.$key)['value'] ?? null;
    }

    private function noted(string $contactId, string $needle): bool
    {
        return collect($this->notes)->contains(fn (array $n): bool => $n['contact'] === $contactId && str_contains($n['body'], $needle));
    }

    /** @return list<string> WhatsApp texts sent to a phone */
    private function texts(string $phone): array
    {
        return array_values(array_map(fn (array $b): string => (string) ($b['text'] ?? ''), array_filter($this->wahaSends, fn (array $b): bool => ($b['chatId'] ?? '') === ltrim($phone, '+').'@c.us')));
    }

    /** @param list<array<string, mixed>> $current @param list<array<string, mixed>> $fields @return list<array<string, mixed>> */
    private function merge(array $current, array $fields, string $prop = 'fieldValue'): array
    {
        foreach ($fields as $f) {
            $current = array_values(array_filter($current, fn (array $c): bool => $c['id'] !== $f['id']));
            $current[] = ['id' => $f['id'], $prop => $f['fieldValue'] ?? $f['value'] ?? null];
        }

        return $current;
    }

    /** Stateful simulated GHL: custom fields, pipeline, contacts (tags, notes, fields) and opportunities. */
    private function ghl($request): mixed
    {
        if (! $request->hasHeader('Authorization', 'Bearer pit-prueba')) {
            return Http::response(['message' => 'unauthorized'], 401);
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $body = (array) $request->data();
        $method = $request->method();
        if ($method !== 'GET') {
            $this->writes++;
        }
        if ($method === 'GET' && str_ends_with($path, '/customFields')) {
            $opportunity = ['cierre_fecha', 'cierre_respuesta', 'cierre_rondas', 'situacion_comercial', 'plazo_venta'];
            $contact = ['cierre_inmueble', 'ultimo_contacto_fecha', 'idioma', 'consentimiento_comercial_whatsapp', 'consentimiento_comercial_whatsapp_fecha', 'baja_fecha', 'baja_canal', 'baja_origen'];

            return Http::response(['customFields' => [...array_map(fn ($k) => ['id' => 'of-'.$k, 'fieldKey' => 'opportunity.'.$k], $opportunity), ...array_map(fn ($k) => ['id' => 'cf-'.$k, 'fieldKey' => 'contact.'.$k], $contact)]]);
        }
        if ($method === 'GET' && $path === '/opportunities/pipelines') {
            return Http::response(['pipelines' => [['id' => 'PIPE-CAPTACION', 'stages' => array_map(fn (int $i): array => ['id' => 'S'.$i, 'position' => $i - 1], range(1, 9))]]]);
        }
        if (preg_match('#^/contacts/([A-Za-z0-9-]+)(/tags|/notes)?$#', $path, $m) && isset($this->contacts[$m[1]])) {
            $id = $m[1];
            if (($m[2] ?? '') === '/tags') {
                $this->contacts[$id]['tags'] = $method === 'POST' ? array_values(array_unique([...$this->contacts[$id]['tags'], ...$body['tags']])) : array_values(array_diff($this->contacts[$id]['tags'], $body['tags']));

                return Http::response(['tags' => $this->contacts[$id]['tags']]);
            }
            if (($m[2] ?? '') === '/notes') {
                $this->notes[] = ['contact' => $id, 'body' => (string) ($body['body'] ?? '')];

                return Http::response(['note' => ['id' => 'N'.count($this->notes)]], 201);
            }
            if ($method === 'PUT') {
                $this->contacts[$id]['customFields'] = $this->merge($this->contacts[$id]['customFields'], (array) ($body['customFields'] ?? []), 'value');
                $this->contacts[$id]['dndSettings'] = [...$this->contacts[$id]['dndSettings'], ...(array) ($body['dndSettings'] ?? [])];
            }

            return Http::response(['contact' => $this->contacts[$id]]);
        }
        if (preg_match('#^/opportunities/([A-Za-z0-9-]+)$#', $path, $m) && isset($this->opps[$m[1]])) {
            if ($method === 'PUT') {
                $this->opps[$m[1]]['customFields'] = $this->merge($this->opps[$m[1]]['customFields'], (array) ($body['customFields'] ?? []));
            }

            return Http::response(['opportunity' => $this->opps[$m[1]]]);
        }

        return Http::response(['message' => 'no simulado: '.$method.' '.$path], 404);
    }

    /** Simulated WAHA: always linked; sendText recorded. */
    private function waha($request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'GET' && str_starts_with($path, '/api/sessions/')) {
            return Http::response(['name' => 'default', 'status' => 'WORKING']);
        }
        if ($request->method() === 'POST' && $path === '/api/sendText') {
            $this->wahaSends[] = (array) $request->data();

            return Http::response(['id' => 'true_'.count($this->wahaSends)], 201);
        }

        return Http::response(['message' => 'WAHA simulado: no disponible'], 422);
    }

    private function check(string $label, bool $ok): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label);
    }
}
