<?php

declare(strict_types=1);

use App\Models\AiSetting;
use App\Models\User;
use App\WeeklyReport\WeeklyReport;
use App\WeeklyReport\WeeklyReports;
use App\WeeklyReport\WeeklySettings;
use App\WeeklyReport\WeeklyUpdate;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Organizations\Models\Team;

/** A fictitious company with two partners who sent their update (Alquileres = «Socio A», Comercial = «Socio B»). */
function weeklyCompany(): Team
{
    $user = fn (string $name): User => User::withoutEvents(fn () => User::query()->forceCreate(['name' => $name, 'email' => 'prueba-'.bin2hex(random_bytes(4)).'@example.com', 'password' => 'x', 'locale' => 'es']));
    $owner = $user('Titular Ficticia');
    $team = Team::withoutEvents(fn () => Team::query()->forceCreate(['user_id' => $owner->id, 'name' => 'Ficticia', 'personal_team' => false]));
    $ana = $user('Ana Ficticia');
    $bruno = $user('Bruno Ficticio');
    foreach ([$ana, $bruno] as $u) {
        DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $u->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
    }
    WeeklySettings::forTeam($team->id)->forceFill(['partners' => [
        ['user_id' => $ana->id, 'area' => 'Comercial', 'whatsapp' => null, 'idioma' => null],
        ['user_id' => $bruno->id, 'area' => 'Alquileres', 'whatsapp' => null, 'idioma' => null],
    ]])->save();
    $sent = ['status' => 'enviado', 'submitted_at' => now(), 'team_id' => $team->id, 'week' => '2026-12-07'];
    WeeklyUpdate::query()->create($sent + ['user_id' => $ana->id, 'area' => 'Comercial', 'content' => [
        'previstos' => [['texto' => 'Firmar la reserva ficticia']], 'en_curso' => [['texto' => 'Tasación ficticia', 'fecha' => '2026-12-12']],
        'bloqueos' => [['que' => 'Nota simple ficticia', 'de_quien' => 'Bruno']], 'decisiones' => [['tema' => 'Precio del ático ficticio', 'propuesta' => '289.000 €']],
        'datos' => 'Llamar al 600 123 456 o a ana@example.com',
    ]]);
    WeeklyUpdate::query()->create($sent + ['user_id' => $bruno->id, 'area' => 'Alquileres', 'content' => ['previstos' => [['texto' => 'Renovar el contrato ficticio']]]]);

    return $team;
}

function weeklyAi(bool $on): void
{
    AiSetting::current()->forceFill(['provider' => 'openrouter', 'openrouter_api_key' => $on ? 'sk-or-prueba' : null, 'writing_model' => 'prueba/modelo:free',
        'paid_fallback_model' => 'prueba/de-pago', 'paid_fallback_authorized' => true])->save();
}

/** @param  string|int|Closure(array): string  $reply */
function weeklyFakeAi(string|int|Closure $reply): void
{
    Http::fake(['openrouter.ai/*' => function (Request $r) use ($reply) {
        $text = $reply instanceof Closure ? $reply($r->data()) : $reply;

        return is_int($text) ? Http::response(['error' => ['message' => 'caída (prueba)']], $text)
            : Http::response(['choices' => [['message' => ['content' => $text]]]]);
    }, '*' => Http::response([], 404)]);
}

function weeklyGoodReport(string $extra = ''): string
{
    return (string) json_encode([
        'pendientes' => [['socio' => 'Socio B', 'texto' => 'Tasación ficticia, prevista para el 12/12/2026']],
        'dependencias' => [['socio' => 'Socio B', 'texto' => 'Nota simple ficticia', 'de_quien' => 'Socio A']],
        'plan' => [['socio' => 'Socio A', 'texto' => 'Renovar el contrato ficticio'], ['socio' => 'Socio B', 'texto' => 'Firmar la reserva ficticia']],
        'desarrollo' => [
            ['socio' => 'Socio A', 'puntos' => ['Socio A renueva el contrato ficticio.']],
            ['socio' => 'Socio B', 'puntos' => ['Necesita de Socio A la nota simple ficticia.', 'Propone 289.000 € para el ático ficticio.'.$extra, 'Contacto: [[D1]].']],
        ],
    ], JSON_UNESCAPED_UNICODE);
}

it('writes both parts with the AI, without names, e-mails or phones, and puts the names back', function (): void {
    $team = weeklyCompany();
    weeklyAi(true);
    weeklyFakeAi(weeklyGoodReport());

    $draft = WeeklyReports::aiDraft($team->id, '2026-12-07');

    $sent = Http::recorded()[0][0]->data();
    $prompt = (string) json_encode($sent['messages'], JSON_UNESCAPED_UNICODE);
    expect($draft['ia'])->toBeTrue()
        ->and(Http::recorded())->toHaveCount(1)
        ->and($sent['model'])->toBe('prueba/modelo:free')
        ->and($prompt)->not->toContain('Ana')->not->toContain('Bruno')->not->toContain('600 123 456')->not->toContain('ana@example.com')
        ->toContain('Socio A')->toContain('[[D1]]')
        ->and($draft['summary'])->toContain("## Pendientes\n- Comercial — Ana Ficticia: Tasación ficticia, prevista para el 12/12/2026")
        ->toContain('- Comercial — Ana Ficticia: Nota simple ficticia → necesita: Bruno Ficticio')
        ->toContain('- Alquileres — Bruno Ficticio: Renovar el contrato ficticio')
        ->and($draft['body'])->toContain("## Comercial — Ana Ficticia\n- Necesita de Bruno Ficticio la nota simple ficticia.")
        ->toContain('Contacto: 600 123 456.')->toContain('DECISIONES PARA EL JUEVES');
});

it('rejects an AI answer with an invented figure, an unknown person or a partner left out, and uses the rules', function (string $reply): void {
    $team = weeklyCompany();
    weeklyAi(true);
    weeklyFakeAi($reply);

    $draft = WeeklyReports::aiDraft($team->id, '2026-12-07');

    expect($draft['ia'])->toBeFalse()->and($draft['motivo'])->toBe('invalida')
        ->and($draft['summary'])->toContain('- Comercial — Ana Ficticia: Tasación ficticia (prevista: 12/12/2026)')
        ->toContain('- Comercial — Ana Ficticia: Nota simple ficticia → necesita: Bruno');
})->with([
    'cifra inventada' => [weeklyGoodReport(' Y 315.000 € de reforma.')],
    'persona desconocida' => [weeklyGoodReport(' Lo revisa Persona Z.')],
    'socio fuera' => [str_replace('{"socio":"Socio A","puntos":["Socio A renueva el contrato ficticio."]},', '', weeklyGoodReport())],
    'no es JSON' => ['Lo siento, no puedo.'],
]);

it('falls back to the rules when the AI is down (one attempt, never the paid model) or not set up', function (): void {
    $team = weeklyCompany();
    weeklyAi(true);
    weeklyFakeAi(429);
    $down = WeeklyReports::aiDraft($team->id, '2026-12-07');
    expect($down['motivo'])->toBe('fallo')->and(Http::recorded())->toHaveCount(1)
        ->and(Http::recorded()[0][0]->data()['model'])->toBe('prueba/modelo:free');

    weeklyAi(false);
    weeklyFakeAi(weeklyGoodReport());
    $off = WeeklyReports::aiDraft($team->id, '2026-12-07');
    expect($off['motivo'])->toBe('sin_ia')->and(Http::recorded())->toHaveCount(0)
        ->and($off['summary'])->toContain('## Lo que se va a hacer')->and($off['body'])->toContain('## Alquileres — Bruno Ficticio');
});

it('downloads in Spanish by default and translates with the report AI, whatever the WhatsApp switch says', function (): void {
    $team = weeklyCompany();
    WeeklySettings::forTeam($team->id)->forceFill(['whatsapp_ai' => false])->save();
    $report = new WeeklyReport(['team_id' => $team->id, 'week' => '2026-12-07'] + WeeklyReports::draft($team->id, '2026-12-07'));
    weeklyAi(true);
    weeklyFakeAi(function (array $data): string {
        $in = json_decode($data['messages'][1]['content'], true);
        $tokens = fn (string $text): string => preg_match_all('/\[\[[PD]\d+\]\]/', $text, $m) ? implode(' ', array_unique($m[0])) : '';

        return (string) json_encode(['summary' => 'Pending summary '.$tokens($in['summary']), 'body' => 'Detail '.$tokens($in['body'])], JSON_UNESCAPED_UNICODE);
    });

    WeeklyReports::pdf($report);
    expect(Http::recorded())->toHaveCount(0);

    $en = WeeklyReports::pdf($report, 'en');
    expect(Http::recorded())->toHaveCount(1)
        ->and(json_encode(Http::recorded()[0][0]->data(), JSON_UNESCAPED_UNICODE))->not->toContain('Ana Ficticia')
        ->and(weeklyPdfText($en))->toContain('Ana Ficticia')->toContain('Automatic AI translation');

    weeklyAi(false);
    expect(weeklyPdfText(WeeklyReports::pdf($report, 'tr')))->toContain('Otomatik çeviri kullanılamıyor');
});

it('lists one line per point', function (): void {
    expect(WeeklyUpdate::items(['en_curso' => [['texto' => 'Tasación', 'fecha' => '2026-12-12'], ['texto' => '']]], 'en_curso', 'es'))->toBe(['Tasación (prevista: 12/12/2026)']);
});

/** The text drawn on a BrandPdf, back in UTF-8 (WinAnsi plus the Turkish letters of its /Differences). */
function weeklyPdfText(string $pdf): string
{
    $turkish = ["\x7F" => 'ı', "\x81" => 'ğ', "\x8D" => 'Ğ', "\x8F" => 'ş', "\x90" => 'Ş', "\x9D" => 'İ'];
    preg_match_all("/stream\n(.*?)\nendstream/s", $pdf, $m);
    $pages = array_filter(array_map(fn (string $s): string => (string) @gzuncompress($s), $m[1]), fn (string $s): bool => str_contains($s, ' Tj ET'));

    return implode('', array_map(fn (string $b): string => $turkish[$b] ?? (string) mb_convert_encoding($b, 'UTF-8', 'Windows-1252'), str_split(implode("\n", $pages))));
}
