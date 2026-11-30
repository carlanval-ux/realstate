<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Pages\WeeklyReportPage;
use App\Filament\Pages\WeeklyReportSettingsPage;
use App\Filament\Pages\WeeklyUpdateForm;
use App\Models\Communication;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Modules\ClartoModules;
use App\WeeklyReport\WeeklyAgreement;
use App\WeeklyReport\WeeklyReport;
use App\WeeklyReport\WeeklyReports;
use App\WeeklyReport\WeeklySettings;
use App\WeeklyReport\WeeklyUpdate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\Foundation\ModuleManager\ModuleActivations;
use Liberu\Foundation\Organizations\Models\Team;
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

    public function handle(): int
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync', 'app.staff_only' => false,
            'whatsapp.url' => 'http://waha.prueba:3000', 'whatsapp.api_key' => 'clave-prueba', 'whatsapp.session' => 'default']);
        Http::fake(function (ClientRequest $r) {
            if (str_starts_with($r->url(), 'http://waha.prueba:3000/api/sendText')) {
                $this->whatsapp[] = $r->data();

                return Http::response(['id' => 'true_'.Str::random(12)]);
            }
            if (str_starts_with($r->url(), 'http://waha.prueba:3000/api/sessions/')) {
                return Http::response(['name' => 'prueba', 'status' => $this->wahaStatus]);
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
        $stray = collect(Http::recorded())->reject(fn (array $pair) => str_starts_with($pair[0]->url(), 'http://waha.prueba:3000/'))->count();
        $this->check('ninguna llamada fuera del WAHA simulado', $stray === 0, (string) $stray);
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
            && $s->partner($ana->id) === ['user_id' => $ana->id, 'area' => 'Comercial', 'whatsapp' => '+34600000101'] && $s->partner($bruno->id)['whatsapp'] === '+34600000102'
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
        $this->check('formulario: los cinco pasos con su ayuda y su ejemplo, y la vista previa', collect(['Hecho esta semana', 'En curso', 'Bloqueos o necesidades', 'Decisiones para el jueves', 'Datos clave', 'Vista previa',
            e(__('informe.paso.bloqueos.ayuda')), e(__('informe.paso.decisiones.ejemplo')), 'Guardar borrador', 'Enviar mis novedades'])->every(fn ($s) => str_contains($html, $s)));
        $form->set('data.hecho', [['texto' => 'Firmada la reserva ficticia del piso de prueba']])
            ->set('data.en_curso', [['texto' => 'Tasación ficticia del local', 'fecha' => '2026-12-12']])
            ->call('saveDraft');
        $ana_u = WeeklyUpdate::query()->where(['team_id' => $teamId, 'week' => $week, 'user_id' => $ana->id])->first();
        $this->check('borrador guardado sin enviar', $ana_u?->status === 'borrador' && ($ana_u->content['hecho'][0]['texto'] ?? '') === 'Firmada la reserva ficticia del piso de prueba' && $ana_u->submitted_at === null);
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
            ->set('data.hecho', [['texto' => 'Renovado el contrato ficticio de alquiler']])->set('data.decisiones', [['tema' => 'Cambiar de proveedor de limpieza ficticio', 'propuesta' => '']])->call('submit');

        // ── Tuesday: coordination ─────────────────────────────────────────────────────────────────────────────
        $this->travel('2026-12-08 10:00');
        $this->check('panel común: cualquier socio entra; quien no es socio, no', $this->as($ana, $team, fn () => WeeklyReportPage::canAccess()) && $this->as($eva, $team, fn () => ! WeeklyReportPage::canAccess()));
        $this->panel($bruno, $team);   // this week Bruno prepares it
        $coord = Livewire::withQueryParams(['semana' => $week])->test(WeeklyReportPage::class);
        $html = $coord->html();
        $this->check('envíos: quién ha enviado y quién no (y fuera de plazo)', str_contains($html, 'Ana Ficticia') && str_contains($html, 'Celia Ficticia') && str_contains($html, 'Sin empezar')
            && str_contains($html, 'fuera de plazo') && substr_count($html, '>Enviado') + substr_count($html, 'Enviado <') >= 1);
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
        $report->set('data.seguimiento', $follow)->call('generateDraft');
        $summary = (string) $report->get('data.summary');
        $body = (string) $report->get('data.body');
        $this->check('estado de un acuerdo actualizado desde el seguimiento', WeeklyAgreement::query()->whereKey($follow[$first]['id'])->value('status') === 'hecho');
        $this->check('borrador: resumen con cifras y quién falta', str_contains($summary, 'Han enviado sus novedades 2 de 3 socios') && str_contains($summary, 'Faltan: Celia Ficticia')
            && str_contains($summary, 'Acuerdos de la semana anterior: 1 de 3 hechos'), $summary);
        $this->check('borrador: un apartado por área con su contenido y la aclaración', str_contains($body, '## Comercial — Ana Ficticia') && str_contains($body, '## Alquileres — Bruno Ficticio')
            && str_contains($body, 'Firmada la reserva ficticia') && str_contains($body, 'Aclaración sobre «Bloqueos o necesidades: Nota simple ficticia»: Para el miércoles 9')
            && str_contains($body, 'Celia Ficticia: sin novedades enviadas'), $body);
        $this->check('borrador: decisiones para el jueves con propuesta', str_contains($body, 'DECISIONES PARA EL JUEVES') && str_contains($body, '2. Precio de salida del ático ficticio (Comercial) — propuesta: 289.000 €')
            && str_contains($body, '1. Cambiar de proveedor de limpieza ficticio (Alquileres)'), $body);
        $this->check('borrador: seguimiento de acuerdos (qué, quién, estado)', str_contains($body, 'SEGUIMIENTO DE LOS ACUERDOS DE LA SEMANA ANTERIOR')
            && str_contains($body, 'Pedir tres presupuestos ficticios de reforma — Bruno Ficticio — para el 05/12/2026 — Hecho')
            && str_contains($body, 'Actualizar la web ficticia — Ana Ficticia — Pendiente') && str_contains($body, 'Acuerdo antiguo abierto ficticio — — — En curso'), $body);
        $report->set('data.summary', 'Semana ficticia tranquila: dos áreas al día y una decisión de precio.')->set('data.body', $body."\n\nNota añadida a mano por quien prepara el informe.")->call('save');
        $saved = WeeklyReport::query()->where(['team_id' => $teamId, 'week' => $week])->first();
        $this->check('informe editable y guardado', $saved?->summary === 'Semana ficticia tranquila: dos áreas al día y una decisión de precio.' && str_contains((string) $saved->body, 'Nota añadida a mano'));
        $pdf = WeeklyReports::pdf($saved);
        $this->check('exportar a PDF', str_starts_with($pdf, '%PDF-') && str_contains($pdf, 'RESUMEN GENERAL') && str_contains($pdf, 'Comercial'));

        $n = $mails()->count();
        $w = count($this->whatsapp);
        $report->call('sendToPartners');
        $sent = $mails()->slice($n)->values();
        $this->check('enviado por correo a los socios (sin coordinador fijo, nadie más), con el informe en el texto', $sent->count() === 3
            && $sent->map($to)->sort()->values()->all() === collect([$ana, $bruno, $celia])->pluck('email')->sort()->values()->all()
            && $sent->every(fn (Email $m) => $m->getSubject() === 'Informe semanal de socios · semana del 07/12/2026' && str_contains((string) $m->getTextBody(), 'Semana ficticia tranquila')),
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
        $this->check('WhatsApp de un socio: se guarda como «informe-semanal», recibido, sin contacto y fuera de «por vincular»', $msg !== null
            && $msg->source === WeeklyReports::SOURCE && $msg->status === 'recibido' && $msg->party_id === null && $msg->candidates === null
            && $msg->phone === '+34600000102' && $msg->status !== Communication::UNLINKED, json_encode($msg?->only(['source', 'status', 'party_id', 'candidates', 'phone'])));
        $this->check('WhatsApp de un socio: queda en sus novedades de la semana y el panel común lo enseña', $own !== null && $msg?->related_type === $own->getMorphClass()
            && $msg->related_id === (string) $own->getKey() && $own->whatsappMessages()->pluck('body')->all() === ['Bruno ficticio: os cuento las mejoras por aquí']);
        $stranger = $this->partnerWhatsApp($session, '34699000777@c.us', 'Hola, ¿tenéis pisos?');
        $this->check('WhatsApp de un socio con GHL configurado: no se llama a GoHighLevel', collect(Http::recorded())->reject(fn (array $p) => str_starts_with($p[0]->url(), 'http://waha.prueba:3000/'))->isEmpty());
        $this->check('WhatsApp de quien no es socio: sigue yendo a «por vincular», como siempre', Communication::query()->where('provider_id', $stranger['payload']['id'])
            ->where('status', Communication::UNLINKED)->where('source', '!=', WeeklyReports::SOURCE)->exists());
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
    }

    private function travel(string $madrid): void
    {
        $at = CarbonImmutable::parse($madrid, WeeklyReports::TZ);
        Carbon::setTestNow($at);
        CarbonImmutable::setTestNow($at);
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
        $status = app(HttpKernel::class)->handle(Request::create($uri, 'GET'))->getStatusCode();
        Auth::logout();

        return $status;
    }

    /** @return array<string, mixed> the WAHA «message» event, delivered signed through the real webhook route */
    private function partnerWhatsApp(string $session, string $from, string $body): array
    {
        $event = ['id' => 'evt-'.Str::random(16), 'event' => 'message', 'session' => $session,
            'payload' => ['id' => 'false_'.$from.'_'.Str::upper(Str::random(20)), 'timestamp' => now()->timestamp, 'from' => $from, 'fromMe' => false, 'body' => $body, 'hasMedia' => false]];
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
