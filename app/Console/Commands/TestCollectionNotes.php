<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Albaranes\Albaran;
use App\Albaranes\CollectionNote;
use App\Filament\Resources\AlbaranResource;
use App\Filament\Resources\CollectionNoteResource;
use App\Filament\Resources\CollectionNoteResource\Pages\CreateCollectionNote;
use App\Filament\Resources\CollectionNoteResource\Pages\EditCollectionNote;
use App\Filament\Resources\CollectionNoteResource\Pages\ListCollectionNotes;
use App\Filament\Statistics\Widgets\CollectionsChart;
use App\Filament\Statistics\Widgets\KpiOverview;
use App\Models\DealClosing;
use App\Models\User;
use App\Signing\Signing;
use App\Signing\SignatureRequest;
use App\Statistics\KpiFilters;
use App\Statistics\Kpis;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Livewire\Livewire;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * «Prefactura → Notas» with a fictitious company: a signed mandate creates its note once (repeated webhook), the
 * expected amount (sale, fixed rent, negotiable or missing rent: never invented), «Pasar a albarán» with the fees of
 * «Cierre de la operación», «Dar por perdida», a hand-made note, the screens and the KPIs. Nothing is kept (rolled back);
 * every HTTP call is faked (the signed-mandate WhatsApp never leaves).
 *
 *   php artisan clarto:notas-cobro-prueba
 */
final class TestCollectionNotes extends Command
{
    protected $signature = 'clarto:notas-cobro-prueba';

    protected $description = 'Test the collection notes (Prefactura) with fictitious data (database rolled back)';

    private int $pass = 0;

    private int $fail = 0;

    public function handle(): int
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync', 'whatsapp.url' => 'https://waha.prueba']);
        app()->setLocale('es');
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['id' => 'prueba'], 200)]);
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
        $staff = User::query()->findOrFail(Team::query()->oldest()->firstOrFail()->user_id);   // super admin: can open every screen
        $ana = (int) DB::table('users')->insertGetId(['name' => "Ana Ficticia {$tag}", 'email' => Str::lower("ana.{$tag}@example.test"),
            'password' => bcrypt(Str::random(20)), 'created_at' => now(), 'updated_at' => now()]);
        $teamId = (int) DB::table('teams')->insertGetId(['user_id' => $ana, 'name' => "Inmobiliaria Ficticia {$tag}", 'personal_team' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('team_user')->insert(['team_id' => $teamId, 'user_id' => $ana, 'created_at' => now(), 'updated_at' => now()]);   // a member: valid agent in the property form
        config(['clarto.responsable_venta' => $ana]);   // the head of the department is fictitious too

        $party = Party::query()->create(['team_id' => $teamId, 'created_by' => $ana, 'type' => 'vendor', 'name' => "Propietaria Ficticia {$tag}",
            'email' => Str::lower("prop.{$tag}@example.test"), 'phone' => '+34 600 000 001', 'metadata' => ['tax_id' => '12345678Z']]);
        $property = fn (string $deal, array $terms = []): Property => tap(Property::query()->create(['team_id' => $teamId, 'created_by' => $ana, 'agent_id' => $ana,
            'title' => "Piso ficticio {$deal} {$tag}", 'address' => 'Calle Ficticia 1', 'property_type' => 'apartment', 'status' => 'available', 'deal_type' => $deal, 'price' => 185000]),
            function (Property $p) use ($terms, $teamId): void {
                if ($terms !== []) {
                    DB::table('clarto_property_terms')->insert($terms + ['team_id' => $teamId, 'property_id' => $p->getKey(), 'created_at' => now(), 'updated_at' => now()]);
                }
            });
        $version = 9000;
        $template = function (string $key, bool $fictitious = false) use (&$version, $tag): int {
            return (int) DB::table('clarto_form_templates')->insertGetId(['key' => $key, 'version' => ++$version,
                'name' => "Plantilla {$key} {$tag}", 'status' => 'activo', 'roles' => '[]', 'fields' => '[]', 'fictitious' => $fictitious, 'created_at' => now(), 'updated_at' => now()]);
        };
        $signed = fn (string $key, ?Property $p, bool $fictitious = false): SignatureRequest => SignatureRequest::query()->create(['team_id' => $teamId,
            'form_template_id' => $template($key, $fictitious), 'template_key' => $key, 'title' => "Firma ficticia {$tag}", 'driver' => 'simulado', 'status' => 'completada',
            'party_id' => $party->getKey(), 'property_id' => $p?->getKey(), 'created_by' => $ana, 'sent_at' => now(), 'completed_at' => now()]);
        // The real hook: Signing::afterSigned (private), as the webhook and the paper signature call it.
        $afterSigned = fn (SignatureRequest $r) => (new ReflectionMethod(Signing::class, 'afterSigned'))->invoke(null, $r, ['submitters' => []], 'firma');
        $notesOf = fn (SignatureRequest $r) => CollectionNote::query()->where('signature_request_id', $r->getKey())->get();

        // 1. Sale mandate: 4 % of 185.000 € = 7.400 € + IVA; a repeated webhook does not create a second note.
        $sale = $property('sale', ['sale_price' => 185000, 'sale_commission_pct' => 4, 'sale_mandate' => 'exclusiva']);
        $saleRequest = $signed('encargo-venta', $sale);
        $afterSigned($saleRequest);
        $afterSigned($saleRequest);
        CollectionNote::fromSignature($saleRequest);
        $notes = $notesOf($saleRequest);
        $note = $notes->first();
        $this->same('firma de venta → una sola nota aunque el aviso llegue tres veces', 1, $notes->count());
        $this->same('nota de venta: cliente, inmueble, origen, pagador, estado y número', [$party->getKey(), $sale->getKey(), 'venta', 'propiedad', 'prevista', true],
            [(int) $note?->party_id, (int) $note?->property_id, $note?->origin, $note?->payer, $note?->status, (bool) preg_match('/^NOTA-\d{4}-\d{5}$/', (string) $note?->number)]);
        $this->same('importe de venta: 4 % de 185.000 = 7.400 € + 21 % = 8.954 €', [7400.0, 21.0, 8954.0, null],
            [(float) $note?->base_amount, (float) $note?->vat_pct, $note?->total(), $note?->amount_warning]);

        // 2. Rental mandates (natural and company person): one month of a fixed rent; negotiable or missing → empty + warning.
        $fixed = $signed('contrato-propietario-juridica', $property('rent', ['rent_mode' => 'fija', 'rent_fixed' => 850]));
        $afterSigned($fixed);
        $this->same('alquiler con renta fija: una mensualidad (850 €)', [850.0, 'alquiler'], [(float) $notesOf($fixed)->first()?->base_amount, $notesOf($fixed)->first()?->origin]);
        $notices = fn (): int => DB::table('notifications')->where('notifiable_id', $ana)->count();
        $before = $notices();
        $negotiable = $signed('contrato-propietario', $property('rent', ['rent_mode' => 'negociable', 'rent_min' => 650, 'rent_max' => 750]));
        $afterSigned($negotiable);
        $n = $notesOf($negotiable)->first();
        $this->check('renta negociable: nota sin importe y con aviso (nunca se inventa)', $n !== null && $n->base_amount === null && str_contains((string) $n->amount_warning, 'negociable'), (string) $n?->amount_warning);
        $this->same('aviso en el panel al responsable para completar el importe', 1, $notices() - $before);
        $missing = $signed('contrato-propietario', $property('rent'));
        $afterSigned($missing);
        $empty = $signed('encargo-venta-juridica', null);
        $afterSigned($empty);
        $this->check('sin datos (alquiler sin renta, venta sin inmueble): nota con importe vacío y aviso',
            $notesOf($missing)->first()?->base_amount === null && filled($notesOf($missing)->first()?->amount_warning)
            && $notesOf($empty)->first()?->base_amount === null && str_contains((string) $notesOf($empty)->first()?->amount_warning, 'comisión'));

        // 3. Other documents never create a note.
        foreach ([['consentimiento-rgpd-propietario', false], ['anexo-entrega-llaves', false], ['encargo-venta', true]] as [$key, $fictitious]) {
            $r = $signed($key, $sale, $fictitious);
            $afterSigned($r);
            $this->same("sin nota: {$key}".($fictitious ? ' (plantilla de prueba)' : ''), 0, $notesOf($r)->count());
        }

        // 4. «Pasar a albarán»: proposes the owner's fees of «Cierre de la operación» (7.000 €), else the note's.
        $this->same('propuesta sin cierre: el importe de la nota', 7400.0, $note->proposedAmount());
        DealClosing::query()->create(['team_id' => $teamId, 'property_id' => $sale->getKey(), 'operation' => 'venta', 'deposit_on' => now()->toDateString(),
            'final_price' => 180000, 'fee_owner' => 7000, 'fee_buyer' => 3000]);
        $this->same('propuesta con cierre: honorarios a la propiedad (7.000 €)', 7000.0, $note->proposedAmount());
        $albaran = $note->convertToAlbaran('Honorarios venta ficticia', 7000, 21, $ana);
        $note->refresh();
        $line = $albaran->lines()->first();
        $this->same('albarán creado: borrador, numeración ALB, cliente, inmueble y una línea de 7.000 € + 21 %',
            [Albaran::DRAFT, true, $party->getKey(), $sale->getKey(), 7000.0, 21.0, 7000.0, 8470.0],
            [$albaran->status, str_starts_with($albaran->number, 'ALB-'), (int) $albaran->party_id, (int) $albaran->property_id, (float) $line?->amount, (float) $line?->vat_pct,
                (float) $albaran->fresh()->total, $albaran->fresh()->totals()['total']]);
        $this->same('la nota queda convertida y enlazada al albarán', [CollectionNote::CONVERTED, $albaran->getKey()], [$note->status, (int) $note->albaran_id]);
        $this->throws('una nota convertida no se convierte otra vez', fn () => $note->convertToAlbaran('Otra vez', 1, 21));
        $albaran->delete();
        $this->same('borrar el albarán en borrador devuelve la nota a prevista', [CollectionNote::EXPECTED, null], [$note->fresh()->status, $note->fresh()->albaran_id]);
        $albaran = $note->fresh()->convertToAlbaran('Honorarios venta ficticia', 7000, 21, $ana);

        // 5. «Dar por perdida»: date and reason; the note is kept and closed.
        $lost = $notesOf($fixed)->first();
        $lost->markLost(now()->subDay(), 'El propietario retira el piso (ficticio)');
        $lost->refresh();
        $this->same('perdida: estado, fecha y motivo; la nota sigue existiendo', [CollectionNote::LOST, now()->subDay()->toDateString(), 'El propietario retira el piso (ficticio)', true],
            [$lost->status, $lost->lost_on?->toDateString(), $lost->lost_reason, CollectionNote::query()->whereKey($lost->getKey())->exists()]);
        $this->throws('una nota perdida no pasa a albarán', fn () => $lost->convertToAlbaran('No', 1, 21));

        // 6. The screens: list, hand-made note (buyer's fees), «Dar por perdida» and «Pasar a albarán» from the note.
        $staff->forceFill(['current_team_id' => $teamId]);
        auth()->guard('web')->setUser($staff);
        auth()->shouldUse('web');
        Filament::setCurrentPanel('admin');
        Filament::setTenant(Team::query()->findOrFail($teamId), isQuiet: true);
        $this->same('menú: Notas y Albaranes dentro de «Prefactura»', ['Prefactura', 'Prefactura', 'Notas', 10, 20],
            [CollectionNoteResource::getNavigationGroup(), AlbaranResource::getNavigationGroup(), CollectionNoteResource::getNavigationLabel(),
                CollectionNoteResource::getNavigationSort(), AlbaranResource::getNavigationSort()]);
        $groups = array_map(fn ($g) => $g instanceof \Filament\Navigation\NavigationGroup ? $g->getLabel() : (string) $g, Filament::getPanel('admin')->getNavigationGroups());
        $this->check('grupo «Prefactura» justo después de «Venta y alquiler»',
            ($i = array_search(__('filament.nav_groups.sales_lettings'), $groups, true)) !== false && ($groups[$i + 1] ?? null) === 'Prefactura', implode(' | ', $groups));
        \App\Models\WhatsAppLine::query()->create(['team_id' => $teamId, 'session' => 'prueba-'.Str::lower($tag)]);   // the client page needs the team's line
        foreach (['cliente' => [\App\Filament\Owners\Pages\ViewOwner::class, $party->getKey()],
            'inmueble' => [\Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty::class, $sale->getKey()]] as $where => [$page, $id]) {
            $html = Livewire::test($page, ['record' => $id])->html();
            $this->check("ficha del {$where}: pestaña «Prefactura» con la nota y el botón «Nueva nota»",
                str_contains($html, 'Prefactura') && str_contains($html, (string) $note->number) && str_contains($html, 'Nueva nota'));
        }
        $list = Livewire::test(ListCollectionNotes::class)->html();
        $this->check('listado de notas: muestra las previstas (la de alquiler negociable, sin importe)', str_contains($list, (string) $n->number) && str_contains($list, 'Sin importe'));

        Livewire::test(CreateCollectionNote::class)->set('data.party_id', $party->getKey())->set('data.property_id', $sale->getKey())->set('data.payer', 'comprador')
            ->set('data.concept', 'Honorarios del comprador (ficticio)')->set('data.base_amount', 3000)->call('create');
        $manual = CollectionNote::query()->where('team_id', $teamId)->where('origin', 'manual')->first();
        $this->same('nota manual: comprador, 3.000 €, del equipo, sin documento firmado', ['comprador', 3000.0, $teamId, null, CollectionNote::EXPECTED],
            [$manual?->payer, (float) $manual?->base_amount, (int) $manual?->team_id, $manual?->signature_request_id, $manual?->status]);
        $proposed = Livewire::test(EditCollectionNote::class, ['record' => $manual->getKey()])->call('mountAction', 'nota_a_albaran')->get('mountedActions.0.data.amount');
        $this->same('pasar a albarán la nota del comprador: propone los honorarios del comprador del cierre (3.000 €)', 3000.0, (float) $proposed);

        Livewire::test(EditCollectionNote::class, ['record' => $n->getKey()])->call('mountAction', 'nota_perdida')
            ->set('mountedActions.0.data.lost_reason', 'No hay inquilino (ficticio)')->call('callMountedAction');
        $this->same('«Dar por perdida» desde la nota', [CollectionNote::LOST, 'No hay inquilino (ficticio)'], [$n->fresh()->status, $n->fresh()->lost_reason]);
        $missingNote = $notesOf($missing)->first();
        Livewire::test(EditCollectionNote::class, ['record' => $missingNote->getKey()])->set('data.base_amount', 900)->call('save');
        Livewire::test(EditCollectionNote::class, ['record' => $missingNote->getKey()])->call('mountAction', 'nota_a_albaran')->call('callMountedAction');
        $missingNote->refresh();
        $this->same('completar el importe y «Pasar a albarán» desde la nota', [900.0, CollectionNote::CONVERTED, 900.0],
            [(float) $missingNote->base_amount, $missingNote->status, (float) Albaran::query()->find($missingNote->albaran_id)?->total]);

        // 7. Statistics: expected, converted and lost (€ before VAT), and per responsible person (Ana: agent of every property).
        $kpis = Kpis::summary(KpiFilters::fromPage($teamId, ['desde' => now()->subMonth()->toDateString(), 'hasta' => now()->toDateString()]));
        // Expected: manual 3.000 + venta sin inmueble 0; converted: 7.000 + 900; lost: 850 (fija) + 0 (negociable).
        $this->same('KPIs: previstos 3.000 €, convertidos 7.900 €, perdidos 850 €', [3000.0, 7900.0, 850.0],
            [$kpis['cobros_previstos'], $kpis['cobros_convertidos'], $kpis['cobros_perdidos']]);
        $people = Kpis::byResponsible(KpiFilters::fromPage($teamId, ['desde' => now()->subMonth()->toDateString(), 'hasta' => now()->toDateString()]));
        $row = $people["Ana Ficticia {$tag}"] ?? [];
        $this->same('por responsable (Ana)', [3000.0, 7900.0, 850.0], [$row['cobros_previstos'] ?? null, $row['cobros_convertidos'] ?? null, $row['cobros_perdidos'] ?? null]);
        $range = ['desde' => now()->subMonth()->toDateString(), 'hasta' => now()->toDateString()];
        $this->check('tarjetas: «Cobros previstos» 3.000 €', str_contains(Livewire::test(KpiOverview::class, ['pageFilters' => $range])->html(), '3.000 €'));
        $this->check('gráfica de cobros por responsable', str_contains(Livewire::test(CollectionsChart::class, ['pageFilters' => $range])->html(), 'Cobros por persona responsable'));
        $empty = Kpis::summary(KpiFilters::fromPage($teamId, ['desde' => '2020-01-01', 'hasta' => '2020-01-31']));
        $this->same('sin notas en el periodo: sin datos, no cero', [null, null, null], [$empty['cobros_previstos'], $empty['cobros_convertidos'], $empty['cobros_perdidos']]);

        // 8. «Honorarios del encargo de alquiler» in the property: empty = one month (default), or an amount set by hand.
        $letting = $property('rent', ['rent_mode' => 'fija', 'rent_fixed' => 850]);
        $this->same('honorarios de alquiler por defecto: 1 mensualidad (850 €), sin guardar copia de la renta', ['850.00', null],
            [$letting->clartoTerms()->first()?->rentFee(), $letting->clartoTerms()->first()?->rent_fee]);
        $form = Livewire::test(\Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource\Pages\EditProperty::class, ['record' => $letting->getKey()]);
        $this->check('ficha del inmueble: casilla «Honorarios del encargo de alquiler» con «Automático: 1 mensualidad = 850,00 €»',
            str_contains((string) $form->html(), 'Honorarios del encargo de alquiler') && str_contains((string) $form->html(), 'Automático: 1 mensualidad = 850,00 €'));
        $form->set('data.clartoTerms.rent_fee', 1200)->call('save');
        $terms = $letting->clartoTerms()->first();
        $this->same('cambiado a mano en la ficha: 1.200 € (la renta sigue en 850 €)', [true, '1200.00', '1200.00', '850.00'],
            [$form->errors()->isEmpty() ?: json_encode($form->errors()->toArray(), JSON_UNESCAPED_UNICODE), $terms?->rent_fee, $terms?->rentFee(), $terms?->rent_fixed]);
        $request = $signed('contrato-propietario', $letting);
        $afterSigned($request);
        $agreed = $notesOf($request)->first();
        $this->same('nota del alquiler con el valor cambiado: 1.200 € + IVA, sin aviso', [1200.0, 1452.0, 'Honorarios del encargo de alquiler (1.200 €)', null],
            [(float) $agreed?->base_amount, $agreed?->total(), $agreed?->concept, $agreed?->amount_warning]);
        $request = $signed('contrato-propietario', $property('rent', ['rent_mode' => 'negociable', 'rent_min' => 650, 'rent_max' => 750, 'rent_fee' => 700]));
        $afterSigned($request);
        $this->same('renta negociable con honorarios puestos a mano: la nota usa esos 700 €', 700.0, (float) $notesOf($request)->first()?->base_amount);

        // 9. Arras lost by a buyer and no new closing yet: «Pasar a albarán» proposes the resale fees less the 50 % kept
        // (DealClosing::proposedOwnerFee, PR #172: 7.400 − 3.700 = 3.700 €); without it, the note's 7.400 €.
        $resale = $property('sale', ['sale_price' => 185000, 'sale_commission_pct' => 4]);
        $request = $signed('encargo-venta', $resale);
        $afterSigned($request);
        DealClosing::query()->create(['team_id' => $teamId, 'property_id' => $resale->getKey(), 'operation' => 'venta', 'deposit_on' => now()->subDays(20)->toDateString(),
            'fee_owner' => 7400, 'forfeited_on' => now()->toDateString(), 'owner_refund' => 3700]);   // after the mandate signed above (#172 only counts arras lost since then)
        $withResale = method_exists(DealClosing::class, 'proposedOwnerFee');
        $this->same('reventa tras arras perdidas: propone '.($withResale ? 'los honorarios descontados (3.700 €, #172)' : 'el importe de la nota (7.400 €, sin #172)'),
            $withResale ? 3700.0 : 7400.0, $notesOf($request)->first()?->proposedAmount());
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS ' : 'FAIL ').$label.($ok || $detail === '' ? '' : ' → '.$detail));
    }

    private function same(string $label, mixed $expected, mixed $actual): void
    {
        $this->check($label, $expected === $actual, json_encode(['esperado' => $expected, 'obtenido' => $actual], JSON_UNESCAPED_UNICODE) ?: '');
    }

    private function throws(string $label, callable $fn): void
    {
        try {
            $fn();
            $this->check($label, false, 'no lanzó');
        } catch (RuntimeException) {
            $this->check($label, true);
        }
    }
}
