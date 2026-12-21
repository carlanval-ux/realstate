<?php

declare(strict_types=1);

use App\Filament\Pages\WeeklyReportHistoryPage;
use App\Models\AiSetting;
use App\Models\User;
use App\WeeklyReport\WeeklyAgreement;
use App\WeeklyReport\WeeklyHistory;
use App\WeeklyReport\WeeklyReport;
use App\WeeklyReport\WeeklySettings;
use App\WeeklyReport\WeeklyUpdate;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Organizations\Models\Team;
use Livewire\Livewire;

/* «Informe semanal» → «Históricos»: the past weeks read only, filters, who sees them and the search with and without AI. */

const HIST_QUESTION = '¿Quién se encargaba de la web de traslados?';

/** A fictitious company: Ana (Comercial) and Bruno (Alquileres), three weeks kept and one with nothing sent. */
function historyCompany(string $name = 'Ficticia', array $partners = ['Ana Ficticia' => 'Comercial', 'Bruno Ficticio' => 'Alquileres']): array
{
    $user = fn (string $n): User => User::withoutEvents(fn () => User::query()->forceCreate(['name' => $n, 'email' => 'prueba-'.bin2hex(random_bytes(4)).'@example.com', 'password' => 'x', 'locale' => 'es']));
    $team = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $user('Titular '.$name)->id, 'name' => $name, 'personal_team' => false]));
    $users = [];
    $list = [];
    foreach ($partners as $n => $area) {
        $users[$n] = $user($n);
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $users[$n]->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
        $list[] = ['user_id' => $users[$n]->id, 'area' => $area, 'whatsapp' => null, 'idioma' => null];
    }
    WeeklySettings::forTeam($team->id)->forceFill(['partners' => $list])->save();

    return [$team, ...array_values($users)];
}

/** @return array{0: Team, 1: User, 2: User} */
function historyData(): array
{
    [$team, $ana, $bruno] = historyCompany();
    $sent = ['status' => 'enviado', 'submitted_at' => now(), 'team_id' => $team->id];
    WeeklyUpdate::query()->create($sent + ['week' => '2026-11-30', 'user_id' => $ana->id, 'area' => 'Comercial', 'content' => [
        'previstos' => [['texto' => 'Terminar la web de traslados del aeropuerto']],
        'datos' => 'Llamar al 600 123 456 o a ana@example.com',
    ]]);
    WeeklyUpdate::query()->create(['status' => 'pendiente', 'team_id' => $team->id, 'week' => '2026-11-30', 'user_id' => $bruno->id, 'area' => 'Alquileres']);
    WeeklyReport::query()->create(['team_id' => $team->id, 'week' => '2026-11-30', 'status' => 'enviado', 'sent_at' => '2026-12-01 10:00:00',
        'summary' => '- Comercial — Ana Ficticia: Terminar la web de traslados del aeropuerto', 'body' => '## Comercial — Ana Ficticia']);
    WeeklyUpdate::query()->create($sent + ['week' => '2026-12-07', 'user_id' => $bruno->id, 'area' => 'Alquileres', 'content' => ['previstos' => [['texto' => 'Renovar el contrato del local ficticio']]]]);
    WeeklyAgreement::query()->create(['team_id' => $team->id, 'week' => '2026-12-14', 'what' => 'Revisar la tarifa del garaje ficticio', 'user_id' => $bruno->id, 'status' => 'pendiente']);
    WeeklyUpdate::query()->create(['status' => 'pendiente', 'team_id' => $team->id, 'week' => '2026-12-21', 'user_id' => $ana->id, 'area' => 'Comercial']);

    // Another company, same words: never seen from the first one.
    [$other, $carla] = historyCompany('Otra', ['Carla Otra' => 'Comercial']);
    WeeklyUpdate::query()->create(['status' => 'enviado', 'submitted_at' => now(), 'team_id' => $other->id, 'week' => '2026-11-30', 'user_id' => $carla->id,
        'area' => 'Comercial', 'content' => ['previstos' => [['texto' => 'La web de traslados de la otra empresa']]]]);

    return [$team, $ana, $bruno];
}

function historyAi(bool $on): void
{
    AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => $on ? 'sk-or-prueba' : null, 'writing_model' => 'prueba/modelo:free',
        'paid_fallback_model' => 'prueba/de-pago', 'paid_fallback_authorized' => true])->save();
}

/** @param  Closure(string): string  $reply  the AI's answer, from what it was sent */
function historyFakeAi(Closure $reply): void
{
    Http::fake(['openrouter.ai/*' => fn (Request $r) => Http::response(['choices' => [['message' => ['content' => $reply((string) $r->data()['messages'][1]['content'])]]]]),
        '*' => Http::response([], 404)]);
}

/** The token the AI got for whoever wrote [R1]. */
function historyToken(string $sent): string
{
    preg_match('/\[R1\][^\n]*? · (\[\[P\d+\]\]) ·/u', $sent, $m);

    return $m[1] ?? '?';
}

it('lists the weeks kept, newest first, with their report state and who sent, and filters by dates and partner', function (): void {
    [$team, $ana, $bruno] = historyData();

    $weeks = WeeklyHistory::weeks($team->id);

    expect(array_keys($weeks))->toBe(['2026-12-14', '2026-12-07', '2026-11-30'])   // 21/12: only a pending row, nothing kept
        ->and($weeks['2026-11-30'])->toMatchArray(['estado' => 'enviado', 'enviado' => '01/12/2026 11:00', 'socios' => 'Ana Ficticia', 'informe' => true])
        ->and($weeks['2026-12-07'])->toMatchArray(['estado' => 'sin_informe', 'enviado' => null, 'socios' => 'Bruno Ficticio', 'informe' => false])
        ->and($weeks['2026-12-14']['socios'])->toBe('')
        ->and(array_keys(WeeklyHistory::weeks($team->id, '2026-12-03', '2026-12-09')))->toBe(['2026-12-07'])   // any day of the week
        ->and(array_keys(WeeklyHistory::weeks($team->id, from: '2026-12-08')))->toBe(['2026-12-14', '2026-12-07'])
        ->and(array_keys(WeeklyHistory::weeks($team->id, userId: $bruno->id)))->toBe(['2026-12-07'])
        ->and(WeeklyHistory::authors($team->id))->toBe([$ana->id => 'Ana Ficticia', $bruno->id => 'Bruno Ficticio']);
});

it('shows the page only to who sees the weekly report of that company, and only its data', function (): void {
    [$team, $ana, $bruno] = historyData();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    expect(Filament::getPanel('admin')->getPages())->toContain(WeeklyReportHistoryPage::class);

    test()->actingAs($ana);
    Filament::setTenant($team);
    Livewire::test(WeeklyReportHistoryPage::class)->assertOk()
        ->assertSee('Semana del 30/11/2026')->assertSee('Semana del 14/12/2026')->assertSee('Ana Ficticia')->assertDontSee('Carla Otra')
        ->filterTable('socio', $bruno->id)->assertSee('Semana del 07/12/2026')->assertDontSee('Semana del 30/11/2026');
    Livewire::withQueryParams(['semana' => '2026-12-02'])->test(WeeklyReportHistoryPage::class)->assertOk()
        ->assertSet('semana', '2026-11-30')->assertSee('Terminar la web de traslados del aeropuerto')->assertDontSee('La web de traslados de la otra empresa');

    $carla = User::query()->where('name', 'Carla Otra')->sole();   // a partner, but of the other company
    test()->actingAs($carla);
    Filament::setTenant($team);
    expect(WeeklyReportHistoryPage::canAccess())->toBeFalse();
    Livewire::test(WeeklyReportHistoryPage::class)->assertForbidden();
});

it('searches without AI: the matching points with their week and partner, never another company, and says when nothing matches', function (): void {
    [$team] = historyData();
    historyAi(false);
    Http::fake();

    $found = WeeklyHistory::ask($team->id, HIST_QUESTION);

    expect($found['ia'])->toBeFalse()->and($found['motivo'])->toBe('sin_ia')->and($found['respuesta'])->toBeNull()
        ->and(Http::recorded())->toHaveCount(0)
        ->and($found['resultados'][0])->toMatchArray(['ref' => 'R1', 'week' => '2026-11-30', 'socio' => 'Ana Ficticia', 'origen' => 'aportacion', 'texto' => 'Terminar la web de traslados del aeropuerto'])
        ->and(collect($found['resultados'])->pluck('texto')->implode("\n"))->not->toContain('otra empresa')
        ->and(collect($found['resultados'])->pluck('origen')->all())->toContain('informe')
        ->and(WeeklyHistory::ask($team->id, '¿Quién llevaba la piscina municipal?'))->toBe(['respuesta' => null, 'resultados' => [], 'ia' => false, 'motivo' => null])
        ->and(WeeklyHistory::keywords(HIST_QUESTION))->toBe(['encargaba', 'web', 'traslado']);
});

it('lets the AI order and answer with the records it was given, masked, and puts the names back', function (): void {
    [$team] = historyData();
    historyAi(true);
    historyFakeAi(fn (string $sent): string => (string) json_encode(['respuesta' => 'Se encargaba '.historyToken($sent).', semana del 30/11/2026 [R1].', 'citas' => ['R1']], JSON_UNESCAPED_UNICODE));

    $found = WeeklyHistory::ask($team->id, HIST_QUESTION.' Ana o 600 123 456');

    $prompt = (string) json_encode(Http::recorded()[0][0]->data()['messages'], JSON_UNESCAPED_UNICODE);
    expect($found['ia'])->toBeTrue()->and($found['motivo'])->toBeNull()
        ->and(Http::recorded())->toHaveCount(1)->and(Http::recorded()[0][0]->data()['model'])->toBe('prueba/modelo:free')
        ->and($prompt)->not->toContain('Ana')->not->toContain('Bruno')->not->toContain('600 123 456')->not->toContain('ana@example.com')
        ->toContain('[[P')->toContain('[R1]')
        ->and($found['respuesta'])->toBe('Se encargaba Ana Ficticia, semana del 30/11/2026 [R1].')
        ->and($found['resultados'])->toHaveCount(1)->and($found['resultados'][0]['socio'])->toBe('Ana Ficticia');
});

it('discards an AI answer that cites a record it was not given, an unknown person or a figure that is not there', function (Closure $reply, string $why): void {
    [$team] = historyData();
    historyAi(true);
    historyFakeAi($reply);

    $found = WeeklyHistory::ask($team->id, HIST_QUESTION);

    expect($found['ia'])->toBeFalse()->and($found['motivo'])->toBe($why)->and($found['respuesta'])->toBeNull()
        ->and($found['resultados'][0]['texto'])->toBe('Terminar la web de traslados del aeropuerto');
})->with([
    'cita inventada' => [fn (): Closure => fn (string $s): string => (string) json_encode(['respuesta' => 'Lo llevaba '.historyToken($s).' [R1].', 'citas' => ['R1', 'R99']]), 'invalida'],
    'cita inventada en el texto' => [fn (): Closure => fn (string $s): string => (string) json_encode(['respuesta' => 'Lo llevaba '.historyToken($s).' [R42].', 'citas' => ['R1']]), 'invalida'],
    'persona desconocida' => [fn (): Closure => fn (string $s): string => (string) json_encode(['respuesta' => 'Lo llevaba [[P77]] [R1].', 'citas' => ['R1']]), 'invalida'],
    'cifra inventada' => [fn (): Closure => fn (string $s): string => (string) json_encode(['respuesta' => 'Costaba 315 € [R1].', 'citas' => ['R1']]), 'invalida'],
    'sin citas' => [fn (): Closure => fn (string $s): string => (string) json_encode(['respuesta' => 'No lo sé.', 'citas' => []]), 'invalida'],
    'no es JSON' => [fn (): Closure => fn (string $s): string => 'Lo siento, no puedo.', 'invalida'],
]);

it('shows the plain results when the AI is down, after one attempt and never with the paid model', function (): void {
    [$team] = historyData();
    historyAi(true);
    Http::fake(['openrouter.ai/*' => Http::response(['error' => ['message' => 'caída (prueba)']], 429), '*' => Http::response([], 404)]);

    $found = WeeklyHistory::ask($team->id, HIST_QUESTION);

    expect($found['motivo'])->toBe('fallo')->and($found['resultados'])->not->toBeEmpty()
        ->and(Http::recorded())->toHaveCount(1)->and(Http::recorded()[0][0]->data()['model'])->toBe('prueba/modelo:free');
});
