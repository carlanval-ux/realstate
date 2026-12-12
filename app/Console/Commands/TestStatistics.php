<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Collaborator;
use App\Filament\Statistics\StatisticsPage;
use App\Filament\Statistics\Widgets\ByCollaboratorChart;
use App\Filament\Statistics\Widgets\ByResponsibleChart;
use App\Filament\Statistics\Widgets\FeesChart;
use App\Filament\Statistics\Widgets\KpiOverview;
use App\Filament\Statistics\Widgets\MonthlyChart;
use App\Filament\Statistics\Widgets\PendingKpis;
use App\InboundMail\InboundMail;
use App\Models\DealClosing;
use App\Models\User;
use App\Statistics\KpiFilters;
use App\Statistics\Kpis;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Filament\Schemas\Components\Actions;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty;
use Livewire\Livewire;
use Throwable;

/**
 * «Estadísticas» with a fictitious company: two people, two collaborators, six properties, mandates, status changes,
 * a rental contract, «Cierre de la operación» (arras lost, deed, rental contract, fees) and e-mails with their replies,
 * on known dates; every KPI and every filter is checked against the
 * figure worked out by hand. Nothing is kept (rolled back).
 *
 *   php artisan clarto:estadisticas-prueba
 */
final class TestStatistics extends Command
{
    protected $signature = 'clarto:estadisticas-prueba';

    protected $description = 'Test the statistics and KPIs page with fictitious data (database rolled back)';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        app()->setLocale('es');
        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
            auth()->guard('web')->logout();
        }
        $this->line(sprintf('RESULT: %d passed, %d failed (fictitious data; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $tag = Str::upper(Str::random(5));
        $staff = User::query()->findOrFail(Team::query()->oldest()->firstOrFail()->user_id);
        $user = fn (string $name): int => (int) DB::table('users')->insertGetId(['name' => "{$name} Ficticia {$tag}", 'email' => Str::lower("{$name}.{$tag}@example.test"),
            'password' => bcrypt(Str::random(20)), 'created_at' => now(), 'updated_at' => now()]);
        $ana = $user('Ana');
        $bruno = $user('Bruno');
        $teamId = (int) DB::table('teams')->insertGetId(['user_id' => $ana, 'name' => "Inmobiliaria Ficticia {$tag}", 'personal_team' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('team_user')->insert(['team_id' => $teamId, 'user_id' => $bruno, 'created_at' => now(), 'updated_at' => now()]);
        $otherTeam = (int) DB::table('teams')->insertGetId(['user_id' => $bruno, 'name' => "Otra Ficticia {$tag}", 'personal_team' => false, 'created_at' => now(), 'updated_at' => now()]);

        $regionId = (int) DB::table('real_estate_regions')->insertGetId(['name' => "Región Ficticia {$tag}", 'slug' => Str::lower("region-{$tag}"), 'created_at' => now(), 'updated_at' => now()]);
        $city = fn (string $name): int => (int) DB::table('real_estate_cities')->insertGetId(['region_id' => $regionId, 'name' => "{$name} {$tag}", 'slug' => Str::slug("{$name}-{$tag}"), 'created_at' => now(), 'updated_at' => now()]);
        $norte = $city('Villanorte');
        $sur = $city('Villasur');

        // Collaborators: Red (Ana is in charge of it), Luz (Bruno).
        $collaborator = fn (string $name, int $owner): int => (int) Collaborator::query()->create(['team_id' => $teamId, 'kind' => 'empresa', 'name' => "{$name} Ficticia {$tag} SL",
            'email' => Str::lower("{$name}.{$tag}@example.test"), 'locale' => 'es', 'owner_id' => $owner, 'status' => Collaborator::ACTIVE, 'created_by' => $owner])->getKey();
        $red = $collaborator('Red', $ana);
        $luz = $collaborator('Luz', $bruno);

        $property = function (string $title, string $created, array $attributes, int $team = 0) use ($teamId, $ana, $tag): int {
            $p = Property::query()->create($attributes + ['team_id' => $team ?: $teamId, 'created_by' => $ana, 'title' => "{$title} ficticio {$tag}", 'address' => "Calle Ficticia {$title}",
                'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 100000]);
            DB::table('real_estate_properties')->where('id', $p->getKey())->update(['created_at' => $created, 'updated_at' => $created]);

            return (int) $p->getKey();
        };
        // Every property has its agent, so the panel's responsible rule (agent first) and the fallback one agree.
        // P1: sale, contributed by Red, Ana's, exclusive, mandate signed 15/01; arras 20/02 lost 01/03, arras again 10/03, deed 10/04.
        $p1 = $property('P1', '2026-01-10 09:00:00', ['city_id' => $norte, 'agent_id' => $ana, 'status' => 'under_offer']);
        // P2: sale, house, Bruno's; marked sold on 21/02 but put back on sale on 25/02 → not sold.
        $p2 = $property('P2', '2026-02-01 09:00:00', ['city_id' => $sur, 'property_type' => 'house', 'agent_id' => $bruno]);
        // P3: rental, Bruno's, let on 11/02 → 10 days from registration.
        $p3 = $property('P3', '2026-02-01 09:00:00', ['city_id' => $norte, 'deal_type' => 'rent', 'agent_id' => $bruno]);
        // P4: rental, Ana's, contract in Alquileres on 21/03 → 20 days.
        $p4 = $property('P4', '2026-03-01 09:00:00', ['city_id' => $sur, 'deal_type' => 'rent', 'agent_id' => $ana]);
        // P5: contributed by Luz in May (outside the main range).
        $p5 = $property('P5', '2026-05-05 09:00:00', ['city_id' => $norte, 'agent_id' => $bruno]);
        // P6: another company's sold property: never counts.
        $p6 = $property('P6', '2026-02-01 09:00:00', [], $otherTeam);

        foreach ([[$red, $p1, '2026-01-10 09:00:00'], [$luz, $p5, '2026-05-05 09:00:00']] as [$c, $p, $at]) {
            DB::table('clarto_collaborator_properties')->insert(['team_id' => $teamId, 'collaborator_id' => $c, 'property_id' => $p, 'relation' => 'aportado', 'assigned_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        }
        DB::table('clarto_property_terms')->insert(['team_id' => $teamId, 'property_id' => $p1, 'sale_mandate' => 'exclusiva', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('clarto_property_terms')->insert(['team_id' => $teamId, 'property_id' => $p2, 'sale_mandate' => 'sin_exclusiva', 'created_at' => now(), 'updated_at' => now()]);

        // Signatures: the owner contract for P1 counts; a cancelled one, a fictitious template and a collaboration agreement do not.
        $template = fn (string $key, bool $fictitious): int => (int) DB::table('clarto_form_templates')->insertGetId(['key' => "{$key}", 'version' => 99, 'name' => "Plantilla {$key} {$tag}",
            'status' => 'activo', 'roles' => '[]', 'fields' => '[]', 'fictitious' => $fictitious, 'created_at' => now(), 'updated_at' => now()]);
        $owner = $template('contrato-propietario', false);
        $fake = $template('prueba-hoja-de-encargo', true);
        $agreement = $template('acuerdo-colaboracion-inmobiliaria-persona-fisica', false);
        $sign = fn (int $form, string $key, string $status, ?string $completed, ?int $propertyId) => DB::table('clarto_signature_requests')->insert(['team_id' => $teamId,
            'form_template_id' => $form, 'template_key' => $key, 'title' => "Firma ficticia {$tag}", 'driver' => 'simulado', 'status' => $status, 'property_id' => $propertyId,
            'created_by' => $ana, 'sent_at' => $completed, 'completed_at' => $completed, 'created_at' => now(), 'updated_at' => now()]);
        $sign($owner, 'contrato-propietario', 'completada', '2026-01-15 09:00:00', $p1);
        $sign($owner, 'contrato-propietario', 'anulada', null, $p2);
        $sign($fake, 'prueba-hoja-de-encargo', 'completada', '2026-02-10 09:00:00', $p2);
        $sign($agreement, 'acuerdo-colaboracion-inmobiliaria-persona-fisica', 'completada', '2026-02-10 09:00:00', null);

        $status = fn (int $propertyId, string $from, string $to, string $at, int $team = 0) => DB::table('real_estate_property_history')->insert(['property_id' => $propertyId,
            'team_id' => $team ?: $teamId, 'actor_id' => $ana, 'event' => 'status_changed', 'changes' => json_encode(['from' => $from, 'to' => $to]), 'created_at' => $at, 'updated_at' => $at]);
        $status($p1, 'available', 'under_offer', '2026-02-20 09:00:00');
        $status($p2, 'available', 'sold', '2026-02-21 09:00:00');
        $status($p2, 'sold', 'available', '2026-02-25 09:00:00');
        $status($p3, 'available', 'let', '2026-02-11 09:00:00');
        $status($p6, 'available', 'sold', '2026-02-11 09:00:00', $otherTeam);

        // Closings. P1: the first buyer pays arras and fees (6.000 + 3.000 €) on 20/02 and loses them on 01/03: CLARTO refunds
        // 3.000 € to the owner and P1 is back on sale; a second buyer pays arras on 10/03 (3.000 + 2.500 €), deed on 10/04 at 95.000 €.
        // P3: rental contract on 11/02 at 750 €/month (listed at 800), fees 750 + 375 €.
        $closing = fn (int $propertyId, string $operation, array $values) => DealClosing::query()->create($values + ['team_id' => $teamId, 'property_id' => $propertyId,
            'operation' => $operation, 'listed_price' => 100000, 'created_by' => $ana]);
        $first = $closing($p1, DealClosing::SALE, ['deposit_on' => '2026-02-20', 'fee_owner' => 6000, 'fee_buyer' => 3000]);
        $this->same('arras perdidas: se propone devolver el 50 % de lo que pagó la propiedad', 3000.0, DealClosing::suggestedRefund($first));
        Carbon::setTestNow('2026-03-01 09:00:00');
        $first->forfeit(CarbonImmutable::parse('2026-03-01'), 3000, $ana);
        Carbon::setTestNow();
        $back = DB::table('real_estate_property_history')->where('property_id', $p1)->where('event', 'status_changed')->orderByDesc('id')->first();
        $this->check('arras perdidas: el inmueble vuelve a «Disponible» y queda en su historial', Property::query()->find($p1)?->getRawOriginal('status') === 'available'
            && json_decode((string) $back?->changes, true) === ['from' => 'under_offer', 'to' => 'available'] && str_starts_with((string) $back?->created_at, '2026-03-01'),
            json_encode([Property::query()->find($p1)?->getRawOriginal('status'), $back]));
        $this->check('arras perdidas: el intento queda guardado y deja de ser el cierre en curso', DealClosing::current(Property::query()->findOrFail($p1)) === null
            && DealClosing::query()->whereKey($first->getKey())->value('forfeited_on') !== null);
        // Clause 2.3, resale: CLARTO kept 3.000 € of the owner's 6.000 €, so the next sale charges the owner 3.000 € (the buyer's fees are not touched).
        $p1Model = Property::query()->findOrFail($p1);
        $this->same('reventa: honorarios de la propiedad 6.000 − 3.000 ya conservados = 3.000 por cobrar', ['full' => 6000.0, 'kept' => 3000.0, 'due' => 3000.0],
            DealClosing::resaleOwnerFee($p1Model));
        $this->same('reventa: lo que se propone cobrar a la propiedad (para «Pasar a albarán»)', 3000.0, DealClosing::proposedOwnerFee($p1Model));
        $saleMandate = $template('encargo-venta', false);
        $sign($saleMandate, 'encargo-venta', 'completada', '2026-02-01 09:00:00', $p1);
        $this->same('reventa: un encargo de venta firmado antes de las arras perdidas es el mismo encargo: sigue el descuento', 3000.0, DealClosing::resaleOwnerFee($p1Model)['due'] ?? null);
        $sign($saleMandate, 'encargo-venta-juridica', 'completada', '2026-03-05 09:00:00', $p1);
        $this->same('reventa: con un encargo de venta nuevo firmado después de las arras perdidas, no hay descuento', null, DealClosing::resaleOwnerFee($p1Model));
        DB::table('clarto_signature_requests')->where('form_template_id', $saleMandate)->delete();
        $status($p1, 'available', 'under_offer', '2026-03-10 09:00:00');
        $status($p1, 'under_offer', 'sold', '2026-04-10 09:00:00');
        $closing($p1, DealClosing::SALE, ['deposit_on' => '2026-03-10', 'completion_on' => '2026-04-10', 'final_price' => 95000, 'fee_owner' => DealClosing::proposedOwnerFee($p1Model), 'fee_buyer' => 2500]);
        $this->same('reventa: con la segunda venta en curso, se cobra lo de ese cierre y ya no se propone descuento', [3000.0, null], [DealClosing::proposedOwnerFee($p1Model), DealClosing::resaleOwnerFee($p1Model)]);
        $closing($p3, DealClosing::RENT, ['completion_on' => '2026-02-11', 'listed_price' => 800, 'final_price' => 750, 'fee_owner' => 750, 'fee_buyer' => 375]);

        $unit = (int) DB::table('clarto_rent_units')->insertGetId(['team_id' => $teamId, 'property_id' => $p4, 'kind' => 'vivienda', 'name' => "Vivienda {$tag}", 'created_at' => now(), 'updated_at' => now()]);
        $occupancy = fn (string $module, string $status) => (int) DB::table('clarto_rent_occupancies')->insertGetId(['team_id' => $teamId, 'property_id' => $p4, 'unit_id' => $unit,
            'module' => $module, 'kind' => 'contrato', 'status' => $status, 'planned_start' => '2026-04-01', 'planned_end' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$occupancy('tradicional', 'confirmada'), '2026-03-21'], [$occupancy('tradicional', 'cancelada'), '2026-03-05'], [$occupancy('vacacional', 'confirmada'), '2026-03-03']] as [$o, $on]) {
            DB::table('clarto_rent_events')->insert(['team_id' => $teamId, 'occupancy_id' => $o, 'type' => 'alta', 'occurred_on' => $on, 'user_id' => $ana, 'created_at' => now()]);
        }

        // E-mails: Ana answers M1 in 3 h, Bruno M2 in 24 h, M3 (assigned to Bruno) unanswered, M4 automatic.
        $mail = function (string $received, bool $auto = false, ?int $assigned = null) use ($teamId, $tag): int {
            return (int) DB::table('clarto_inbound_mails')->insertGetId(['team_id' => $teamId, 'message_hash' => Str::random(40), 'subject' => "Consulta ficticia {$tag}",
                'from_email' => 'cliente.ficticio@example.test', 'sent_at' => $received, 'status' => 'entrada', 'is_auto' => $auto, 'assigned_to' => $assigned, 'created_at' => $received, 'updated_at' => $received]);
        };
        $reply = fn (int $mailId, int $by, string $at, string $state = 'enviado') => DB::table('clarto_communications')->insert(['team_id' => $teamId, 'direction' => 'out',
            'channel' => 'email', 'body' => 'Respuesta ficticia', 'status' => $state, 'idempotency_key' => Str::random(32), 'user_id' => $by, 'sent_at' => $at, 'source' => 'correo',
            'related_type' => (new InboundMail)->getMorphClass(), 'related_id' => (string) $mailId, 'created_at' => $at, 'updated_at' => $at]);
        $m1 = $mail('2026-02-01 10:00:00');
        $reply($m1, $ana, '2026-02-01 13:00:00');
        $reply($m1, $bruno, '2026-02-01 18:00:00');   // a second reply does not change the first-reply time
        $m2 = $mail('2026-02-02 10:00:00');
        $reply($m2, $bruno, '2026-02-02 11:00:00', 'error');   // failed: not a reply
        $reply($m2, $bruno, '2026-02-03 10:00:00');
        $mail('2026-02-04 10:00:00', false, $bruno);
        $auto = $mail('2026-02-05 10:00:00', true);
        $reply($auto, $ana, '2026-02-05 10:01:00');

        $range = ['desde' => '2026-01-01', 'hasta' => '2026-04-30'];
        $kpi = fn (array $filters = []): array => Kpis::summary(KpiFilters::fromPage($teamId, $range + $filters));

        // 1. Whole company, January–April.
        $all = $kpi();
        $this->same('altas: P1–P4 (P5 cae fuera, P6 es de otra empresa)', 4, $all['altas']);
        $this->same('aportados por colaboradores: P1 (P5 es de mayo)', 1, $all['aportados']);
        $this->same('captados en exclusiva: P1', 1, $all['exclusiva']);
        $this->same('encargos firmados: solo el contrato de propietario completado (no el anulado, ni el ficticio, ni el acuerdo de colaboración)', 1, $all['encargos']);
        $this->same('vendidos: P1 (P2 volvió a «Disponible», P6 es de otra empresa)', 1, $all['vendidos']);
        $this->same('arras: las dos de P1, y una perdida', [2, 1], [$all['arras'], $all['arras_perdidas']]);
        $this->same('alquilados: P3 por estado y P4 por contrato en Alquileres', 2, $all['alquilados']);
        $this->same('tiempo medio hasta escritura: desde las arras perdidas (01/03, el encargo vuelve a contar) a la escritura (10/04) = 40 días', 40.0, $all['tiempo_venta']);
        $this->same('tiempo medio hasta arras: (36 días desde el encargo + 9 desde las arras perdidas) / 2 = 22,5', 22.5, $all['tiempo_arras']);
        $this->same('precio de cierre frente al publicado: (−5 % + −6,25 %) / 2 = −5,6 %', -5.6, $all['precio_cierre']);
        $this->same('honorarios: 9.000 − 3.000 devueltos + 5.500 + 1.125 del alquiler = 12.625 €', 12625.0, $all['honorarios']);
        $this->same('tiempo medio de alquiler: (10 + 20) / 2 = 15 días', 15.0, $all['tiempo_alquiler']);
        $this->same('respuesta a correos: (3 h + 24 h) / 2 = 13,5 h (el error y el automático no cuentan)', 13.5, $all['respuesta_correo']);
        $this->same('correos respondidos: 2 de 3 = 66,7 %', 66.7, $all['correos_respondidos']);

        // 2. Filters.
        $a = $kpi(['responsable' => $ana]);
        $this->same('responsable Ana: P1 (por su colaborador Red) y P4', [2, 1, 1, 1, 1, 20.0, 3.0, 100.0],
            [$a['altas'], $a['aportados'], $a['exclusiva'], $a['vendidos'], $a['alquilados'], $a['tiempo_alquiler'], $a['respuesta_correo'], $a['correos_respondidos']]);
        $b = $kpi(['responsable' => $bruno]);
        $this->same('responsable Bruno: P2 y P3; correo 24 h y 1 de 2 respondido (el asignado sin responder cuenta)', [2, 0, 0, 1, null, 24.0, 50.0],
            [$b['altas'], $b['aportados'], $b['vendidos'], $b['alquilados'], $b['tiempo_venta'], $b['respuesta_correo'], $b['correos_respondidos']]);
        $c = $kpi(['colaborador' => $red]);
        $this->same('colaborador Red: P1; los correos no aplican', [1, 1, 1, 1, 0, null, null], [$c['altas'], $c['aportados'], $c['encargos'], $c['vendidos'], $c['alquilados'], $c['respuesta_correo'], $c['correos_respondidos']]);
        $this->same('colaborador Luz en enero–abril: nada', 0, $kpi(['colaborador' => $luz])['aportados']);
        $r = $kpi(['operacion' => 'alquiler']);
        $this->same('operación alquiler: P3 y P4, sin ventas', [2, 0, 2, null, 15.0], [$r['altas'], $r['vendidos'], $r['alquilados'], $r['tiempo_venta'], $r['tiempo_alquiler']]);
        $v = $kpi(['operacion' => 'venta']);
        $this->same('operación venta: P1 y P2', [2, 1, 0, 1], [$v['altas'], $v['vendidos'], $v['alquilados'], $v['encargos']]);
        $this->same('municipio Villanorte: P1 y P3', [2, 1, 1], array_values(array_intersect_key($kpi(['municipio' => $norte]), array_flip(['altas', 'vendidos', 'alquilados']))));
        $h = $kpi(['tipo' => 'house']);
        $this->same('tipo casa: P2, no vendida', [1, 0], [$h['altas'], $h['vendidos']]);
        $this->same('hasta mayo: también P5 aportado por Luz', 2, Kpis::summary(KpiFilters::fromPage($teamId, ['desde' => '2026-01-01', 'hasta' => '2026-05-31']))['aportados']);
        $this->same('fechas al revés: se intercambian', 4, Kpis::summary(KpiFilters::fromPage($teamId, ['desde' => '2026-04-30', 'hasta' => '2026-01-01']))['altas']);
        $empty = Kpis::summary(KpiFilters::fromPage($teamId, ['desde' => '2025-01-01', 'hasta' => '2025-12-31']));
        $this->same('periodo sin actividad: ceros y tiempos sin datos (no se inventa nada)', [0, 0, null, null, null, null, null, null],
            [$empty['altas'], $empty['vendidos'], $empty['tiempo_venta'], $empty['tiempo_arras'], $empty['precio_cierre'], $empty['honorarios'], $empty['respuesta_correo'], $empty['correos_respondidos']]);
        $this->same('honorarios por operación: venta 11.500 €, alquiler 1.125 €', [11500.0, 1125.0], [$v['honorarios'], $r['honorarios']]);
        $this->same('honorarios en marzo: la devolución de 3.000 € resta y las arras nuevas suman (5.500)', 2500.0,
            Kpis::summary(KpiFilters::fromPage($teamId, ['desde' => '2026-03-01', 'hasta' => '2026-03-31']))['honorarios']);

        // 3. Charts.
        $monthly = Kpis::monthly(KpiFilters::fromPage($teamId, $range));
        $this->same('gráfica mensual: etiquetas de enero a abril', ['01/2026', '02/2026', '03/2026', '04/2026'], $monthly['labels']);
        $this->same('gráfica mensual: altas 1-2-1-0, arras en febrero y marzo, vendido en abril (escritura), alquilados en febrero y marzo',
            [[1, 2, 1, 0], [0, 1, 1, 0], [0, 0, 0, 1], [0, 1, 1, 0]],
            [$monthly['series']['altas'], $monthly['series']['arras'], $monthly['series']['vendidos'], $monthly['series']['alquilados']]);
        $people = Kpis::byResponsible(KpiFilters::fromPage($teamId, $range));
        $this->same('por responsable: Ana 2 altas, 1 venta y 11.500 €; Bruno 2 altas, 1 alquiler y 1.125 €', [2, 1, 11500.0, 2, 1, 1125.0],
            [$people["Ana Ficticia {$tag}"]['altas'] ?? null, $people["Ana Ficticia {$tag}"]['vendidos'] ?? null, $people["Ana Ficticia {$tag}"]['honorarios'] ?? null,
                $people["Bruno Ficticia {$tag}"]['altas'] ?? null, $people["Bruno Ficticia {$tag}"]['alquilados'] ?? null, $people["Bruno Ficticia {$tag}"]['honorarios'] ?? null]);
        $collaborators = Kpis::byCollaborator(KpiFilters::fromPage($teamId, $range));
        $this->same('por colaborador: solo Red, con 1 aportado, 1 vendido y 11.500 € de honorarios', [["Red Ficticia {$tag} SL"], 1, 1, 11500.0],
            [array_keys($collaborators), $collaborators["Red Ficticia {$tag} SL"]['aportados'] ?? null, $collaborators["Red Ficticia {$tag} SL"]['vendidos'] ?? null,
                $collaborators["Red Ficticia {$tag} SL"]['honorarios'] ?? null]);
        $this->same('filtro de responsable: solo las personas del equipo', [$ana, $bruno], array_keys(Kpis::responsibleOptions($teamId)));
        $this->same('filtro de municipio: los de sus inmuebles', [$norte, $sur], array_keys(Kpis::municipalityOptions($teamId)));

        // 4. The screen.
        $staff->forceFill(['current_team_id' => $teamId]);
        auth()->guard('web')->setUser($staff);
        auth()->shouldUse('web');
        Filament::setCurrentPanel('admin');
        Filament::setTenant(Team::query()->findOrFail($teamId), isQuiet: true);
        $this->check('la página se abre para quien tiene acceso de administración', StatisticsPage::canAccess());
        $page = Livewire::test(StatisticsPage::class)->html();
        $this->check('la página muestra el título y los filtros', str_contains($page, 'Estadísticas y KPIs') && str_contains($page, 'Persona responsable') && str_contains($page, 'Colaborador que aporta'));
        $cards = Livewire::test(KpiOverview::class, ['pageFilters' => $range])->html();
        $this->check('tarjetas: 40 días hasta escritura, −5,6 %, 12.625 €, 13,5 h de respuesta y 66,7 %', str_contains($cards, '40,0 días') && str_contains($cards, '-5,6 %')
            && str_contains($cards, '12.625 €') && str_contains($cards, '13,5 h') && str_contains($cards, '66,7 %'));
        $filtered = Livewire::test(KpiOverview::class, ['pageFilters' => $range + ['colaborador' => $red]])->html();
        $this->check('tarjetas con filtro de colaborador: el correo dice que no aplica', str_contains($filtered, 'No aplica'));
        foreach ([MonthlyChart::class, ByResponsibleChart::class, ByCollaboratorChart::class, PendingKpis::class] as $widget) {
            $html = Livewire::test($widget, ['pageFilters' => $range])->html();
            $this->check('se pinta '.class_basename($widget), $html !== '');
        }
        foreach (['responsible' => "Ana Ficticia {$tag}", 'collaborator' => "Red Ficticia {$tag} SL"] as $by => $name) {
            $html = Livewire::test(FeesChart::class, ['pageFilters' => $range, 'by' => $by])->html();
            $this->check("honorarios por {$by}: se pinta con {$name}", str_contains($html, $name));
        }
        $this->check('lista de pendientes: explica qué falta y cómo registrarlo', str_contains(Livewire::test(PendingKpis::class)->html(), 'WhatsApp'));

        // 5. «Cierre de la operación» on the property card.
        $p7 = $property('P7', '2026-06-01 09:00:00', ['agent_id' => $ana, 'price' => 200000]);
        $edit = Livewire::test(EditProperty::class, ['record' => $p7]);
        $key = $edit->instance()->getSchema('form')?->getComponent(fn (mixed $c): bool => $c instanceof Actions && str_ends_with((string) $c->getKey(), 'clarto_cierre'))?->getKey();
        $this->check('ficha: sección «Cierre de la operación», todavía vacía', $key !== null && str_contains($edit->html(), 'Cierre de la operación')
            && str_contains($edit->html(), 'Todavía no hay cierre registrado.'), (string) $key);
        $edit->call('mountAction', 'clarto_deal_closing', [], ['schemaComponent' => $key]);
        $this->same('ficha: el precio final se propone igual al publicado', 200000, (int) $edit->get('mountedActions.0.data.final_price'));
        $edit->set('mountedActions.0.data.deposit_on', '2026-06-10')->set('mountedActions.0.data.fee_owner', 6000)->set('mountedActions.0.data.fee_buyer', 3000)
            ->call('callMountedAction');
        $saved = DealClosing::query()->where('property_id', $p7)->first();
        $this->same('ficha: guarda las arras y los honorarios de cada parte, con el precio publicado de ese momento',
            ['venta', '2026-06-10', 6000.0, 3000.0, 200000.0, $staff->getKey()],
            [$saved?->operation, $saved?->deposit_on?->toDateString(), (float) $saved?->fee_owner, (float) $saved?->fee_buyer, (float) $saved?->listed_price, $saved?->created_by]);
        $edit = Livewire::test(EditProperty::class, ['record' => $p7])->call('mountAction', 'clarto_deal_forfeit', [], ['schemaComponent' => $key]);
        $this->same('ficha: «Arras perdidas» propone devolver 3.000 € (50 % de 6.000)', 3000.0, (float) $edit->get('mountedActions.0.data.owner_refund'));
        $edit->set('mountedActions.0.data.forfeited_on', now()->toDateString())->call('callMountedAction');
        $this->check('ficha: las arras perdidas quedan con su fecha y la devolución, sin borrar el intento',
            DealClosing::query()->where('property_id', $p7)->whereNotNull('forfeited_on')->where('owner_refund', 3000)->count() === 1
            && str_contains(Livewire::test(EditProperty::class, ['record' => $p7])->html(), 'Arras perdidas el '));
        $this->check('ficha: muestra el cálculo de la reventa (sin comisión pactada: los 6.000 € del primer cierre)',
            str_contains(Livewire::test(EditProperty::class, ['record' => $p7])->html(), 'Próxima venta: honorarios 6.000,00 € − 50 % ya conservado de las arras perdidas 3.000,00 € = 3.000,00 € por cobrar a la propiedad.'));
        // With the commission agreed in the mandate (4 % of 180.000 € = 7.200 €), the panel discounts from that.
        DB::table('clarto_property_terms')->insert(['team_id' => $teamId, 'property_id' => $p7, 'sale_commission_pct' => 4, 'sale_price' => 180000, 'created_at' => now(), 'updated_at' => now()]);
        $resale = Livewire::test(EditProperty::class, ['record' => $p7])->call('mountAction', 'clarto_deal_closing', [], ['schemaComponent' => $key]);
        $this->same('ficha: el cierre nuevo propone los honorarios de la propiedad ya descontados (7.200 − 3.000 = 4.200) y no toca los del comprador',
            [4200.0, null], [(float) $resale->get('mountedActions.0.data.fee_owner'), $resale->get('mountedActions.0.data.fee_buyer')]);
        $this->check('ficha: la ventana enseña el cálculo', str_contains($resale->html(), '7.200,00 € − 50 % ya conservado de las arras perdidas 3.000,00 € = 4.200,00 €'));
        $resale->set('mountedActions.0.data.deposit_on', now()->toDateString())->set('mountedActions.0.data.completion_on', now()->toDateString())
            ->set('mountedActions.0.data.final_price', 190000)->set('mountedActions.0.data.fee_buyer', 3000)->call('callMountedAction');
        $second = DealClosing::current(Property::query()->findOrFail($p7));
        $this->same('ficha: tras unas arras perdidas, el siguiente cierre es un registro nuevo con 4.200 € a la propiedad y 3.000 € al comprador (el anterior se conserva)',
            [2, 4200.0, 3000.0, 4200.0], [DealClosing::query()->where('property_id', $p7)->count(), (float) $second?->fee_owner, (float) $second?->fee_buyer,
                DealClosing::proposedOwnerFee(Property::query()->findOrFail($p7))]);
        $this->check('ficha: con el cierre nuevo registrado, el aviso del descuento desaparece', ! str_contains(Livewire::test(EditProperty::class, ['record' => $p7])->html(), 'Próxima venta'));

        // The reminder when marking «Vendido» / «Alquilado»: only when the closing is missing, never blocking.
        $notified = function (int $propertyId, string $to): bool {
            $pending = fn (?array $set = null): array => (fn () => $set === null ? $this->pendingNotifications : ($this->pendingNotifications = $set))->call(app(NotificationMailbox::class));
            $pending([]);
            Property::query()->findOrFail($propertyId)->update(['status' => $to]);

            return str_contains((string) json_encode($pending(), JSON_UNESCAPED_UNICODE), 'Rellena el cierre de la operación');
        };
        $p8 = $property('P8', '2026-06-01 09:00:00', ['agent_id' => $ana]);
        $this->check('al marcar «Vendido» sin cierre: avisa de rellenarlo (y el cambio se guarda)', $notified($p8, 'sold') && Property::query()->find($p8)?->getRawOriginal('status') === 'sold');
        $this->check('al marcar «Vendido» con la escritura ya registrada: no avisa', ! $notified($p7, 'sold'));
        $this->check('otros estados: no avisa', ! $notified($p8, 'under_offer'));
        $outsider = User::query()->findOrFail($bruno);
        auth()->guard('web')->setUser($outsider);
        $this->check('quien no tiene acceso de administración no la ve', ! StatisticsPage::canAccess());
    }

    private function same(string $label, mixed $expected, mixed $actual): void
    {
        $this->check($label, $expected === $actual, 'esperado '.json_encode($expected).', obtenido '.json_encode($actual));
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
