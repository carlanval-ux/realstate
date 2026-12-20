<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Pages\WeeklyReportPage;
use App\Filament\Pages\WeeklyReportSettingsPage;
use App\Filament\Pages\WeeklyUpdateForm;
use App\Models\AiSetting;
use App\Models\Communication;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Modules\ClartoModules;
use App\Valuations\BrandPdf;
use App\WeeklyReport\VoiceNotes;
use App\WeeklyReport\WeeklyAgreement;
use App\WeeklyReport\WeeklyChat;
use App\WeeklyReport\WeeklyReport;
use App\WeeklyReport\WeeklyReports;
use App\WeeklyReport\WeeklySettings;
use App\WeeklyReport\WeeklyUpdate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\Foundation\ModuleManager\ModuleActivations;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * «Informe semanal de socios» end to end with a fictitious company and fictitious partners: Monday reminder from the
 * scheduler (e-mail on the array mailer, WhatsApp on a fake WAHA with Http::fake), the guided form, Tuesday's
 * coordination, the report (PDF, sending) and Thursday's agreements. Nothing is kept (rolled back).
 *
 *   php artisan clarto:informe-semanal-prueba
 */
final class TestWeeklyReport extends Command
{
    protected $signature = 'clarto:informe-semanal-prueba';

    protected $description = 'Test the partners\' weekly report with fake mail and WhatsApp (nothing is kept)';

    private int $pass = 0;

    private int $fail = 0;

    /** @var list<array<string, mixed>> every message the fake WAHA was asked to send */
    private array $whatsapp = [];

    private string $wahaStatus = 'WORKING';

    /** @var list<array<string, mixed>> every request the fake OpenRouter received */
    private array $ai = [];

    /** Body of the last page opened with get(). */
    private string $lastBody = '';

    /** What the fake OpenRouter answers: the model's text, or an HTTP status; a list = one per call, in order; a closure gets the request. */
    private string|int|array|\Closure $aiReply = 500;

    /** @var list<array{url: string, key: string, body: string}> every request the fake «voz» service received */
    private array $voz = [];

    /** What the fake «voz» service answers: [status, json], one per call (empty = 500). */
    private array $vozReply = [];

    /** Whether WAHA still has the audio file (it keeps it ~3 minutes); else the message is fetched again. */
    private bool $wahaFile = true;

    /** @var list<string> WAHA «one message with its media» requests */
    private array $wahaMessage = [];

    public function handle(): int
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync', 'app.staff_only' => false,
            'whatsapp.url' => 'http://waha.prueba:3000', 'whatsapp.api_key' => 'clave-prueba', 'whatsapp.session' => 'default',
            'whatsapp.voice_url' => 'http://voz.prueba:8000', 'whatsapp.voice_key' => 'clave-voz-prueba']);
        Http::fake(function (ClientRequest $r) {
            if (str_starts_with($r->url(), 'https://openrouter.ai/api/v1/chat/completions')) {
                $this->ai[] = $r->data();
                $reply = is_array($this->aiReply) ? (array_shift($this->aiReply) ?? 500) : $this->aiReply;
                $reply = $reply instanceof \Closure ? $reply($r->data()) : $reply;

                return is_int($reply) ? Http::response(['error' => ['message' => 'Rate limit exceeded (prueba)']], $reply)
                    : Http::response(['model' => $r->data()['model'] ?? '', 'choices' => [['message' => ['content' => $reply]]]]);
            }
            if (str_starts_with($r->url(), 'http://waha.prueba:3000/api/sendText')) {
                $this->whatsapp[] = $r->data();

                return Http::response(['id' => 'true_'.Str::random(12)]);
            }
            if (str_starts_with($r->url(), 'http://waha.prueba:3000/api/sessions/')) {
                return Http::response(['name' => 'prueba', 'status' => $this->wahaStatus]);
            }
            if (str_starts_with($r->url(), 'http://waha.prueba:3000/api/files/default/')) {
                return $this->wahaFile || str_contains($r->url(), 'otra-vez') ? Http::response('OGG-FICTICIO', 200, ['Content-Type' => 'audio/ogg']) : Http::response('', 404);
            }
            if (preg_match('#^http://waha\.prueba:3000/api/default/chats/[^/]+/messages/[^/?]+\?downloadMedia=true$#', $r->url())) {
                $this->wahaMessage[] = $r->url();

                return Http::response(['id' => 'x', 'hasMedia' => true, 'media' => ['url' => 'http://localhost:3000/api/files/default/otra-vez.oga', 'mimetype' => 'audio/ogg; codecs=opus']]);
            }
            if (str_starts_with($r->url(), 'http://voz.prueba:8000/transcribir?')) {
                $this->voz[] = ['url' => urldecode($r->url()), 'key' => $r->header('X-Voz-Clave')[0] ?? '', 'body' => $r->body()];
                [$status, $json] = array_shift($this->vozReply) ?? [500, ['error' => 'fallo']];

                return Http::response($json, $status);
            }

            return Http::response([], 404);   // nothing else may be called
        });
        $this->whatsappModule(true);

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
            Auth::logout();
        }
        $stray = collect(Http::recorded())->reject(fn (array $pair) => str_starts_with($pair[0]->url(), 'http://waha.prueba:3000/')
            || str_starts_with($pair[0]->url(), 'https://openrouter.ai/api/v1/chat/completions') || str_starts_with($pair[0]->url(), 'http://voz.prueba:8000/'))->count();
        $this->check('ninguna llamada fuera del WAHA, la IA y el servicio de voz simulados', $stray === 0, (string) $stray);
        $this->line(sprintf('RESULT: %d passed, %d failed (mail and WhatsApp simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $tag = Str::lower(Str::random(6));
        // Only the fictitious company counts: real companies with the reminder on are switched off (rolled back with the rest).
        WeeklySettings::query()->update(['enabled' => false]);
        $owner = $this->newUser('Titular Ficticia');
        $team = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => 'Asesoría Ficticia '.$tag, 'personal_team' => false]));
        $this->role($owner, $team, 'admin');
        $teamId = (int) $team->id;
        $ana = $this->user('Ana Ficticia', $team);
        $bruno = $this->user('Bruno Ficticio', $team);
        $celia = $this->user('Celia Ficticia', $team);
        $dario = $this->user('Darío Ficticio', $team);   // staff; optional coordinator later on, never a partner
        $eva = $this->user('Eva Ficticia', $team);       // staff, neither partner nor coordinator
        WhatsAppLine::query()->forceCreate(['team_id' => $teamId, 'session' => 'prueba-'.$tag, 'status' => WhatsAppLine::WORKING, 'templates' => WhatsAppLine::DEFAULT_TEMPLATES]);
        $mails = fn () => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values();
        $to = fn (Email $m): string => $m->getTo()[0]->getAddress();

        // ── Nobody is a partner until the owner says so ───────────────────────────────────────────────────────
        $this->check('sin configurar: nadie es socio ni coordinador', ! WeeklyReports::isPartner($ana, $teamId) && ! WeeklyReports::canCoordinate($dario, $teamId)
            && WeeklyReports::canCoordinate($owner, $teamId));
        $this->check('sin configurar: el programador no envía nada', WeeklyReports::runScheduled(CarbonImmutable::parse('2026-12-07 10:00', WeeklyReports::TZ)) === [] && $mails()->isEmpty());

        // ── Settings (as the owner, through the page) ─────────────────────────────────────────────────────────
        $this->check('ajustes: la persona no administradora no entra', $this->as($eva, $team, fn () => ! WeeklyReportSettingsPage::canAccess()));
        $this->panel($owner, $team);
        $page = Livewire::test(WeeklyReportSettingsPage::class);
        $page->set('data.partners', [
            ['user_id' => $ana->id, 'area' => 'Comercial', 'whatsapp' => '600 000 101'],
            ['user_id' => $bruno->id, 'area' => 'Alquileres', 'whatsapp' => '+34 600-000-102'],
            ['user_id' => $celia->id, 'area' => 'Gestoría', 'whatsapp' => ''],
        ])->set('data.coordinator_id', null)->set('data.enabled', true)->set('data.reminder_day', 1)
            ->set('data.reminder_time', '09:00')->set('data.deadline_time', '14:00')->call('save');
        $s = WeeklySettings::forTeam($teamId);
        $this->check('ajustes: socios con área y WhatsApp normalizado, sin coordinador fijo y recordatorio activo', $s->exists && $s->enabled && $s->coordinator_id === null
            && $s->partner($ana->id) === ['user_id' => $ana->id, 'area' => 'Comercial', 'whatsapp' => '+34600000101', 'idioma' => null] && $s->partner($bruno->id)['whatsapp'] === '+34600000102'
            && $s->partner($celia->id)['whatsapp'] === null && $s->reminder_time === '09:00' && $s->deadline_time === '14:00', json_encode($s->toArray()));
        Livewire::test(WeeklyReportSettingsPage::class)->set('data.partners', [['user_id' => $ana->id, 'area' => 'Comercial', 'whatsapp' => 'no es un número']])->call('save');
        $this->check('ajustes: un WhatsApp no válido no se guarda', count(WeeklySettings::forTeam($teamId)->partnerList()) === 3);
        $this->check('sin coordinador fijo: el panel común es de todos los socios (y del administrador), no del resto', WeeklyReports::isPartner($ana, $teamId)
            && WeeklyReports::canCoordinate($ana, $teamId) && WeeklyReports::canCoordinate($bruno, $teamId) && WeeklyReports::canCoordinate($owner, $teamId)
            && ! WeeklyReports::canCoordinate($dario, $teamId) && ! WeeklyReports::canCoordinate($eva, $teamId) && ! WeeklyReports::isPartner($eva, $teamId));
        $this->check('el recordatorio está en el programador de Laravel', collect(app(Schedule::class)->events())->contains(fn ($e) => $e->description === 'clarto-informe-semanal'));

        // ── Monday: reminder by e-mail and WhatsApp at the same time ──────────────────────────────────────────
        $week = '2026-12-07';
        $this->check('lunes 08:55: todavía no sale', WeeklyReports::runScheduled(CarbonImmutable::parse("{$week} 08:55", WeeklyReports::TZ)) === [] && $mails()->isEmpty());
        $this->travel("{$week} 09:05");
        $this->check('lunes 09:05: sale para la empresa', WeeklyReports::runScheduled() === [$teamId]);
        $reminders = $mails();
        $formPath = '/informe-semanal/mis-novedades?semana='.$week;
        $this->check('correo a cada socio (y a nadie más) con el enlace a su formulario de la semana', $reminders->count() === 3
            && $reminders->map($to)->sort()->values()->all() === collect([$ana, $bruno, $celia])->pluck('email')->sort()->values()->all()
            && $reminders->every(fn (Email $m) => str_contains((string) $m->getTextBody(), $formPath) && str_contains((string) $m->getTextBody(), '14:00')),
            json_encode($reminders->map(fn (Email $m) => [$to($m), $m->getSubject()])->all()));
        $this->check('asunto y texto en castellano, de tú', str_contains((string) $reminders[0]->getSubject(), 'Tus novedades de la semana del 07/12/2026')
            && str_contains((string) $reminders[0]->getTextBody(), 'Tienes hasta el lunes 7 de diciembre a las 14:00'), (string) $reminders[0]->getTextBody());
        $this->check('WhatsApp a la vez a los socios con número (WAHA), con el enlace', count($this->whatsapp) === 2
            && collect($this->whatsapp)->pluck('chatId')->sort()->values()->all() === ['34600000101@c.us', '34600000102@c.us']
            && collect($this->whatsapp)->every(fn ($m) => str_contains((string) $m['text'], $formPath) && $m['session'] === 'prueba-'.$tag), json_encode($this->whatsapp));
        $this->check('queda en Comunicaciones (origen informe-semanal), sin contacto de cliente',
            Communication::query()->where('team_id', $teamId)->where('source', WeeklyReports::SOURCE)->where('status', 'enviado')->whereNull('party_id')->count() === 5);
        $this->check('cada socio tiene su fila de la semana «Sin empezar» con el recordatorio anotado',
            WeeklyUpdate::query()->where('team_id', $teamId)->where('week', $week)->where('status', 'pendiente')->whereNotNull('reminded_at')->count() === 3);
        $this->travel("{$week} 09:10");
        $again = WeeklyReports::runScheduled();
        $this->travel('2026-12-08 09:10');
        $tuesday = WeeklyReports::runScheduled();
        $this->check('una sola vez por semana: ni a las 09:10 ni el martes vuelve a salir', $again === [] && $tuesday === [] && $mails()->count() === 3 && count($this->whatsapp) === 2);
        $s->refresh()->forceFill(['enabled' => false])->save();
        $this->travel('2026-12-14 09:30');
        $this->check('apagado: el lunes siguiente no sale nada', WeeklyReports::runScheduled() === [] && $mails()->count() === 3);
        $s->forceFill(['enabled' => true])->save();
        $this->travel("{$week} 10:00");

        // ── The partner's guided form ─────────────────────────────────────────────────────────────────────────
        $this->check('formulario: solo los socios', $this->as($dario, $team, fn () => ! WeeklyUpdateForm::canAccess()) && $this->as($ana, $team, fn () => WeeklyUpdateForm::canAccess()));
        $this->panel($ana, $team);
        $form = Livewire::withQueryParams(['semana' => $week])->test(WeeklyUpdateForm::class);
        $html = $form->html();
        $this->check('formulario: los seis pasos con su ayuda y su ejemplo, y la vista previa', collect(['Pendientes de la semana anterior', 'Trabajos previstos esta semana', 'En curso', 'Bloqueos o necesidades', 'Decisiones para el jueves', 'Datos clave', 'Vista previa',
            e(__('informe.paso.bloqueos.ayuda')), e(__('informe.paso.decisiones.ejemplo')), 'Guardar borrador', 'Enviar mis novedades'])->every(fn ($s) => str_contains($html, $s)));
        $this->check('formulario: los pasos son desplegables numerados (sin la barra de pasos que se desplaza de lado)', ! str_contains($html, 'fi-sc-wizard')
            && str_contains($html, '0. Pendientes de la semana anterior') && str_contains($html, '5. Datos clave') && substr_count($html, 'fi-collapsible') >= 6);
        $form->set('data.previstos', [['texto' => 'Firmada la reserva ficticia del piso de prueba']])
            ->set('data.en_curso', [['texto' => 'Tasación ficticia del local', 'fecha' => '2026-12-12']])
            ->call('saveDraft');
        $ana_u = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $ana->id])->first();
        $this->check('borrador guardado sin enviar', $ana_u?->status === 'borrador' && ($ana_u->content['previstos'][0]['texto'] ?? '') === 'Firmada la reserva ficticia del piso de prueba' && $ana_u->submitted_at === null);
        $form->set('data.bloqueos', [['que' => 'Nota simple ficticia', 'de_quien' => 'Bruno Ficticio'], ['que' => '', 'de_quien' => '']])
            ->set('data.decisiones', [['tema' => 'Precio de salida del ático ficticio', 'propuesta' => '289.000 € y revisar en 30 días']])
            ->set('data.datos', '3 captaciones ficticias');
        $preview = $form->html();
        $this->check('vista previa con lo escrito antes de enviar', str_contains($preview, 'Tasación ficticia del local (prevista: 12/12/2026)')
            && str_contains($preview, e('Nota simple ficticia → necesita: Bruno Ficticio')) && str_contains($preview, e('propuesta: 289.000 € y revisar en 30 días')));
        $form->call('submit');
        $ana_u->refresh();
        $this->check('enviado: estado, fecha y filas vacías descartadas', $ana_u->status === 'enviado' && $ana_u->submitted_at !== null && count($ana_u->content['bloqueos']) === 1
            && $ana_u->content['datos'] === '3 captaciones ficticias');
        $this->panel($bruno, $team);
        Livewire::withQueryParams(['semana' => $week])->test(WeeklyUpdateForm::class)->call('submit');
        $this->check('no se envía vacío', WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $bruno->id])->value('status') === 'pendiente');
        $this->travel("{$week} 15:30");
        Livewire::withQueryParams(['semana' => $week])->test(WeeklyUpdateForm::class)
            ->set('data.previstos', [['texto' => 'Renovado el contrato ficticio de alquiler']])->set('data.decisiones', [['tema' => 'Cambiar de proveedor de limpieza ficticio', 'propuesta' => '']])->call('submit');

        // ── Tuesday: coordination ─────────────────────────────────────────────────────────────────────────────
        $this->travel('2026-12-08 10:00');
        $this->check('panel común: cualquier socio entra; quien no es socio, no', $this->as($ana, $team, fn () => WeeklyReportPage::canAccess()) && $this->as($eva, $team, fn () => ! WeeklyReportPage::canAccess()));
        $this->panel($bruno, $team);   // this week Bruno prepares it
        $coord = Livewire::withQueryParams(['semana' => $week])->test(WeeklyReportPage::class);
        $html = $coord->html();
        $this->check('envíos: quién ha enviado y quién no (y fuera de plazo)', str_contains($html, 'Ana Ficticia') && str_contains($html, 'Celia Ficticia') && str_contains($html, 'Sin empezar')
            && str_contains($html, 'fuera de plazo') && substr_count($html, '>Enviado') + substr_count($html, 'Enviado <') >= 1);
        $this->check('envíos: cabecera en desplegables (vista, semana, «⋮») y acciones de fila en «Más acciones»; columnas secundarias ocultas', str_contains($html, '1. Envíos')
            && str_contains($html, 'Cambiar de semana') && str_contains($html, 'Descargar PDF') && substr_count($html, 'Más acciones') >= 3);
        $n = $mails()->count();
        $w = count($this->whatsapp);
        $celiaRow = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $celia->id])->firstOrFail();
        $coord->mountAction(TestAction::make('recordar')->table($celiaRow))->call('callMountedAction');
        $this->check('reenviar el recordatorio a una socia: correo (no tiene WhatsApp configurado)', $mails()->count() === $n + 1 && $to($mails()->last()) === $celia->email && count($this->whatsapp) === $w);
        $coord->mountAction(TestAction::make('recordar_todos')->table())->call('callMountedAction');
        $this->check('«a quien falta»: solo Celia, que no ha enviado', $mails()->count() === $n + 2 && $to($mails()->last()) === $celia->email);
        $n = $mails()->count();
        $coord->mountAction(TestAction::make('aclaracion')->table($ana_u))->set('mountedActions.0.data.point', 'bloqueos.0')
            ->set('mountedActions.0.data.question', '¿Para qué día necesitas la nota simple ficticia?')->call('callMountedAction');
        $ana_u->refresh();
        $last = $mails()->last();
        $this->check('aclaración sobre un punto concreto: guardada y enviada por correo y WhatsApp con el enlace',
            count((array) $ana_u->clarifications) === 1 && str_contains($ana_u->clarifications[0]['point'], 'Nota simple ficticia') && $mails()->count() === $n + 1 && $to($last) === $ana->email
            && str_contains((string) $last->getTextBody(), '¿Para qué día necesitas') && str_contains((string) $last->getTextBody(), $formPath)
            && str_contains((string) end($this->whatsapp)['text'], 'Bruno Ficticio te pide una aclaración'), json_encode($ana_u->clarifications));
        $this->panel($ana, $team);
        $form = Livewire::withQueryParams(['semana' => $week])->test(WeeklyUpdateForm::class);
        $this->check('la socia ve la pregunta encima del formulario', str_contains($form->html(), e('¿Para qué día necesitas la nota simple ficticia?')));
        $answers = (array) $form->get('data.aclaraciones');
        $answers[array_key_first($answers)]['answer'] = 'Para el miércoles 9, antes de la firma ficticia.';
        $form->set('data.aclaraciones', $answers)->call('submit');
        $ana_u->refresh();
        $this->check('respuesta guardada (con fecha) y la novedad sigue enviada', ($ana_u->clarifications[0]['answer'] ?? null) === 'Para el miércoles 9, antes de la firma ficticia.'
            && filled($ana_u->clarifications[0]['answered_at'] ?? null) && $ana_u->pendingClarifications() === 0 && $ana_u->status === 'enviado');

        // ── Thursday of the previous week: agreements ─────────────────────────────────────────────────────────
        $previous = '2026-11-30';
        $this->panel($celia, $team);   // any partner records the agreements
        $agreements = Livewire::withQueryParams(['semana' => $previous, 'vista' => 'acuerdos'])->test(WeeklyReportPage::class);
        $this->check('acuerdos: pantalla del jueves', str_contains($agreements->html(), 'Acuerdos de la reunión del jueves'));
        $agreements->set('data.acuerdos', [
            ['id' => null, 'what' => 'Pedir tres presupuestos ficticios de reforma', 'user_id' => $bruno->id, 'due_on' => '2026-12-05'],
            ['id' => null, 'what' => 'Actualizar la web ficticia', 'user_id' => $ana->id, 'due_on' => null],
            ['id' => null, 'what' => 'Acuerdo que se borrará', 'user_id' => null, 'due_on' => null],
        ])->call('save');
        $rows = WeeklyAgreement::query()->where('team_id', $teamId)->where('week', $previous)->orderBy('id')->get();
        $agreements = Livewire::withQueryParams(['semana' => $previous, 'vista' => 'acuerdos'])->test(WeeklyReportPage::class);
        $state = (array) $agreements->get('data.acuerdos');
        array_pop($state);
        $agreements->set('data.acuerdos', $state)->call('save');
        $this->check('acuerdos guardados (qué, quién, para cuándo) y uno borrado', $rows->count() === 3
            && WeeklyAgreement::query()->where('team_id', $teamId)->where('week', $previous)->pluck('what')->all() === ['Pedir tres presupuestos ficticios de reforma', 'Actualizar la web ficticia']
            && WeeklyAgreement::query()->where('team_id', $teamId)->where('week', $previous)->first()->due_on?->toDateString() === '2026-12-05');
        WeeklyAgreement::query()->create(['team_id' => $teamId, 'week' => '2026-11-23', 'what' => 'Acuerdo antiguo abierto ficticio', 'status' => 'en_curso']);
        WeeklyAgreement::query()->create(['team_id' => $teamId, 'week' => '2026-11-23', 'what' => 'Acuerdo antiguo cerrado ficticio', 'status' => 'hecho']);

        // ── Tuesday: the consolidated report ──────────────────────────────────────────────────────────────────
        $report = Livewire::withQueryParams(['semana' => $week, 'vista' => 'informe'])->test(WeeklyReportPage::class);
        $follow = (array) $report->get('data.seguimiento');
        $this->check('seguimiento: los acuerdos de la semana anterior y los antiguos abiertos (no los cerrados)', count($follow) === 3
            && collect($follow)->pluck('label')->contains(fn ($l) => str_contains($l, 'Acuerdo antiguo abierto')) && ! collect($follow)->pluck('label')->contains(fn ($l) => str_contains($l, 'cerrado')));
        $first = collect($follow)->search(fn ($row) => str_contains((string) $row['label'], 'Pedir tres presupuestos'));
        $follow[$first]['status'] = 'hecho';
        $this->aiSettings(false);   // no AI set up: «Generar informe con IA» makes it with the rules and says so
        $calls = count($this->ai);
        $this->notices();
        $report->set('data.seguimiento', $follow)->call('generateDraft');
        $summary = (string) $report->get('data.summary');
        $body = (string) $report->get('data.body');
        $notice = $this->notices();
        $this->check('estado de un acuerdo actualizado desde el seguimiento', WeeklyAgreement::query()->whereKey($follow[$first]['id'])->value('status') === 'hecho');
        $this->check('sin IA configurada: sale con reglas, sin llamar a nadie, y lo avisa', count($this->ai) === $calls
            && str_contains($notice, 'Informe generado sin IA') && str_contains($notice, 'No hay IA configurada'), $notice);
        $this->check('borrador: resumen con quién falta y los acuerdos', str_contains($summary, 'Han enviado sus novedades 2 de 3 socios') && str_contains($summary, 'Faltan: Celia Ficticia')
            && str_contains($summary, 'Acuerdos de la semana anterior: 1 de 3 hechos'), $summary);
        $this->check('apartado (a) con reglas: pendientes, dependencias (qué y de quién) y lo que se va a hacer, por socio', str_contains($summary, "## Pendientes\n- Comercial — Ana Ficticia: Tasación ficticia del local (prevista: 12/12/2026)")
            && str_contains($summary, '- Acuerdo del jueves: Actualizar la web ficticia — Ana Ficticia — Pendiente') && ! str_contains($summary, 'Pedir tres presupuestos')
            && str_contains($summary, "## Dependencias y bloqueos (qué y de quién)\n- Comercial — Ana Ficticia: Nota simple ficticia → necesita: Bruno Ficticio")
            && str_contains($summary, '## Lo que se va a hacer') && str_contains($summary, '- Alquileres — Bruno Ficticio: Renovado el contrato ficticio de alquiler')
            && str_contains($summary, '- Comercial — Ana Ficticia: Firmada la reserva ficticia del piso de prueba'), $summary);
        $this->check('apartado (b) con reglas: un apartado por socio con su contenido y la aclaración', str_contains($body, '## Comercial — Ana Ficticia') && str_contains($body, '## Alquileres — Bruno Ficticio')
            && str_contains($body, 'Firmada la reserva ficticia') && str_contains($body, 'Aclaración sobre «Bloqueos o necesidades: Nota simple ficticia»: Para el miércoles 9')
            && str_contains($body, 'Celia Ficticia: sin novedades enviadas'), $body);
        $this->check('borrador: decisiones para el jueves con propuesta', str_contains($body, 'DECISIONES PARA EL JUEVES') && str_contains($body, '2. Precio de salida del ático ficticio (Comercial) — propuesta: 289.000 €')
            && str_contains($body, '1. Cambiar de proveedor de limpieza ficticio (Alquileres)'), $body);
        $this->check('borrador: seguimiento de acuerdos (qué, quién, estado)', str_contains($body, 'SEGUIMIENTO DE LOS ACUERDOS DE LA SEMANA ANTERIOR')
            && str_contains($body, 'Pedir tres presupuestos ficticios de reforma — Bruno Ficticio — para el 05/12/2026 — Hecho')
            && str_contains($body, 'Actualizar la web ficticia — Ana Ficticia — Pendiente') && str_contains($body, 'Acuerdo antiguo abierto ficticio — — — En curso'), $body);
        $this->aiReport($report, $teamId, $week, $ana);
        $report->set('data.summary', 'Semana ficticia tranquila: dos áreas al día y una decisión de precio.')->set('data.body', $body."\n\nNota añadida a mano por quien prepara el informe.")->call('save');
        $saved = WeeklyReport::query()->where(['team_id' => $teamId, 'week' => $week])->first();
        $this->check('informe editable y guardado', $saved?->summary === 'Semana ficticia tranquila: dos áreas al día y una decisión de precio.' && str_contains((string) $saved->body, 'Nota añadida a mano'));
        $pdf = $this->pdfText(WeeklyReports::pdf($saved));
        $this->check('exportar a PDF, con los dos apartados', str_contains($pdf, '(Semana ficticia tranquila') && str_contains($pdf, '(Comercial') && str_contains($pdf, '(INFORME SEMANAL DE SOCIOS)')
            && str_contains($pdf, '(1. Resumen: pendientes') && str_contains($pdf, '(2. Desarrollo de cada punto)'), $pdf);

        $n = $mails()->count();
        $w = count($this->whatsapp);
        $report->call('sendToPartners');
        $sent = $mails()->slice($n)->values();
        $this->check('enviado por correo a los socios (sin coordinador fijo, nadie más), con el informe en el texto', $sent->count() === 3
            && $sent->map($to)->sort()->values()->all() === collect([$ana, $bruno, $celia])->pluck('email')->sort()->values()->all()
            && $sent->every(fn (Email $m) => $m->getSubject() === 'Informe semanal de socios · semana del 07/12/2026' && str_contains((string) $m->getTextBody(), "1. RESUMEN: PENDIENTES, DEPENDENCIAS Y LO QUE SE VA A HACER\nSemana ficticia tranquila")
                && str_contains((string) $m->getTextBody(), "2. DESARROLLO DE CADA PUNTO\n## Alquileres — Bruno Ficticio")),
            json_encode($sent->map(fn (Email $m) => [$to($m), $m->getSubject()])->all()));
        $this->check('aviso por WhatsApp a los socios con número', count($this->whatsapp) === $w + 2 && str_contains((string) end($this->whatsapp)['text'], 'Ya tienes en tu correo el informe'));
        $this->check('informe marcado como enviado', WeeklyReport::query()->whereKey($saved->id)->value('status') === 'enviado');
        $this->check('un informe vacío no se envía', $this->throws(fn () => WeeklyReports::sendReport(new WeeklyReport(['team_id' => $teamId, 'week' => '2026-12-14']), $bruno)));

        // ── Thursday: this week's agreements reach next week's report by themselves ───────────────────────────
        WeeklyAgreement::query()->create(['team_id' => $teamId, 'week' => $week, 'what' => 'Bajar el precio del ático ficticio a 279.000 €', 'user_id' => $ana->id, 'due_on' => '2026-12-11']);
        $next = WeeklyReports::draft($teamId, '2026-12-14');
        $this->check('los acuerdos del jueves aparecen solos en el informe de la semana siguiente', str_contains($next['body'], 'Bajar el precio del ático ficticio a 279.000 € — Ana Ficticia — para el 11/12/2026 — Pendiente')
            && ! str_contains($next['body'], 'Pedir tres presupuestos'), $next['body']);

        // ── Channels failing on their own ─────────────────────────────────────────────────────────────────────
        $n = $mails()->count();
        $this->whatsappModule(false);
        $r = WeeklyReports::remind($teamId, '2026-12-14', [$ana->id], $bruno);
        $this->check('módulo WhatsApp desactivado: sale el correo y se dice por qué no el WhatsApp', $mails()->count() === $n + 1 && ($r[$ana->id]['email'] ?? '') === 'enviado'
            && str_contains($r[$ana->id]['whatsapp'] ?? '', 'desactivado'), json_encode($r));
        $this->whatsappModule(true);
        WhatsAppLine::query()->where('team_id', $teamId)->update(['status' => 'STOPPED']);
        $this->wahaStatus = 'STOPPED';
        $r = WeeklyReports::remind($teamId, '2026-12-14', [$ana->id], $bruno);
        $this->check('línea de WhatsApp desconectada: el correo sale igual y se avisa', ($r[$ana->id]['email'] ?? '') === 'enviado' && str_contains($r[$ana->id]['whatsapp'] ?? '', 'no ha salido'), json_encode($r));
        $this->wahaStatus = 'WORKING';
        WhatsAppLine::query()->where('team_id', $teamId)->update(['status' => WhatsAppLine::WORKING]);

        // ── A partner answers on WhatsApp: internal, never the resolution queue, never GoHighLevel ────────────
        config(['whatsapp.webhook_hmac_key' => 'hmac-prueba', 'whatsapp.connector_key' => 'conector-prueba']);
        $session = (string) WhatsAppLine::query()->where('team_id', $teamId)->value('session');
        config(['ghl.token' => 'token-prueba']);   // GHL «configured»: any call to it would show up as a stray request below
        $sent = $this->partnerWhatsApp($session, '34600000102@c.us', 'Bruno ficticio: os cuento las mejoras por aquí');
        config(['ghl.token' => null]);
        $msg = Communication::query()->where('team_id', $teamId)->where('provider_id', $sent['payload']['id'])->first();
        $own = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => WeeklyReports::week()->toDateString(), 'user_id' => $bruno->id])->first();
        $this->check('WhatsApp de un socio: se guarda como «informe-semanal», recibido, sin contacto', $msg !== null
            && $msg->source === WeeklyReports::SOURCE && $msg->status === 'recibido' && $msg->party_id === null && $msg->candidates === null
            && $msg->phone === '+34600000102', json_encode($msg?->only(['source', 'status', 'party_id', 'candidates', 'phone'])));
        $this->check('WhatsApp de un socio: queda en sus novedades de la semana y el panel común lo enseña', $own !== null && $msg?->related_type === $own->getMorphClass()
            && $msg->related_id === (string) $own->getKey() && $own->whatsappMessages()->pluck('body')->all() === ['Bruno ficticio: os cuento las mejoras por aquí']);
        $stranger = $this->partnerWhatsApp($session, '34699000777@c.us', 'Hola, ¿tenéis pisos?');
        $this->check('WhatsApp de un socio con GHL configurado: no se llama a GoHighLevel', collect(Http::recorded())->reject(fn (array $p) => str_starts_with($p[0]->url(), 'http://waha.prueba:3000/') || str_starts_with($p[0]->url(), 'https://openrouter.ai/'))->isEmpty());
        $this->check('WhatsApp de quien no es socio: se guarda como recibido, sin contacto ni fuente del informe', Communication::query()->where('provider_id', $stranger['payload']['id'])
            ->where('status', 'recibido')->whereNull('party_id')->where('source', '!=', WeeklyReports::SOURCE)->exists());
        Team::query()->whereKey($teamId)->update(['created_at' => '1970-01-02 00:00:00']);   // the connector asks about the oldest company
        $excluded = fn (string $phone): mixed => json_decode((string) app(HttpKernel::class)->handle(Request::create('/api/v1/conector/excluido', 'POST', ['telefono' => $phone], [], [],
            ['HTTP_X_CONECTOR_CLAVE' => 'conector-prueba', 'HTTP_ACCEPT' => 'application/json']))->getContent(), true)['excluido'] ?? null;
        $this->check('conector GHL: los socios están excluidos (en cualquier formato) y los demás no', Team::query()->oldest()->value('id') == $teamId
            && $excluded('600 000 101') === true && $excluded('+34600000102') === true && $excluded('+34699000777') === false);

        // ── Screens over HTTP and isolation between companies ─────────────────────────────────────────────────
        $other = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => 'Otra Ficticia '.$tag, 'personal_team' => false]));
        $this->check('otra empresa: allí no es socia', ! WeeklyReports::isPartner($ana, $other->id) && WeeklyUpdate::query()->where('team_id', $other->id)->doesntExist());
        $path = fn (string $url): string => (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->check('pantallas: la socia abre su formulario y el panel común, pero no los ajustes', $this->get($path(WeeklyUpdateForm::getUrl(['semana' => $week], panel: 'admin', tenant: $team)), $ana) === 200
            && $this->get($path(WeeklyReportPage::getUrl(['semana' => $week], panel: 'admin', tenant: $team)), $ana) === 200
            && $this->get($path(WeeklyReportSettingsPage::getUrl(panel: 'admin', tenant: $team)), $ana) === 403);
        $this->check('pantallas: quien no es socio no abre el panel común', $this->get($path(WeeklyReportPage::getUrl(['semana' => $week], panel: 'admin', tenant: $team)), $eva) === 403);
        WeeklySettings::forTeam($teamId)->forceFill(['coordinator_id' => $dario->id])->save();
        $this->check('coordinador opcional: si se elige a alguien que no es socio, entra al panel', WeeklyReports::canCoordinate($dario, $teamId)
            && $this->get($path(WeeklyReportPage::getUrl(['semana' => $week], panel: 'admin', tenant: $team)), $dario) === 200);
        $this->check('pantallas: quien no es socio no abre el formulario', $this->get($path(WeeklyUpdateForm::getUrl(['semana' => $week], panel: 'admin', tenant: $team)), $eva) === 403);
        $this->check('pantallas: el administrador abre los ajustes', $this->get($path(WeeklyReportSettingsPage::getUrl(panel: 'admin', tenant: $team)), $owner) === 200);

        $this->agent($team, $owner, $ana, $bruno, $session);
        $this->pdfDownloads($team, $ana, $week);
    }

    /** Phase 1: the partners fill the five steps by WhatsApp, with and without the (fake) free AI. */
    private function agent(Team $team, User $owner, User $ana, User $bruno, string $session): void
    {
        $teamId = (int) $team->id;
        $week = '2026-12-21';
        $this->travel("{$week} 10:00");
        // A partner writes; the queued job is run here by hand (inside the test transaction, afterCommit never fires).
        $write = function (string $from, string $body) use ($session, $teamId): ?Communication {
            $event = $this->partnerWhatsApp($session, $from.'@c.us', $body);
            $c = Communication::query()->where('team_id', $teamId)->where('provider_id', $event['payload']['id'])->first();
            if ($c !== null && filled($c->related_id)) {
                WeeklyChat::process((int) $c->related_id, (int) $c->getKey());
            }

            return $c;
        };
        $to = fn (string $phone, int $since): array => array_values(array_map(fn ($m) => (string) $m['text'],
            array_filter(array_slice($this->whatsapp, $since), fn ($m) => ($m['chatId'] ?? '') === $phone.'@c.us')));
        $talk = function (string $from, string $body) use ($write, $to): string {
            $n = count($this->whatsapp);
            $write($from, $body);

            return implode("\n", $to($from, $n));
        };
        $update = fn (User $u): ?WeeklyUpdate => WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $u->id])->first();

        // ── Off by default ───────────────────────────────────────────────────────────────────────────────────
        $s = WeeklySettings::forTeam($teamId);
        $n = count($this->whatsapp);
        $first = $write('34600000101', 'Hola');
        $this->check('agente: apagado por defecto (agente e IA) y no contesta a nadie', ! $s->whatsapp_agent && ! $s->whatsapp_ai && $first !== null
            && ! WeeklyChat::handles($first) && count($this->whatsapp) === $n);

        $this->panel($owner, $team);
        Livewire::test(WeeklyReportSettingsPage::class)->set('data.whatsapp_agent', true)->call('save');
        $s = WeeklySettings::forTeam($teamId);
        $this->check('agente: el administrador lo enciende en Ajustes; la IA sigue apagada', $s->whatsapp_agent && ! $s->whatsapp_ai && count($s->partnerList()) === 3);
        $n = count($this->whatsapp);
        WeeklyReports::remind($teamId, $week, [$ana->id], $bruno);
        $this->check('agente: el recordatorio invita a contestar por WhatsApp', str_contains(implode('', $to('34600000101', $n)), 'Contesta «sí» y te lo pregunto paso a paso'), implode(' | ', $to('34600000101', $n)));

        // ── Without AI: rules, questions for what is missing, summary, «sí» ─────────────────────────────────────
        $r = $talk('34600000101', 'sí');
        $this->check('sin IA: empieza con la pregunta 0 (pendientes de la semana anterior) y sin aviso de IA', str_contains($r, '0/5 · ¿Qué te quedó pendiente de la semana anterior')
            && ! str_contains($r, 'IA externo'), $r);
        $previous = WeeklyReports::previousPending($teamId, $ana->id, $week);
        $this->check('pendientes: lo que había son sus tareas en curso del último envío y sus acuerdos abiertos', $previous === ['Tasación ficticia del local', 'Actualizar la web ficticia', 'Bajar el precio del ático ficticio a 279.000 €'], json_encode($previous, JSON_UNESCAPED_UNICODE));
        $this->check('pendientes: cotejo por palabras', WeeklyChat::matchesAny('La tasación del local ya está hecha', $previous)
            && WeeklyChat::matchesAny('bajar precio del ático: hecho', $previous) && ! WeeklyChat::matchesAny('Revisar la web con el informático', $previous)
            && WeeklyChat::matchesAny('arras de ruzafa sigue', ['Contrato de arras de Ruzafa']) && ! WeeklyChat::matchesAny('Contrato nuevo de alquiler', ['Contrato de arras de Ruzafa']));
        $r = $talk('34600000101', "La tasación del local ya está hecha\nRevisar la web con el informático");
        $this->check('pendientes: apunta y pasa a los trabajos previstos', str_contains($r, 'Apuntado') && str_contains($r, '1/5 · ¿Qué trabajos tienes previstos para esta semana?'), $r);
        $r = $talk('34600000101', "Visita con los clientes de la calle Mayor\nFirmada la exclusiva de Ruzafa");
        $this->check('sin IA: apunta y pasa al paso 2', str_contains($r, 'Apuntado') && str_contains($r, '2/5'), $r);
        $talk('34600000101', 'Tasación de Benimaclet para el viernes; Contrato de arras de Ruzafa');
        $u = $update($ana);
        $this->check('sin IA: cada respuesta queda como borrador del formulario, con la fecha entendida', $u?->status === 'borrador'
            && ($u->content['en_curso'][0] ?? null) === ['texto' => 'Tasación de Benimaclet', 'fecha' => '2026-12-25'], json_encode($u?->content));
        $talk('34600000101', 'nada');
        $talk('34600000101', 'Subir la comisión mínima, propongo un 3 %');
        $r = $talk('34600000101', 'Seis captaciones este mes');
        $this->check('pendientes: lo que no cuadra con nada de lo que tenía se repregunta como algo nuevo', str_contains($r, '«Revisar la web con el informático» no estaba entre tus pendientes')
            && ! str_contains($r, 'La tasación del local'), $r);
        $this->check('pendientes: una respuesta que no entiende se repregunta', str_contains($talk('34600000101', 'pues no sé'), 'Contesta «esta semana», «en curso» o «no»'));
        $r = $talk('34600000101', 'esta semana');
        $this->check('sin IA: al acabar pregunta lo que falta (la fecha que no dijo)', str_contains($r, '¿Para cuándo «Contrato de arras de Ruzafa»?'), $r);
        $r = $talk('34600000101', 'pues no sé, cuando pueda');
        $this->check('sin IA: una fecha que no entiende se repregunta', str_contains($r, 'No entiendo esa fecha'), $r);
        $r = $talk('34600000101', '12/01');
        $this->check('sin IA: resumen con el mismo texto del panel y las opciones', str_contains($r, 'Así queda:') && str_contains($r, 'Contrato de arras de Ruzafa (prevista: 12/01/2027)')
            && str_contains($r, 'Subir la comisión mínima · propuesta: un 3 %') && str_contains($r, '«sí» para enviar'), $r);
        $r = $talk('34600000101', 'Sí');
        $u = $update($ana);
        $this->check('sin IA: con su «sí» se guarda como enviado', $u?->status === 'enviado' && $u->submitted_at !== null && str_contains($r, 'Enviado a las 10:00')
            && $u->content === ['pendientes' => [['texto' => 'La tasación del local ya está hecha']],
                'previstos' => [['texto' => 'Visita con los clientes de la calle Mayor'], ['texto' => 'Firmada la exclusiva de Ruzafa'], ['texto' => 'Revisar la web con el informático']], 'hecho' => [],
                'en_curso' => [['texto' => 'Tasación de Benimaclet', 'fecha' => '2026-12-25'], ['texto' => 'Contrato de arras de Ruzafa', 'fecha' => '2027-01-12']],
                'bloqueos' => [], 'decisiones' => [['tema' => 'Subir la comisión mínima', 'propuesta' => 'un 3 %']], 'datos' => 'Seis captaciones este mes'], $r.' '.json_encode($u?->content));
        $out = Communication::query()->where('team_id', $teamId)->where('phone', '+34600000101')->where('direction', Communication::OUT)
            ->where('idempotency_key', 'like', 'informe-agente:%')->get();
        $this->check('sin IA: cada respuesta queda en Comunicaciones (origen informe-semanal, en sus novedades)', $out->count() >= 10
            && $out->every(fn ($c) => $c->source === WeeklyReports::SOURCE && $c->related_id === (string) $u->getKey() && $c->party_id === null));
        $n = count($this->whatsapp);
        WeeklyChat::process((int) $u->getKey(), (int) $first->getKey());
        $this->check('agente: repetir el trabajo de la cola no reenvía nada', count($this->whatsapp) === $n);
        $r = $talk('34600000101', 'hola otra vez');
        $this->check('agente: ya enviado, lo dice y ofrece corregir', str_contains($r, 'Ya enviaste tus novedades') && str_contains($r, '«cambiar»'), $r);

        // ── With the free AI ──────────────────────────────────────────────────────────────────────────────────
        Livewire::test(WeeklyReportSettingsPage::class)->set('data.whatsapp_agent', true)->set('data.whatsapp_ai', true)->call('save');
        AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => 'sk-or-prueba-ficticia', 'opencode_api_key' => null, 'opencode_model' => null, 'writing_model' => 'prueba/modelo-ficticio:free',
            'paid_fallback_model' => 'prueba/modelo-de-pago', 'paid_fallback_authorized' => true])->save();
        $this->check('con IA: se enciende aparte', WeeklySettings::forTeam($teamId)->whatsapp_ai);
        $r = $talk('34600000102', 'vale');
        $this->check('con IA: avisa de que usa un servicio externo y de «sin ia»', str_contains($r, 'IA externo gratuito') && str_contains($r, '«sin ia»') && str_contains($r, '0/5'), $r);
        $talk('34600000102', 'nada');
        $talk('34600000102', 'visité con los de calle mayor y firmamos la exclusiva de ruzafa');
        $talk('34600000102', 'la tasacion de benimaclet para el viernes y las arras de ruzafa');
        $talk('34600000102', 'nada');
        $talk('34600000102', 'subir la comision minima, yo diria un 3');
        $this->aiReply = "```json\n".json_encode(['previstos' => [['texto' => 'Visita con los clientes de la calle Mayor'], ['texto' => 'Firmada la exclusiva de Ruzafa']],
            'en_curso' => [['texto' => 'Tasación de Benimaclet', 'fecha' => '2026-12-25'], ['texto' => 'Contrato de arras de Ruzafa', 'fecha' => null]],
            'bloqueos' => [], 'decisiones' => [['tema' => 'Subir la comisión mínima', 'propuesta' => '3 %']], 'datos' => null], JSON_UNESCAPED_UNICODE)."\n```";
        $calls = count($this->ai);
        $r = $talk('34600000102', 'nada');
        $req = $this->ai[$calls] ?? [];
        $prompt = json_encode($req['messages'] ?? [], JSON_UNESCAPED_UNICODE);
        $this->check('con IA: una sola petición, al modelo gratuito, con el texto del socio y sin su nombre', count($this->ai) === $calls + 1
            && ($req['model'] ?? '') === 'prueba/modelo-ficticio:free' && str_contains($prompt, 'visité con los de calle mayor') && ! str_contains($prompt, 'Bruno'), $prompt);
        $this->check('con IA: «lo ordeno» y pregunta lo que falta en lo que propone la IA', str_contains($r, 'Dame un momento') && str_contains($r, '¿Para cuándo «Contrato de arras de Ruzafa»?'), $r);
        $r = $talk('34600000102', 'sin fecha');
        $this->check('con IA: resumen con la redacción mejorada y la opción «original»', str_contains($r, 'redacción mejorada') && str_contains($r, 'Visita con los clientes de la calle Mayor')
            && str_contains($r, 'propuesta: 3 %') && str_contains($r, '«original»'), $r);
        $this->check('con IA: nada se guarda como enviado sin el «sí»', $update($bruno)?->status === 'borrador');
        $r = $talk('34600000102', 'original');
        $this->check('con IA: «original» vuelve al texto del socio', str_contains($r, 'Así queda:') && str_contains($r, 'visité con los de calle mayor y firmamos la exclusiva de ruzafa'), $r);
        $this->aiReply = 429;
        $calls = count($this->ai);
        $talk('34600000102', 'cambiar 4');
        $r = $talk('34600000102', 'subir la comisión mínima, propongo un 3 %');
        $this->check('IA sin cuota: un solo intento, nunca el modelo de pago, y sigue sin IA', count($this->ai) === $calls + 1 && ($this->ai[$calls]['model'] ?? '') === 'prueba/modelo-ficticio:free'
            && str_contains($r, 'tal cual lo escribiste') && str_contains($r, 'propuesta: un 3 %'), $r.' '.json_encode(array_column(array_slice($this->ai, $calls), 'model')));
        $this->aiReply = '{"hecho": "esto no es una lista"}';
        $talk('34600000102', 'cambiar 5');
        $r = $talk('34600000102', 'nada');
        $this->check('IA con respuesta no válida: se descarta y sigue sin IA', str_contains($r, 'tal cual lo escribiste'), $r);
        $r = $talk('34600000102', 'enviar');
        $this->check('con IA: «enviar» guarda como enviado', $update($bruno)?->status === 'enviado' && str_contains($r, 'Enviado'), $r);

        $raw = ['previstos' => 'una cosa', 'en_curso' => 'algo para el viernes', 'bloqueos' => '', 'decisiones' => '', 'datos' => ''];
        $monday = CarbonImmutable::parse($week);
        $this->check('validar IA: no acepta puntos de más, fechas pasadas, datos inventados ni JSON roto',
            WeeklyChat::validAi('{"previstos":[{"texto":"Una cosa"},{"texto":"Otra inventada"}]}', $raw, $monday) === null
            && WeeklyChat::validAi('{"en_curso":[{"texto":"Algo","fecha":"2026-11-02"}]}', $raw, $monday) === null
            && WeeklyChat::validAi('{"previstos":[{"texto":"Una cosa"}],"datos":"Diez ventas"}', $raw, $monday) === null
            && WeeklyChat::validAi('no sé', $raw, $monday) === null
            && WeeklyChat::validAi('{"previstos":[{"texto":"Una cosa"}],"en_curso":[{"texto":"Algo","fecha":"2026-12-25"}]}', $raw, $monday) !== null);
        $d = fn (string $t): ?string => WeeklyChat::findDate($t, CarbonImmutable::parse('2026-12-23'), $monday)[0];
        $this->check('fechas en español', $d('para el 12/12') === '2027-12-12' && $d('el 28-12') === '2026-12-28' && $d('3 de enero') === '2027-01-03'
            && $d('el viernes') === '2026-12-25' && $d('el lunes que viene') === '2026-12-28' && $d('mañana') === '2026-12-24' && $d('fin de mes') === '2026-12-31'
            && $d('el 31/02') === null && $d('sin fecha') === null && WeeklyChat::findDate('Tasación para el viernes', CarbonImmutable::parse('2026-12-23'), $monday)[1] === 'Tasación');

        // ── «Probar solo con»: only Bruno ─────────────────────────────────────────────────────────────────────
        Livewire::test(WeeklyReportSettingsPage::class)->set('data.whatsapp_agent', true)->set('data.whatsapp_ai', true)->set('data.whatsapp_only', [$bruno->id])->call('save');
        $s = WeeklySettings::forTeam($teamId);
        $this->check('probar solo con: se guarda y solo vale para ese socio', $s->whatsapp_only === [$bruno->id] && $s->whatsapp_ai
            && $s->usesAgent($bruno->id) && ! $s->usesAgent($ana->id), json_encode($s->whatsapp_only));
        $n = count($this->whatsapp);
        WeeklyReports::remind($teamId, '2026-12-28', [$ana->id, $bruno->id], $owner);
        $this->check('probar solo con: el aviso invita a contestar por WhatsApp solo a ese socio', str_contains(implode('', $to('34600000101', $n)), 'Tu formulario:')
            && ! str_contains(implode('', $to('34600000101', $n)), 'Contesta «sí»') && str_contains(implode('', $to('34600000102', $n)), 'Contesta «sí»'));
        $calls = count($this->ai);
        $hola = $write('34600000101', 'hola');
        $this->check('probar solo con: a los demás no se les contesta ni se usa la IA', $hola !== null && ! WeeklyChat::handles($hola)
            && $to('34600000101', $n + 2) === [] && count($this->ai) === $calls);
        $this->check('probar solo con: al socio elegido sí', str_contains($talk('34600000102', 'ayuda'), 'Palabras útiles'));
        Livewire::test(WeeklyReportSettingsPage::class)->set('data.whatsapp_agent', true)->set('data.whatsapp_only', [])->call('save');
        $this->check('probar solo con vacío: vuelve a valer para todos', WeeklySettings::forTeam($teamId)->whatsapp_only === []
            && str_contains($talk('34600000101', 'hola'), 'Ya enviaste'));

        // ── Phase 3: Tuesday clarifications by WhatsApp ───────────────────────────────────────────────────────
        $n = count($this->whatsapp);
        WeeklyReports::askClarification($update($ana), 'general', '¿Para cuándo la firma ficticia de Ruzafa?', $bruno);
        WeeklyReports::askClarification($update($ana), 'general', '¿Quién lleva la tasación ficticia?', $bruno);
        $this->check('aclaraciones: con el agente, el WhatsApp pide contestar ahí mismo', str_contains(implode('', $to('34600000101', $n)), 'Contesta a este WhatsApp con tu respuesta'));
        $r = $talk('34600000101', 'La firma es el 12/01');
        $this->check('aclaraciones: la respuesta por WhatsApp se guarda y avisa de la siguiente', str_contains($r, 'Apuntada tu respuesta') && str_contains($r, '¿Quién lleva la tasación ficticia?')
            && ($update($ana)->clarifications[0]['answer'] ?? null) === 'La firma es el 12/01' && $update($ana)->pendingClarifications() === 1, $r);
        $talk('34600000101', 'La lleva Bruno');
        $this->check('aclaraciones: contestadas todas, vuelve a lo de siempre', $update($ana)->pendingClarifications() === 0
            && ($update($ana)->clarifications[1]['answer'] ?? null) === 'La lleva Bruno' && str_contains($talk('34600000101', 'hola'), 'Ya enviaste'));

        // ── «informe» and «mis acuerdos» ──────────────────────────────────────────────────────────────────────
        $r = $talk('34600000101', 'informe');
        $this->check('«informe»: sin enviar todavía, dice quién falta y pasa el último enviado', str_contains($r, 'aún no se ha enviado') && str_contains($r, '2 de 3')
            && str_contains($r, 'Faltan: Celia Ficticia') && str_contains($r, 'Informe de socios de la semana del 07/12/2026') && str_contains($r, '/admin/'), $r);
        WeeklyReport::query()->create(['team_id' => $teamId, 'week' => $week, 'summary' => 'Resumen ficticio de la semana del 21.', 'body' => 'Cuerpo ficticio.', 'status' => 'enviado', 'sent_at' => now()]);
        $r = $talk('34600000101', 'Informe');
        $this->check('«informe»: ya enviado, manda su resumen y el enlace', str_contains($r, 'semana del 21/12/2026') && str_contains($r, 'Resumen ficticio de la semana del 21.')
            && ! str_contains($r, 'aún no'), $r);
        $open = WeeklyAgreement::query()->where(['team_id' => $teamId, 'user_id' => $ana->id])->where('status', '!=', 'hecho')->pluck('what');
        $r = $talk('34600000101', 'mis acuerdos');
        $this->check('«mis acuerdos»: sus acuerdos abiertos', $open->isEmpty() ? str_contains($r, 'No tienes acuerdos abiertos') : $open->every(fn ($w) => str_contains($r, $w)), $r);

        // ── Thursday agreements by WhatsApp ───────────────────────────────────────────────────────────────────
        $r = $talk('34600000101', 'acuerdo: Revisar las comisiones ficticias, Bruno, 15/01');
        $this->check('«acuerdo:»: entiende qué, quién y cuándo y pide confirmación', str_contains($r, 'Revisar las comisiones ficticias — Bruno Ficticio — para el 15/01/2027')
            && str_contains($r, '¿Lo apunto?'), $r);
        $r = $talk('34600000101', 'sí');
        $made = WeeklyAgreement::query()->where(['team_id' => $teamId, 'what' => 'Revisar las comisiones ficticias'])->first();
        $this->check('«acuerdo:»: con el «sí» queda apuntado, en la semana y sin tocar sus novedades', $made?->user_id === $bruno->id && $made->due_on?->toDateString() === '2027-01-15'
            && $made->week === $week && $made->status === 'pendiente' && str_contains($r, 'Apuntado') && $update($ana)->status === 'enviado', $r);
        $r = $talk('34600000101', 'acuerdo: Llamar al notario ficticio');
        $this->check('«acuerdo:»: si falta quién, da la lista numerada', str_contains($r, '¿Quién se encarga de «Llamar al notario ficticio»?') && str_contains($r, '3. Celia Ficticia'), $r);
        $this->check('«acuerdo:»: un nombre que no conoce se repregunta', str_contains($talk('34600000101', 'Fulano'), 'No encuentro a esa persona'));
        $this->check('«acuerdo:»: por número, y luego la fecha', str_contains($talk('34600000101', '3'), '¿Para cuándo?'));
        $r = $talk('34600000101', 'sin fecha');
        $this->check('«acuerdo:»: confirma sin fecha', str_contains($r, 'Llamar al notario ficticio — Celia Ficticia — sin fecha'), $r);
        $this->check('«acuerdo:»: «cancelar» no apunta nada', str_contains($talk('34600000101', 'cancelar'), 'no lo apunto')
            && WeeklyAgreement::query()->where('what', 'Llamar al notario ficticio')->doesntExist());
        $this->check('«mis acuerdos»: el acuerdo apuntado le sale a quien se encarga', str_contains($talk('34600000102', 'mis acuerdos'), 'Revisar las comisiones ficticias (para el 15/01/2027) · Pendiente'));

        // ── Two hours before the deadline ─────────────────────────────────────────────────────────────────────
        $this->check('aviso del plazo: está en el programador', collect(app(Schedule::class)->events())->contains(fn ($e) => $e->description === 'clarto-informe-semanal-plazo'));
        WeeklySettings::forTeam($teamId)->forceFill(['enabled' => true])->save();
        WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => '2026-12-28', 'user_id' => $bruno->id])->update(['chat' => json_encode(['state' => 'parado'])]);
        $this->travel('2026-12-28 11:30');
        $before = WeeklyChat::remindBeforeDeadline();
        $this->travel('2026-12-28 12:30');
        $n = count($this->whatsapp);
        $now = WeeklyChat::remindBeforeDeadline();
        $again = WeeklyChat::remindBeforeDeadline();
        $this->travel('2026-12-28 14:30');
        $late = WeeklyChat::remindBeforeDeadline();
        $this->check('aviso del plazo: 2 h antes, una vez, solo a quien falta y no a quien dijo «parar»', $before === 0 && $now === 1 && $again === 0 && $late === 0
            && str_contains(implode('', $to('34600000101', $n)), 'Te quedan menos de 2 horas') && $to('34600000102', $n) === [], json_encode([$before, $now, $again, $late]));
        $this->travel("{$week} 10:00");

        // ── «parar», strangers, module off ────────────────────────────────────────────────────────────────────
        $talk('34600000102', 'cambiar');
        $r = $talk('34600000102', 'parar');
        $this->check('«parar»: lo deja y da el formulario', str_contains($r, 'Vale, lo dejo') && str_contains($r, 'mis-novedades'), $r);
        $this->check('«parar»: después no contesta', $talk('34600000102', 'hola') === '');
        $this->check('«empezar»: vuelve a la primera pregunta', str_contains($talk('34600000102', 'empezar'), '0/5'));
        $n = count($this->whatsapp);
        $write('34699000888', 'sí');
        $this->check('agente: a quien no es socio no le contesta', count($this->whatsapp) === $n);
        $this->whatsappModule(false);
        $off = $write('34600000101', 'hola');
        $this->check('agente: con el módulo WhatsApp desactivado no actúa', $off !== null && ! WeeklyChat::handles($off) && count($this->whatsapp) === $n);
        $this->whatsappModule(true);

        // ── Updates from before «Trabajos previstos»: «Hecho esta semana» is kept and still shown ─────────────────
        $old = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => '2026-12-07', 'user_id' => $ana->id])->firstOrFail();
        $old->forceFill(['content' => ['hecho' => [['texto' => 'Algo hecho antes del cambio']]] + (array) $old->content])->save();
        $this->panel($ana, $team);
        Livewire::withQueryParams(['semana' => '2026-12-07'])->test(WeeklyUpdateForm::class)->call('saveDraft');
        $kept = (array) $old->fresh()->content;
        $this->check('informes antiguos: el formulario no borra lo «hecho» y se sigue viendo; en los nuevos no sale', ($kept['hecho'] ?? null) === [['texto' => 'Algo hecho antes del cambio']]
            && str_contains(WeeklyUpdate::text($kept), "Hecho esta semana:\n- Algo hecho antes del cambio")
            && ! str_contains(WeeklyUpdate::text(['previstos' => [['texto' => 'Algo previsto']]]), 'Hecho esta semana'), json_encode($kept, JSON_UNESCAPED_UNICODE));

        $this->languages($team, $owner, $ana, $session, $write, $talk, $to);
    }

    /**
     * A partner in Turkish (chosen in the settings) and one in English (their profile's): notices, e-mails and the
     * conversation in their language; the common report in Spanish, translated by the (fake) free AI.
     */
    private function languages(Team $team, User $owner, User $ana, string $session, \Closure $write, \Closure $talk, \Closure $to): void
    {
        $teamId = (int) $team->id;
        $week = '2026-12-21';
        $keys = function (string $lang): array {
            $k = array_keys(Arr::dot(require lang_path("{$lang}/informe.php")));
            sort($k);

            return $k;
        };
        $this->check('idiomas: inglés y turco tienen los mismos textos que el castellano', $keys('en') === $keys('es') && $keys('tr') === $keys('es'),
            json_encode([array_values(array_diff($keys('es'), $keys('en'))), array_values(array_diff($keys('es'), $keys('tr')))]));

        $deniz = $this->user('Deniz Ficticia', $team);
        $emma = $this->user('Emma Ficticia', $team);
        $deniz->forceFill(['locale' => 'es'])->saveQuietly();   // profile in Spanish, but the settings say Turkish
        $emma->forceFill(['locale' => 'en'])->saveQuietly();    // no choice in the settings: her profile's
        $this->panel($owner, $team);
        Livewire::test(WeeklyReportSettingsPage::class)->set('data.partners', array_merge(array_values(WeeklySettings::forTeam($teamId)->partnerList()), [
            ['user_id' => $deniz->id, 'area' => 'Marketing', 'whatsapp' => '+34600000104', 'idioma' => 'tr'],
            ['user_id' => $emma->id, 'area' => 'Red', 'whatsapp' => '+34600000105', 'idioma' => null],
        ]))->call('save');
        $s = WeeklySettings::forTeam($teamId);
        $this->check('idiomas: el de Ajustes manda sobre el del perfil; si no hay, el del perfil; si no, castellano', $s->language($deniz->id) === 'tr'
            && $s->language($emma->id) === 'en' && $s->language($ana->id) === 'es' && $s->partner($deniz->id)['idioma'] === 'tr', json_encode($s->partnerList()));

        // Notices and e-mails in their language
        $n = count($this->whatsapp);
        WeeklyReports::remind($teamId, $week, [$deniz->id, $emma->id], $owner);
        $mail = fn (User $u) => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())
            ->filter(fn (Email $m) => $m->getTo()[0]->getAddress() === $u->email)->last();
        $this->check('idiomas: aviso del lunes por WhatsApp y correo en turco y en inglés', str_contains(implode('', $to('34600000104', $n)), 'Merhaba Deniz')
            && str_contains(implode('', $to('34600000104', $n)), '«evet» yaz') && str_contains(implode('', $to('34600000104', $n)), 'Aralık')
            && str_contains(implode('', $to('34600000105', $n)), 'Hi Emma') && str_contains(implode('', $to('34600000105', $n)), 'Reply «yes»')
            && str_contains((string) $mail($deniz)?->getSubject(), 'haftasının gelişmeleri') && str_contains((string) $mail($emma)?->getTextBody(), 'six short steps'),
            implode(' | ', [...$to('34600000104', $n), ...$to('34600000105', $n), (string) $mail($deniz)?->getSubject()]));

        // Turkish, with the AI: polished in Turkish, translated into Spanish when confirmed
        $r = $talk('34600000104', 'evet');
        $this->check('turco: empieza en turco, con el aviso de la IA', str_contains($r, '0/5 · Geçen haftadan ne kaldı') && str_contains($r, 'yapay zeka yok'), $r);
        $this->check('turco: «yok» es nada', str_contains($talk('34600000104', 'yok'), 'Not aldım. 1/5 · Bu hafta hangi işleri planlıyorsun?'));
        $talk('34600000104', "Benimaclet'teki çatı katının satışını imzalamak");
        $talk('34600000104', 'Ruzafa ekspertizi cumaya kadar');
        $draft = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $deniz->id])->first();
        $this->check('turco: «cumaya kadar» es el viernes', ($draft?->content['en_curso'][0] ?? null) === ['texto' => 'Ruzafa ekspertizi', 'fecha' => '2026-12-25'], json_encode($draft?->content, JSON_UNESCAPED_UNICODE));
        $talk('34600000104', 'yok');
        $talk('34600000104', 'komisyonu artırmak, önerim %3');
        $calls = count($this->ai);
        $this->aiReply = [
            json_encode(['pendientes' => [], 'previstos' => [['texto' => "Benimaclet'teki çatı katının satışını imzalamak"]], 'en_curso' => [['texto' => "Ruzafa'daki ekspertiz", 'fecha' => '2026-12-25']],
                'bloqueos' => [], 'decisiones' => [['tema' => 'Komisyonu artırmak', 'propuesta' => '%3']], 'datos' => 'Bu ay iki satış'], JSON_UNESCAPED_UNICODE),
            json_encode(['pendientes' => [], 'previstos' => [['texto' => 'Firmar la venta del ático de Benimaclet']], 'en_curso' => [['texto' => 'Tasación de Ruzafa', 'fecha' => '2026-12-25']],
                'bloqueos' => [], 'decisiones' => [['tema' => 'Subir la comisión', 'propuesta' => '3 %']], 'datos' => 'Dos ventas este mes'], JSON_UNESCAPED_UNICODE),
        ];
        $r = $talk('34600000104', 'bu ay iki satış');
        $this->check('turco: la IA pule en turco y el resumen sale en turco', str_contains($r, 'Bir saniye, düzenliyorum') && str_contains($r, 'Bu hafta planlanan işler:')
            && str_contains($r, "Ruzafa'daki ekspertiz (tahmini: 25/12/2026)") && str_contains($r, '«evet»')
            && str_contains(json_encode($this->ai[$calls]['messages'] ?? [], JSON_UNESCAPED_UNICODE), 'Idioma del socio: turco'), $r);
        $r = $talk('34600000104', 'evet');
        $saved = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $deniz->id])->first();
        $this->check('turco: con su «evet» se guarda traducido al castellano y se queda el original', $saved?->status === 'enviado'
            && ($saved->content['previstos'][0]['texto'] ?? '') === 'Firmar la venta del ático de Benimaclet' && ($saved->content['en_curso'][0]['fecha'] ?? '') === '2026-12-25'
            && ($saved->content['datos'] ?? '') === 'Dos ventas este mes' && ($saved->chat['traducido'] ?? false) === true
            && ($saved->chat['original_enviado']['previstos'][0]['texto'] ?? '') === "Benimaclet'teki çatı katının satışını imzalamak"
            && str_contains(json_encode($this->ai[$calls + 1]['messages'] ?? [], JSON_UNESCAPED_UNICODE), 'Traduce al castellano') && str_contains($r, 'itibarıyla gönderildi'), $r.' '.json_encode($saved?->content, JSON_UNESCAPED_UNICODE));
        app()->setLocale('tr');
        $body = WeeklyReports::draft($teamId, $week)['body'];
        app()->setLocale('es');
        $this->check('idiomas: el informe común sale en castellano aunque quien lo prepara tenga el panel en turco', str_contains($body, "Trabajos previstos esta semana:\n- Firmar la venta del ático de Benimaclet")
            && ! str_contains($body, 'Bu hafta planlanan'), $body);

        // English, without the AI: as written, keywords and dates in English
        $calls = count($this->ai);
        $this->check('inglés: «no ai» apaga la IA para ella', str_contains($talk('34600000105', 'no ai'), 'I will not use the AI'));
        $r = $talk('34600000105', 'yes');
        $this->check('inglés: empieza en inglés y sin aviso de IA', str_contains($r, '0/5 · What was left open from last week') && ! str_contains($r, 'external AI'), $r);
        $talk('34600000105', 'nothing');
        $talk('34600000105', 'Visit the flat in Patraix');
        $talk('34600000105', 'Rental contract for Russafa by Friday');
        $talk('34600000105', 'none');
        $talk('34600000105', 'New price list, I propose 3%');
        $r = $talk('34600000105', 'nothing');
        $this->check('inglés: resumen en inglés, con la fecha y la propuesta entendidas', str_contains($r, 'This is how it looks:') && str_contains($r, "Work planned this week:\n- Visit the flat in Patraix")
            && str_contains($r, 'Rental contract for Russafa (expected: 25/12/2026)') && str_contains($r, 'New price list · proposal: 3%'), $r);
        $r = $talk('34600000105', 'yes');
        $emmaU = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $emma->id])->first();
        $this->check('inglés: sin IA se guarda tal cual, sin traducir y sin llamar a la IA', $emmaU?->status === 'enviado' && ($emmaU->content['previstos'][0]['texto'] ?? '') === 'Visit the flat in Patraix'
            && ($emmaU->chat['traducido'] ?? null) === false && count($this->ai) === $calls && str_contains($r, 'Sent at 10:00. Thank you, Emma.'), $r);
        $this->check('inglés: «report» en inglés', str_contains($talk('34600000105', 'report'), "Partners' report for the week of 21/12/2026"));
        $this->check('inglés: «stop» en inglés', str_contains($talk('34600000105', 'stop'), 'OK, I will leave it'));

        $d = fn (string $t): ?string => WeeklyChat::findDate($t, CarbonImmutable::parse('2026-12-23'), CarbonImmutable::parse($week))[0];
        $this->check('fechas en inglés y en turco', $d('by Friday') === '2026-12-25' && $d('next Monday') === '2026-12-28' && $d('tomorrow') === '2026-12-24'
            && $d('December 31') === '2026-12-31' && $d('3rd of January') === '2027-01-03' && $d('end of the month') === '2026-12-31'
            && $d('cumaya kadar') === '2026-12-25' && $d('yarın') === '2026-12-24' && $d('12 Aralık') === '2027-12-12' && $d('gelecek pazartesi') === '2026-12-28'
            && $d('ay sonu') === '2026-12-31' && $d('cumartesi') === '2026-12-26' && $d('pazartesi') === '2026-12-28'
            && WeeklyChat::findDate('Tapu işlemi cumaya kadar', CarbonImmutable::parse('2026-12-23'), CarbonImmutable::parse($week))[1] === 'Tapu işlemi',
            json_encode(array_map($d, ['by Friday', 'next Monday', 'tomorrow', 'December 31', '3rd of January', 'end of the month', 'cumaya kadar', 'yarın', '12 Aralık', 'gelecek pazartesi', 'ay sonu', 'cumartesi', 'pazartesi'])));

        $this->check('fechas: «precio de salida» no es un martes en turco', $d('Precio de salida del ático') === null);

        $path = fn (string $url): string => (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->check('idiomas: el formulario del panel sale en el idioma de su perfil', $this->get($path(WeeklyUpdateForm::getUrl(['semana' => $week], panel: 'admin', tenant: $team)), $emma) === 200
            && str_contains($this->lastBody, 'Open from last week') && str_contains($this->lastBody, 'Work planned this week'));

        $this->voiceNotes($team, $owner, $ana, $deniz, $emma, $session, $to);
    }

    /**
     * Phase 2: voice notes (fake WAHA file and fake «voz» service). Off by default; on, «He entendido: …» in the partner's
     * language with figures and dates in bold, and the text is used only with their «sí».
     */
    private function voiceNotes(Team $team, User $owner, User $ana, User $deniz, User $emma, string $session, \Closure $to): void
    {
        $teamId = (int) $team->id;
        $this->travel('2026-12-28 10:00');   // a new week: fresh conversations
        $post = fn (string $from, string $body = '', bool $voice = false): ?Communication => Communication::query()->where('team_id', $teamId)
            ->where('provider_id', $this->partnerWhatsApp($session, $from.'@c.us', $body, $voice)['payload']['id'])->first();
        $run = function (?Communication $c): void {
            if ($c !== null && filled($c->related_id)) {
                WeeklyChat::process((int) $c->related_id, (int) $c->getKey());
            }
        };
        $say = function (string $from, string $body = '', bool $voice = false) use ($post, $run, $to): string {
            $n = count($this->whatsapp);
            $run($post($from, $body, $voice));

            return implode("\n", $to($from, $n));
        };
        $chat = fn (User $u): array => (array) WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => '2026-12-28', 'user_id' => $u->id])->value('chat');
        $heard = 'La tasación de Benimaclet ya está hecha; el viernes 4 de diciembre firmo las arras de Ruzafa por 185.000 euros';

        $this->check('voz: resalta cifras, horas y fechas, sin confundir nombres ni palabras', VoiceNotes::highlight("Marta firma el viernes 4 de diciembre a las 10:30 por 185.000 euros y 2,5 %, salida en Aralık'ta")
            === "Marta firma el *viernes* *4* de *diciembre* a las *10:30* por *185.000 euros* y *2,5 %*, salida en *Aralık'ta*", VoiceNotes::highlight("Marta firma el viernes 4 de diciembre a las 10:30 por 185.000 euros y 2,5 %, salida en Aralık'ta"));

        // Off by default: asked to write it, nothing sent to the service
        $say('34600000101', 'sí');
        $r = $say('34600000101', voice: true);
        $c = Communication::query()->where('team_id', $teamId)->where('phone', '+34600000101')->where('direction', Communication::IN)->latest('id')->first();
        $this->check('voz: apagada por defecto, pide que lo escriba y no llama al servicio', ! WeeklySettings::forTeam($teamId)->whatsapp_voice
            && str_contains($r, 'Todavía no puedo escuchar notas de voz') && $this->voz === [] && VoiceNotes::isVoice($c) && ($chat($ana)['paso'] ?? null) === 0, $r.' '.$c?->body);

        $this->panel($owner, $team);
        Livewire::test(WeeklyReportSettingsPage::class)->set('data.whatsapp_voice', true)->call('save');
        $this->check('voz: el administrador la enciende en Ajustes', WeeklySettings::forTeam($teamId)->whatsapp_voice);

        // On: what was heard is repeated (figures in bold) and the next question comes at once, as if written
        $this->vozReply = [[200, ['texto' => $heard, 'segundos' => 12.3]]];
        $r = $say('34600000101', voice: true);
        $req = $this->voz[0] ?? ['url' => '', 'key' => '', 'body' => ''];
        $c = Communication::query()->where('team_id', $teamId)->where('phone', '+34600000101')->where('direction', Communication::IN)->latest('id')->first();
        $this->check('voz: manda el audio al servicio con su idioma, el máximo, el vocabulario y la clave', str_contains($req['url'], 'idioma=es') && str_contains($req['url'], 'max=90')
            && str_contains($req['url'], 'vocabulario=Informe semanal de una inmobiliaria de Valencia: Valencia, Benimaclet') && $req['key'] === 'clave-voz-prueba' && $req['body'] === 'OGG-FICTICIO', json_encode($req));
        $this->check('voz: repite lo que oyó (cifras y fechas en negrita) y pasa a la siguiente pregunta, sin pedir confirmación',
            str_contains($r, "🎤 «La tasación de Benimaclet ya está hecha; el *viernes* *4* de *diciembre* firmo las arras de Ruzafa por *185.000 euros*»\n\nApuntado. 1/5")
            && ($chat($ana)['raw']['pendientes'] ?? null) === $heard && ($chat($ana)['paso'] ?? null) === 1 && ! array_key_exists('voz', $chat($ana)) && ! str_contains($r, '«sí» si está bien'), $r);
        $this->check('voz: en Comunicaciones queda el texto con la marca de nota de voz transcrita', str_starts_with((string) $c?->body, '[🎤 ') && str_ends_with((string) $c?->body, '] '.$heard) && ! VoiceNotes::isVoice($c), (string) $c?->body);

        // «No lo has entendido bien» (written or by voice) goes back to that step
        $this->vozReply = [[200, ['texto' => 'Algo mal entendido', 'segundos' => 4.0]], [200, ['texto' => 'Visitar el piso de la calle Cuva', 'segundos' => 5.0]]];
        $this->check('voz: la siguiente también cuenta sin más', str_contains($say('34600000101', voice: true), '2/5') && ($chat($ana)['raw']['previstos'] ?? null) === 'Algo mal entendido');
        $r = $say('34600000101', 'No, no lo has entendido bien');
        $this->check('voz: «no lo has entendido bien» vuelve a la pregunta anterior', str_contains($r, '1/5') && ($chat($ana)['paso'] ?? null) === 1, $r);
        $r = $say('34600000101', voice: true);
        $this->check('voz: y la nueva respuesta sustituye a la mal entendida', str_contains($r, '2/5') && ($chat($ana)['raw']['previstos'] ?? null) === 'Visitar el piso de la calle Cuva', $r);

        // Too long, failing service, file already gone from WAHA
        $this->vozReply = [[413, ['error' => 'larga', 'segundos' => 120.4]]];
        $this->check('voz: una nota demasiado larga pide partirla o escribirla', str_contains($say('34600000101', voice: true), 'demasiado larga para mí (máximo 90 segundos)') && ($chat($ana)['paso'] ?? null) === 2);
        $this->vozReply = [];
        $this->check('voz: si el servicio falla, pide que lo escriba o la repita', str_contains($say('34600000101', voice: true), 'No he podido escuchar tu nota') && ($chat($ana)['paso'] ?? null) === 2);
        $this->wahaFile = false;
        $this->vozReply = [[200, ['texto' => 'Tasación de Patraix para el lunes', 'segundos' => 3.0]]];
        $r = $say('34600000101', voice: true);
        $this->wahaFile = true;
        $this->check('voz: si WAHA ya borró el archivo, le pide ese mensaje con su audio (downloadMedia)', count($this->wahaMessage) === 1 && str_contains($this->wahaMessage[0], '/messages/false_34600000101%40c.us_')
            && str_contains($r, '🎤 «Tasación de Patraix para el *lunes*»') && str_contains($r, '3/5'), $r.' '.json_encode($this->wahaMessage));

        // A voice note and a message right after it: the second goes in a job of its own (the first may take most of the time)
        $this->vozReply = [[200, ['texto' => 'Bloqueo con el notario', 'segundos' => 2.0]]];
        $n = count($this->whatsapp);
        $first = $post('34600000101', '', true);
        $post('34600000101', 'Subir la comisión, propongo un 3 %');
        $run($first);
        $r = implode("\n", $to('34600000101', $n));
        $this->check('voz: una nota y un mensaje seguidos se contestan los dos, en orden', str_contains($r, '🎤 «Bloqueo con el notario»') && str_contains($r, '4/5') && str_contains($r, '5/5')
            && strpos($r, '4/5') < strpos($r, '5/5') && ($chat($ana)['raw']['bloqueos'] ?? null) === 'Bloqueo con el notario' && ($chat($ana)['raw']['decisiones'] ?? null) === 'Subir la comisión, propongo un 3 %', $r);
        $this->vozReply = [[200, ['texto' => 'No, no lo has entendido bien.', 'segundos' => 2.0]]];
        $r = $say('34600000101', voice: true);
        $this->check('voz: «no lo has entendido bien» por voz también vuelve atrás', str_contains($r, '🎤 «No, no lo has entendido bien.»') && str_contains($r, '4/5') && ($chat($ana)['paso'] ?? null) === 4, $r);
        $say('34600000101', 'Subir la comisión, propongo un 3 %');
        $this->aiReply = 500;
        $r = $say('34600000101', 'Nada, está todo bien.');
        $this->check('frases naturales: «Nada, está todo bien.» es nada', ! isset($chat($ana)['raw']['datos']) || $chat($ana)['raw']['datos'] === '', $r);
        while (($chat($ana)['state'] ?? null) === 'pregunta') {
            $r = $say('34600000101', 'no sé');
        }
        $r = $say('34600000101', 'Sí, es correcto.');
        $this->check('frases naturales: «Sí, es correcto.» confirma el resumen', str_contains($r, 'Enviado') && WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => '2026-12-28', 'user_id' => $ana->id])->value('status') === 'enviado', $r);
        $this->check('frases naturales: «Quiero modificar.» vuelve a empezar', str_contains($say('34600000101', 'Quiero modificar.'), '0/5'));

        // Turkish and English partners: their language to the service and in the reply
        $this->vozReply = [[200, ['texto' => "Benimaclet'teki ekspertiz tamamlandı, 4 Aralık Cuma günü kaparo", 'segundos' => 11.0]]];
        $say('34600000104', 'evet');
        $r = $say('34600000104', voice: true);
        $this->check('voz turco: idioma tr al servicio, repite y sigue en turco', str_contains(end($this->voz)['url'], 'idioma=tr') && str_contains(end($this->voz)['url'], "Valencia'daki bir emlak ofisinin")
            && str_contains($r, '*4* *Aralık* *Cuma*') && str_contains($r, 'Not aldım. 1/5') && ($chat($deniz)['raw']['pendientes'] ?? null) === "Benimaclet'teki ekspertiz tamamlandı, 4 Aralık Cuma günü kaparo", $r);
        $this->check('voz turco: «yanlış anladın» vuelve atrás', str_contains($say('34600000104', 'Yanlış anladın'), '0/5'));
        $this->vozReply = [[200, ['texto' => 'The valuation in Benimaclet is done', 'segundos' => 4.0]]];
        $say('34600000105', 'yes');
        $r = $say('34600000105', voice: true);
        $this->check('voz inglés: idioma en al servicio, repite y sigue en inglés', str_contains(end($this->voz)['url'], 'idioma=en') && str_contains($r, '🎤 «The valuation in Benimaclet is done»')
            && str_contains($r, 'Noted. 1/5') && ($chat($emma)['raw']['pendientes'] ?? null) === 'The valuation in Benimaclet is done', $r);

        // Not a partner: an audio stays an attachment for the team, nothing is transcribed
        $calls = count($this->voz);
        $client = $post('34600000999', '', true);
        $this->check('voz: el audio de alguien que no es socio sigue siendo un adjunto y no se transcribe', $client !== null && ! str_contains((string) $client->body, '🎤') && count($this->voz) === $calls, (string) $client?->body);
        $this->check('voz: el audio no se guarda en ningún sitio', Communication::query()->where('team_id', $teamId)->where('body', 'like', '%OGG-FICTICIO%')->doesntExist()
            && WeeklyUpdate::query()->where('team_id', $teamId)->where('chat', 'like', '%OGG-FICTICIO%')->doesntExist());
    }

    /**
     * «Generar informe con IA» with the (fake) writing model: what it reads (no names, e-mails or phones), the two parts
     * it writes with the names put back, and the rules when it invents a figure or a person, is down or is not asked.
     */
    private function aiReport(Testable $report, int $teamId, string $week, User $ana): void
    {
        $update = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $ana->id])->firstOrFail();
        $before = (array) $update->content;
        $update->update(['content' => ['datos' => '3 captaciones ficticias; avisar al 611 222 333 o a ana.ficticia@example.com'] + $before]);
        $this->aiSettings(true);
        $prompt = '';
        $reply = function (string $extra = '') use (&$prompt): \Closure {
            return function (array $data) use (&$prompt, $extra): string {
                $prompt = (string) ($data['messages'][1]['content'] ?? '');
                $label = fn (string $area): string => preg_match('/### (Socio [A-Z]+) · Área: '.$area.'/u', $prompt, $m) ? $m[1] : '?';
                [$a, $b] = [$label('Comercial'), $label('Alquileres')];

                return (string) json_encode([
                    'pendientes' => [['socio' => $a, 'texto' => 'Tasación ficticia del local, prevista para el 12/12/2026'], ['socio' => $a, 'texto' => 'Actualizar la web ficticia (acuerdo del jueves)']],
                    'dependencias' => [['socio' => $a, 'texto' => 'Nota simple ficticia, para el miércoles 9', 'de_quien' => $b]],
                    'plan' => [['socio' => $a, 'texto' => 'Firmar la reserva ficticia del piso de prueba'], ['socio' => $b, 'texto' => 'Renovar el contrato ficticio de alquiler']],
                    'desarrollo' => [
                        ['socio' => $b, 'puntos' => ['Ha renovado el contrato ficticio de alquiler.', 'Propone cambiar de proveedor de limpieza ficticio.']],
                        ['socio' => $a, 'puntos' => ["Necesita de {$b} la nota simple ficticia para el miércoles 9.", 'Propone 289.000 € para el ático ficticio.'.$extra, 'Para avisar: [[D1]].']],
                    ],
                ], JSON_UNESCAPED_UNICODE);
            };
        };
        $generate = function (bool $ai = true) use ($report): array {
            $this->notices();
            $report->call('generateDraft', $ai);

            return [(string) $report->get('data.summary'), (string) $report->get('data.body'), $this->notices()];
        };

        // The AI right: one request to the free writing model, nothing personal in it, both parts back with the names.
        $calls = count($this->ai);
        $this->aiReply = $reply();
        [$summary, $body, $notice] = $generate();
        $req = $this->ai[$calls] ?? [];
        $this->check('IA: una sola petición, al modelo de redacción gratuito (nunca al de pago)', count($this->ai) === $calls + 1 && ($req['model'] ?? '') === 'prueba/modelo-ficticio:free', (string) count($this->ai));
        $this->check('IA: no recibe nombres, teléfonos ni correos (etiquetas «Socio A»…, «[[D1]]»…)', $prompt !== '' && ! preg_match('/Ana|Bruno|Celia|Darío|Titular|611 222 333|example\.com/u', $prompt)
            && str_contains($prompt, 'Socio A') && str_contains($prompt, 'Socio B') && str_contains($prompt, '[[D1]]') && str_contains($prompt, '[[D2]]')
            && str_contains($prompt, 'Aclaraciones respondidas') && str_contains($prompt, 'Sus acuerdos del jueves'), $prompt);
        $this->check('IA: apartado (a) en viñetas por socio, con los nombres repuestos', str_contains($summary, 'Han enviado sus novedades 2 de 3 socios. Faltan: Celia Ficticia.')
            && str_contains($summary, "## Pendientes\n- Comercial — Ana Ficticia: Tasación ficticia del local, prevista para el 12/12/2026")
            && str_contains($summary, '- Comercial — Ana Ficticia: Nota simple ficticia, para el miércoles 9 → necesita: Bruno Ficticio')
            && str_contains($summary, "## Lo que se va a hacer\n- Comercial — Ana Ficticia: Firmar la reserva ficticia del piso de prueba\n- Alquileres — Bruno Ficticio: Renovar el contrato ficticio de alquiler"), $summary);
        $this->check('IA: apartado (b) socio por socio, con el teléfono repuesto, y después decisiones y seguimiento', str_contains($body, "## Alquileres — Bruno Ficticio\n- Ha renovado el contrato ficticio de alquiler.")
            && str_contains($body, '- Necesita de Bruno Ficticio la nota simple ficticia para el miércoles 9.') && str_contains($body, '- Para avisar: 611 222 333.')
            && str_contains($body, 'Celia Ficticia: sin novedades enviadas') && str_contains($body, 'DECISIONES PARA EL JUEVES') && str_contains($body, 'SEGUIMIENTO DE LOS ACUERDOS'), $body);
        $this->check('IA: lo dice el aviso', str_contains($notice, 'Informe generado con IA'), $notice);
        $report->call('save');
        $this->check('IA: el resultado se guarda en el informe y se puede editar', str_contains((string) WeeklyReport::query()->where(['team_id' => $teamId, 'week' => $week])->value('summary'), 'Tasación ficticia del local, prevista para el 12/12/2026'));

        // The AI inventing: a figure or a person that are not in the updates → discarded, the rules, and said.
        foreach (['una cifra' => ' Y 315.000 € de reforma.', 'una persona' => ' Lo revisa Persona Z.'] as $what => $extra) {
            $this->aiReply = $reply($extra);
            [$summary, , $notice] = $generate();
            $this->check("IA que inventa {$what}: se rechaza y sale con reglas, avisando", str_contains($summary, '- Comercial — Ana Ficticia: Tasación ficticia del local (prevista: 12/12/2026)')
                && ! str_contains($summary, 'prevista para el') && str_contains($notice, 'Informe generado sin IA') && str_contains($notice, 'no cuadraba'), $summary.' '.$notice);
        }
        $this->check('validación: si deja a un socio fuera o no es JSON, se rechaza', WeeklyReports::validAiReport('{"desarrollo":[{"socio":"Socio A","puntos":["x"]}]}', 'x', ['Socio A', 'Socio B'], ['Socio A', 'Socio B']) === null
            && WeeklyReports::validAiReport('Lo siento', 'x', ['Socio A'], ['Socio A']) === null
            && WeeklyReports::validAiReport('{"desarrollo":[{"socio":"socio a","puntos":["Hecho el 12/12"]}]}', 'Semana 12/12', ['Socio A'], ['Socio A'])['desarrollo'][0]['socio'] === 'Socio A');

        // The AI down (quota): one attempt, no paid model, the rules.
        $calls = count($this->ai);
        $this->aiReply = 429;
        [$summary, , $notice] = $generate();
        $this->check('IA caída: un solo intento, sin el modelo de pago, y salen las reglas avisando', count($this->ai) === $calls + 1 && collect(array_slice($this->ai, $calls))->every(fn ($r) => ($r['model'] ?? '') === 'prueba/modelo-ficticio:free')
            && str_contains($summary, '(prevista: 12/12/2026)') && str_contains($notice, 'no ha contestado a tiempo'), $notice);

        // «Generar sin IA»: the rules, without asking the AI even when it is set up.
        $calls = count($this->ai);
        [$summary, , $notice] = $generate(false);
        $this->check('«Generar sin IA»: no llama a la IA', count($this->ai) === $calls && str_contains($summary, '## Dependencias y bloqueos') && str_contains($notice, 'Informe generado sin IA') && ! str_contains($notice, 'no cuadraba'), $notice);

        $update->update(['content' => $before]);
        $this->aiReply = 500;
        $this->aiSettings(false);
    }

    private function aiSettings(bool $on): void
    {
        AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => $on ? 'sk-or-prueba-ficticia' : null, 'opencode_api_key' => null, 'opencode_model' => null,
            'writing_model' => 'prueba/modelo-ficticio:free', 'paid_fallback_model' => 'prueba/modelo-de-pago', 'paid_fallback_authorized' => true])->save();
    }

    /** The Filament notifications sent since the last call (taken out of the mailbox, as Notification::assertNotified does). */
    private function notices(): string
    {
        app(NotificationMailbox::class)->flush();
        $inbox = new Notifications();
        $inbox->mount();
        $inbox->pullNotifications();

        return (string) json_encode($inbox->notifications->map(fn (Notification $n): array => $n->toArray())->values()->all(), JSON_UNESCAPED_UNICODE);
    }

    private function travel(string $madrid): void
    {
        $at = CarbonImmutable::parse($madrid, WeeklyReports::TZ);
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
    }

    /**
     * «Descargar PDF» in Castellano (the default), English and Türkçe: CLARTO header, both parts, the translation by the
     * report's AI (not the WhatsApp agent's switch, without names) said on it, the page's button.
     */
    private function pdfDownloads(Team $team, User $ana, string $week): void
    {
        $teamId = (int) $team->id;
        $report = WeeklyReport::query()->where(['team_id' => $teamId, 'week' => $week])->firstOrFail();
        $this->aiSettings(true);
        WeeklySettings::forTeam($teamId)->forceFill(['whatsapp_ai' => false])->save();   // the WhatsApp agent's switch has nothing to do with the PDF
        // The fake translator: the masked texts in, «English» out that keeps every [[P1]]/[[D1]] token it was given.
        $translate = fn (string $summary, string $lead) => function (array $data) use ($summary, $lead): string {
            $in = (array) json_decode((string) ($data['messages'][1]['content'] ?? ''), true);
            preg_match('/## Comercial — (\[\[P\d+\]\])/u', (string) ($in['body'] ?? ''), $ana);
            preg_match_all('/\[\[[PD]\d+\]\]/', (string) ($in['body'] ?? ''), $all);

            return "```json\n".json_encode(['summary' => $summary, 'body' => '## Comercial — '.($ana[1] ?? '?')."\n- {$lead}\n- ".implode(' ', array_unique($all[0]))], JSON_UNESCAPED_UNICODE)."\n```";
        };

        $calls = count($this->ai);
        $raw = WeeklyReports::pdf($report);
        $es = $this->pdfText($raw);
        $this->check('PDF por defecto en castellano: cabecera CLARTO, estado, los dos apartados, sin IA', str_starts_with($raw, '%PDF-') && BrandPdf::countPages($raw) >= 1
            && str_contains($es, '(INFORME SEMANAL DE SOCIOS)') && str_contains($es, '(Semana del 07/12/2026)') && str_contains($es, '(Enviado a los socios el ')
            && str_contains($es, '(Semana ficticia tranquila') && str_contains($es, '(Comercial — Ana Ficticia)') && str_contains($es, '(Documento interno de CLARTO')
            && str_contains($es, '(2. Desarrollo de cada punto)') && ! str_contains($es, 'Traducción automática') && count($this->ai) === $calls, $es);

        $this->aiReply = $translate('Quiet fictitious week: two areas up to date and one price decision.', 'Signed the fictitious reservation');
        $en = $this->pdfText(WeeklyReports::pdf($report, 'en'));
        $req = $this->ai[$calls] ?? [];
        $prompt = json_encode($req['messages'] ?? [], JSON_UNESCAPED_UNICODE);
        $this->check('PDF en inglés: traducido por la IA del informe (una petición, nunca la de pago) con el interruptor del WhatsApp apagado, y dicho en el PDF', count($this->ai) === $calls + 1
            && ($req['model'] ?? '') === 'prueba/modelo-ficticio:free' && str_contains($prompt, 'into English') && str_contains($prompt, 'Semana ficticia tranquila')
            && str_contains($en, '(WEEKLY PARTNERS REPORT)') && str_contains($en, '(Week of 07/12/2026)') && str_contains($en, '(Quiet fictitious week')
            && str_contains($en, '(2. Each point in detail)') && str_contains($en, '(- Signed the fictitious reservation)') && str_contains($en, '(Automatic AI translation of the Spanish original')
            && ! str_contains($en, 'Semana ficticia'), $en);
        $this->check('PDF traducido: la IA no recibe nombres (los repone después)', ! str_contains((string) $prompt, 'Ana Ficticia') && ! str_contains((string) $prompt, 'Bruno Ficticio')
            && str_contains((string) $prompt, '[[P') && str_contains($en, '(Comercial — Ana Ficticia)') && str_contains($en, 'Bruno Ficticio'), (string) $prompt);
        WeeklyReports::pdf($report, 'en');
        $this->check('PDF en inglés otra vez: la traducción guardada, sin volver a llamar a la IA', count($this->ai) === $calls + 1);

        $this->aiReply = $translate('Sakin geçen kurgusal hafta: iki alan güncel ve bir fiyat kararı.', "Kurgusal rezervasyon imzalandı, İzmir'deki şube için değerlendirme");
        $raw = WeeklyReports::pdf($report, 'tr');
        $tr = $this->pdfText($raw);
        $this->check('PDF en turco: traducido, con ğ, ş, ı e İ (no «?») con Liberation Sans incrustada, que las tiene', str_contains($tr, '(HAFTALIK ORTAKLAR RAPORU)') && str_contains($tr, '(07/12/2026 haftası)')
            && str_contains($tr, '(Sakin geçen kurgusal hafta: iki alan güncel ve bir fiyat kararı.)') && str_contains($tr, "İzmir'deki şube için değerlendirme")
            && str_contains($tr, '(İspanyolca orijinalden yapay zekâ ile otomatik çeviri') && str_contains($tr, '/F1 ') && ! str_contains($tr, 'ge?en') && str_contains($raw, '/BaseFont /LiberationSans ')
            && str_contains($raw, '/Differences [127 /dotlessi 129 /gbreve 141 /Gbreve 143 /scedilla 144 /Scedilla 157 /Idotaccent]'), $tr);

        $this->aiReply = 429;
        $calls = count($this->ai);
        $draft = new WeeklyReport(['team_id' => $teamId, 'week' => '2026-12-14'] + WeeklyReports::draft($teamId, '2026-12-14'));
        $tr = $this->pdfText(WeeklyReports::pdf($draft, 'tr'));
        $this->check('PDF en turco sin IA disponible: sale igual, con el original en castellano y dicho', count($this->ai) === $calls + 1
            && str_contains($tr, '(Otomatik çeviri yapılamadı') && str_contains($tr, '(Gözden geçirilmemiş otomatik taslak') && str_contains($tr, '(Han enviado sus novedades'), $tr);

        // No AI set up in «Ajustes de IA»: no translation, not even the one kept in the cache; the PDF and the selector say why.
        $this->check('selector con IA configurada: los tres idiomas, sin avisos', WeeklyReportPage::pdfLanguages() === WeeklySettings::LANGUAGES);
        $this->aiSettings(false);
        $calls = count($this->ai);
        $en = $this->pdfText(WeeklyReports::pdf($report, 'en'));
        $this->check('sin IA configurada: el PDF en inglés no llama a nadie, va en castellano y lo dice', count($this->ai) === $calls && str_contains($en, '(Semana ficticia tranquila')
            && str_contains($en, '(Automatic translation not available: there is no AI set up in') && str_contains($en, '(WEEKLY PARTNERS REPORT)') && ! str_contains($en, 'Quiet fictitious'), $en);
        $tr = $this->pdfText(WeeklyReports::pdf($report, 'tr'));
        $this->check('sin IA configurada: también en turco', count($this->ai) === $calls && str_contains($tr, '(Otomatik çeviri kullanılamıyor') && str_contains($tr, '(Semana ficticia tranquila'), $tr);
        app()->setLocale('es');   // the selector speaks the user's language
        $options = WeeklyReportPage::pdfLanguages();
        $this->check('sin IA configurada: en el selector, inglés y turco dicen el motivo; castellano no', $options['es'] === 'Castellano'
            && str_contains($options['en'], 'English — sin traducción automática: no hay IA configurada') && str_contains($options['tr'], 'Türkçe — sin traducción automática'), json_encode($options, JSON_UNESCAPED_UNICODE));
        $this->aiSettings(true);

        // The page: a header button, every view; Castellano by default (whatever the profile says); unsaved edits in «2. Informe» saved first.
        $this->panel($ana, $team);
        $page = Livewire::withQueryParams(['semana' => $week])->test(WeeklyReportPage::class)->call('mountAction', 'pdf');
        $this->check('botón «Descargar PDF»: por defecto en castellano', $page->get('mountedActions.0.data.idioma') === 'es', json_encode($page->get('mountedActions')));
        $ana->forceFill(['locale' => 'tr'])->saveQuietly();
        $page = Livewire::withQueryParams(['semana' => $week])->test(WeeklyReportPage::class)->call('mountAction', 'pdf');
        $this->check('botón «Descargar PDF»: con el perfil en turco, también castellano por defecto', $page->get('mountedActions.0.data.idioma') === 'es', json_encode($page->get('mountedActions')));
        $ana->forceFill(['locale' => 'es'])->saveQuietly();
        $page = Livewire::withQueryParams(['semana' => $week, 'vista' => 'informe'])->test(WeeklyReportPage::class)
            ->set('data.summary', 'Resumen ficticio retocado justo antes de descargar.')
            ->call('mountAction', 'pdf')->set('mountedActions.0.data.idioma', 'es')->call('callMountedAction');
        $download = (array) data_get($page->effects, 'download');
        $this->check('botón «Descargar PDF»: descarga el PDF del idioma elegido, con lo editado guardado antes', ($download['name'] ?? '') === 'informe-semanal-'.$week.'-es.pdf'
            && ($download['contentType'] ?? '') === 'application/pdf' && str_contains($this->pdfText((string) base64_decode((string) ($download['content'] ?? ''))), '(Resumen ficticio retocado')
            && WeeklyReport::query()->whereKey($report->id)->value('summary') === 'Resumen ficticio retocado justo antes de descargar.', json_encode(array_diff_key($download, ['content' => 1])));
        $response = (fn () => $this->downloadPdf('xx'))->call($page->instance());
        $this->check('descarga directa como adjunto; un idioma desconocido es castellano', str_contains((string) $response->headers->get('Content-Disposition'), 'attachment; filename=informe-semanal-'.$week.'-es.pdf'),
            (string) $response->headers->get('Content-Disposition'));
    }

    /** The text drawn on a BrandPdf's pages, back in UTF-8 (WinAnsi plus the Turkish letters of its /Differences). */
    private function pdfText(string $pdf): string
    {
        $turkish = ["\x7F" => 'ı', "\x81" => 'ğ', "\x8D" => 'Ğ', "\x8F" => 'ş', "\x90" => 'Ş', "\x9D" => 'İ'];
        preg_match_all("/stream\n(.*?)\nendstream/s", $pdf, $m);
        $pages = array_filter(array_map(fn (string $s): string => (string) @gzuncompress($s), $m[1]), fn (string $s): bool => str_contains($s, ' Tj ET'));

        return implode('', array_map(fn (string $b): string => $turkish[$b] ?? (string) mb_convert_encoding($b, 'UTF-8', 'Windows-1252'), str_split(implode("\n", $pages))));
    }

    private function whatsappModule(bool $on): void
    {
        app()->instance(ClartoModules::CHOICES, [ClartoModules::moduleName(ClartoModules::WHATSAPP) => $on] + app(ModuleActivations::class)->all());
    }

    private function panel(User $user, Team $team): void
    {
        Auth::login($user);
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
    }

    private function as(User $user, Team $team, callable $fn): bool
    {
        $this->panel($user, $team);

        return (bool) $fn();
    }

    private function user(string $name, Team $team): User
    {
        $user = $this->newUser($name);
        $user->forceFill(['current_team_id' => $team->id])->saveQuietly();
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $user->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $this->role($user, $team, 'staff');

        return $user;
    }

    private function role(User $user, Team $team, string $role): void
    {
        $roleId = DB::table('roles')->where(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web'])->value('id')
            ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    }

    private function newUser(string $name): User
    {
        $user = User::withoutEvents(fn () => User::query()->forceCreate([
            'name' => $name, 'email' => 'prueba-informe-'.bin2hex(random_bytes(5)).'@example.com', 'password' => bcrypt(bin2hex(random_bytes(16))),
            'locale' => 'es', 'email_verified_at' => now(),
        ]));

        return $user;
    }

    private function get(string $uri, User $user): int
    {
        app('session')->driver()->flush();
        Auth::forgetGuards();
        Auth::guard('web')->setUser($user);
        $response = app(HttpKernel::class)->handle(Request::create($uri, 'GET'));
        $this->lastBody = (string) $response->getContent();
        $status = $response->getStatusCode();
        Auth::logout();

        return $status;
    }

    /**
     * @param  bool  $voice  a voice note (no text, WAHA's file link as with WAHA_EVENTS_DOWNLOAD_MEDIA=true)
     * @return array<string, mixed> the WAHA «message» event, delivered signed through the real webhook route
     */
    private function partnerWhatsApp(string $session, string $from, string $body, bool $voice = false): array
    {
        $id = 'false_'.$from.'_'.Str::upper(Str::random(20));
        $event = ['id' => 'evt-'.Str::random(16), 'event' => 'message', 'session' => $session,
            'payload' => ['id' => $id, 'timestamp' => now()->timestamp, 'from' => $from, 'fromMe' => false, 'body' => $body, 'hasMedia' => $voice]
                + ($voice ? ['media' => ['url' => 'http://localhost:3000/api/files/default/'.$id.'.oga', 'mimetype' => 'audio/ogg; codecs=opus', 'filename' => null]] : [])];
        $json = (string) json_encode($event);
        app(HttpKernel::class)->handle(Request::create('/api/v1/whatsapp/webhook', 'POST', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_WEBHOOK_HMAC' => hash_hmac('sha512', $json, 'hmac-prueba')], $json));

        return $event;
    }

    private function throws(callable $fn): bool
    {
        try {
            $fn();
        } catch (Throwable) {
            return true;
        }

        return false;
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
