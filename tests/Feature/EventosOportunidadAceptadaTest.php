<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->teamA = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->teamB = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    config([
        'ghl.token' => 'pit-prueba', 'ghl.location_id' => 'LOC-CLARTO', 'ghl.pipeline_id' => 'PIPE-CAPTACION',
        'ghl.api_url' => 'https://services.leadconnectorhq.com',
        'ghl.fields' => ['operacion' => 'f-op', 'municipio' => 'f-mun'],
        'eventos.kids' => [
            'kid-a' => ['secret' => 'secreto-a', 'team_id' => $this->teamA->id],
            'kid-b' => ['secret' => 'secreto-b', 'team_id' => $this->teamB->id],
        ],
    ]);
    $opp = fn (string $id, string $contact) => ['id' => $id, 'status' => 'won', 'contactId' => $contact, 'locationId' => 'LOC-CLARTO', 'pipelineId' => 'PIPE-CAPTACION',
        'customFields' => [['id' => 'f-op', 'fieldValue' => 'venta'], ['id' => 'f-mun', 'fieldValue' => 'Sagunto']]];
    $opportunities = ['OPP-EVENTO-1' => $opp('OPP-EVENTO-1', 'CON-1'), 'OPP-EVENTO-2' => $opp('OPP-EVENTO-2', 'CON-2'), 'OPP-EVENTO-3' => $opp('OPP-EVENTO-3', 'CON-FALLA')];
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($opportunities) {
        if (preg_match('#/opportunities/([A-Z0-9-]+)$#', $request->url(), $m)) {
            return isset($opportunities[$m[1]]) ? Http::response(['opportunity' => $opportunities[$m[1]]]) : Http::response([], 404);
        }
        if (preg_match('#/contacts/([A-Z0-9-]+)$#', $request->url(), $m)) {
            if ($m[1] === 'CON-FALLA') {
                return Http::response([], 500);
            }

            return Http::response(['contact' => ['id' => $m[1], 'name' => 'Propietaria Ficticia', 'email' => 'ficticia@example.com', 'phone' => '+34600000001',
                'customFields' => []]]);
        }

        return Http::response([], 404);
    });
});

function evento(array $override = [], string $opportunity = 'OPP-EVENTO-1'): array
{
    return array_replace_recursive([
        'specversion' => 'teleco.evt/1', 'id' => 'evt-'.bin2hex(random_bytes(6)), 'type' => 'opportunity.accepted', 'version' => 1, 'source' => 'ghl',
        'tenant' => '', 'hops' => 0, 'idempotency_key' => 'ghl:opp:'.$opportunity.':accepted', 'data' => ['opportunity_id' => $opportunity, 'campo_desconocido' => 'x'],
    ], $override);
}

function enviar($test, array $body, string $kid = 'kid-a', string $secret = 'secreto-a', ?int $t = null, ?string $signature = null)
{
    $raw = json_encode($body);
    $t ??= time();
    $v1 = hash_hmac('sha256', $t.'.'.$body['id'].'.'.hash('sha256', $raw), $secret);

    return $test->call('POST', '/api/v1/eventos', [], [], [], [
        'HTTP_TELECO_SIGNATURE' => $signature ?? "kid={$kid},t={$t},v1={$v1}", 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], $raw);
}

it('is off by default: 404 with no kids configured', function (): void {
    config(['eventos.kids' => []]);

    enviar($this, evento(['tenant' => (string) $this->teamA->id]))->assertNotFound();
    expect(DB::table('clarto_integration_events')->count())->toBe(0);
});

it('rejects bad signature, stale timestamp, unknown kid and tenant mismatch with the same 401', function (): void {
    $body = evento(['tenant' => (string) $this->teamA->id]);

    enviar($this, $body, secret: 'otro-secreto')->assertUnauthorized();
    enviar($this, $body, t: time() - 301)->assertUnauthorized();
    enviar($this, $body, kid: 'kid-x')->assertUnauthorized();
    enviar($this, $body, signature: 'basura')->assertUnauthorized();
    // kid-a signs a body that claims team B: a kid never opens another tenant
    $r = enviar($this, evento(['tenant' => (string) $this->teamB->id]));
    $r->assertUnauthorized();
    expect($r->json())->toBe(['message' => 'No autorizado.'])
        ->and(DB::table('clarto_integration_events')->count())->toBe(0)->and(Party::query()->count())->toBe(0);
});

it('rejects an envelope that is not a ghl opportunity.accepted v1 (422) and hops above 3', function (): void {
    $tenant = (string) $this->teamA->id;
    enviar($this, evento(['tenant' => $tenant, 'type' => 'contract.signed']))->assertStatus(422);
    enviar($this, evento(['tenant' => $tenant, 'source' => 'liberu']))->assertStatus(422);
    enviar($this, evento(['tenant' => $tenant, 'hops' => 4]))->assertStatus(422);
    enviar($this, evento(['tenant' => $tenant, 'specversion' => 'teleco.evt/2']))->assertStatus(422);
    expect(Party::query()->count())->toBe(0);
});

it('opens the pre-registration for the kid tenant and answers with technical ids only', function (): void {
    $r = enviar($this, evento(['tenant' => (string) $this->teamA->id]));

    $r->assertOk()->assertJsonPath('estado', 'procesado');
    $ids = $r->json('expediente');
    expect(array_keys($ids))->toBe(['propietario', 'inmueble', 'encargo'])
        ->and(Party::query()->find($ids['propietario'])->team_id)->toBe($this->teamA->id)
        ->and(Property::query()->find($ids['inmueble'])->team_id)->toBe($this->teamA->id)
        ->and(Instruction::query()->find($ids['encargo'])->team_id)->toBe($this->teamA->id)
        ->and($r->getContent())->not->toContain('Ficticia')->not->toContain('example.com');
});

it('absorbs a duplicate and refuses the same key with different content', function (): void {
    $body = evento(['tenant' => (string) $this->teamA->id]);
    enviar($this, $body)->assertOk();

    enviar($this, $body)->assertOk()->assertJsonPath('estado', 'duplicado');
    enviar($this, array_replace_recursive($body, ['data' => ['campo_desconocido' => 'y']]))->assertStatus(409);
    expect(Party::query()->count())->toBe(1)->and(DB::table('clarto_integration_events')->count())->toBe(1);
});

it('leaves no inbox row when GHL fails, so the retry processes', function (): void {
    $body = evento(['tenant' => (string) $this->teamA->id], 'OPP-EVENTO-3');

    enviar($this, $body)->assertStatus(503);
    expect(DB::table('clarto_integration_events')->count())->toBe(0)->and(Party::query()->count())->toBe(0);
});

it('keeps tenants apart: same GHL contact data in two teams gives two independent parties', function (): void {
    $a = enviar($this, evento(['tenant' => (string) $this->teamA->id], 'OPP-EVENTO-1'))->assertOk()->json('expediente');
    $b = enviar($this, evento(['tenant' => (string) $this->teamB->id], 'OPP-EVENTO-2'), 'kid-b', 'secreto-b')->assertOk()->json('expediente');

    expect($a['propietario'])->not->toBe($b['propietario'])
        ->and(Party::query()->find($a['propietario'])->team_id)->toBe($this->teamA->id)
        ->and(Party::query()->find($b['propietario'])->team_id)->toBe($this->teamB->id)
        ->and(Party::query()->count())->toBe(2);
});

it('does not reveal or relink an opportunity already opened in another team', function (): void {
    $a = enviar($this, evento(['tenant' => (string) $this->teamA->id]))->assertOk()->json('expediente');

    $r = enviar($this, evento(['tenant' => (string) $this->teamB->id]), 'kid-b', 'secreto-b');

    $r->assertOk()->assertJsonPath('estado', 'ignorado')->assertJsonPath('expediente', null);
    expect($r->getContent())->not->toContain((string) $a['encargo'].'"')
        ->and(Party::query()->where('team_id', $this->teamB->id)->count())->toBe(0)
        ->and(Instruction::query()->where('team_id', $this->teamB->id)->count())->toBe(0);
});

it('keeps the same idempotency key independent per tenant', function (): void {
    enviar($this, evento(['tenant' => (string) $this->teamA->id], 'OPP-EVENTO-1') + [], 'kid-a')->assertOk();
    $b = evento(['tenant' => (string) $this->teamB->id, 'idempotency_key' => 'ghl:opp:OPP-EVENTO-1:accepted'], 'OPP-EVENTO-2');

    enviar($this, $b, 'kid-b', 'secreto-b')->assertOk()->assertJsonPath('estado', 'procesado');
    expect(DB::table('clarto_integration_events')->count())->toBe(2);
});
