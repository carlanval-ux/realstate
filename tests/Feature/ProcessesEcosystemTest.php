<?php

use App\Models\User;
use App\Processes\MermaidSvg;
use App\Processes\Models\Area;
use App\Processes\Models\Position;
use App\Processes\Models\Process;
use App\Processes\Models\ProcessMapEntry;
use App\Processes\Models\ProcessVersion;
use App\Processes\ProcessAccess;
use App\Processes\ProcessDemo;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;

function ecoTeam(): Team
{
    return Team::factory()->create(['user_id' => User::factory()->create()->id]);
}

function ecoLoad(Team $team): void
{
    test()->artisan('clarto:procesos-ecosistema', ['--team' => $team->id])->assertSuccessful();
}

it('loads the 14 ecosystem processes as unpublished drafts under the named area', function () {
    $team = ecoTeam();
    ecoLoad($team);

    $area = Area::query()->where('team_id', $team->id)->where('code', 'ECO')->firstOrFail();
    expect($area->name)->toBe('ECOSISTEMA DEL DESPACHO — ROSABAL / CLARTO')
        ->and($area->business_line)->toBeIn(Area::BUSINESS_LINES)
        ->and($area->proposal)->toBeTrue();

    $processes = Process::query()->where('team_id', $team->id)->orderBy('code')->get();
    expect($processes)->toHaveCount(14)
        ->and($processes->pluck('code')->all())->toBe(array_map(fn (int $n): string => sprintf('ECO-%02d', $n), range(1, 14)));

    foreach ($processes as $process) {
        $version = $process->versions()->sole();
        expect($process->area_id)->toBe($area->id)
            ->and($process->category)->toBeIn(Process::CATEGORIES)
            ->and($process->status)->toBe('borrador')
            ->and($process->current_version_id)->toBeNull()
            ->and($process->owner_user_id)->toBeNull()
            ->and($process->approver_user_id)->toBeNull()
            ->and($version->status)->toBe('borrador')
            ->and(count($version->steps))->toBeGreaterThan(2)
            ->and($version->exceptions)->not->toBeEmpty()
            ->and($version->tools)->not->toBeEmpty()
            ->and($version->escalation)->not->toBeEmpty()
            ->and($version->related)->not->toBeEmpty();
        // Every step has a responsible position or label, a completion criterion and a deadline; decisions point at real steps.
        $keys = array_column($version->steps, 'key');
        foreach ($version->steps as $step) {
            expect(filled($step['actor_position_id']) || filled($step['actor_label']))->toBeTrue()
                ->and($step['done_when'])->not->toBeEmpty()
                ->and($step['deadline'])->not->toBeEmpty();
        }
        foreach ($version->decisions as $decision) {
            foreach ($decision['options'] as $option) {
                expect($option['goto'] === 'end' || in_array(substr($option['goto'], 5), $keys, true))->toBeTrue();
            }
        }
        expect($process->ownerMissing())->toBeTrue();
    }

    expect(ProcessMapEntry::query()->where('team_id', $team->id)->whereNotNull('process_id')->count())->toBe(14)
        ->and(Position::query()->where('team_id', $team->id)->count())->toBe(3);
});

it('renders every ecosystem diagram as SVG', function () {
    $team = ecoTeam();
    ecoLoad($team);

    foreach (ProcessVersion::query()->where('team_id', $team->id)->get() as $version) {
        expect(MermaidSvg::render($version->diagram_mermaid))->toStartWith('<svg', "diagram of {$version->title}");
    }
});

it('is idempotent on a second run', function () {
    $team = ecoTeam();
    ecoLoad($team);
    ecoLoad($team);

    expect(Process::query()->where('team_id', $team->id)->count())->toBe(14)
        ->and(ProcessVersion::query()->where('team_id', $team->id)->count())->toBe(14)
        ->and(Area::query()->where('team_id', $team->id)->where('code', 'ECO')->count())->toBe(1)
        ->and(Position::query()->where('team_id', $team->id)->count())->toBe(3)
        ->and(ProcessMapEntry::query()->where('team_id', $team->id)->count())->toBe(14);
});

it('does not leak between companies', function () {
    $a = ecoTeam();
    $b = ecoTeam();
    ecoLoad($a);

    expect(Process::query()->where('team_id', $b->id)->count())->toBe(0)
        ->and(Area::query()->where('team_id', $b->id)->count())->toBe(0);

    ecoLoad($b);
    expect(Process::query()->where('team_id', $a->id)->count())->toBe(14)
        ->and(Process::query()->where('team_id', $b->id)->count())->toBe(14)
        ->and(Process::query()->where('team_id', $a->id)->pluck('area_id')->intersect(Process::query()->where('team_id', $b->id)->pluck('area_id')))->toBeEmpty();
});

it('keeps drafts hidden from staff without drafting rights and visible to a manager', function () {
    $team = ecoTeam();
    ecoLoad($team);
    $version = Process::query()->where('team_id', $team->id)->where('code', 'ECO-03')->firstOrFail()->versions()->sole();

    $staff = User::factory()->create();
    DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $staff->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
    ProcessDemo::role($staff, $team->id, 'staff', [ProcessAccess::VIEW]);

    $manager = User::factory()->create();
    DB::table('team_user')->insert(['team_id' => $team->id, 'user_id' => $manager->id, 'role' => 'editor', 'created_at' => now(), 'updated_at' => now()]);
    ProcessDemo::role($manager, $team->id, 'procesos_eco_aprobador', [ProcessAccess::APPROVE]);

    expect(ProcessAccess::isStaff($staff, $team->id))->toBeTrue()
        ->and(ProcessAccess::has($staff, $team->id, [ProcessAccess::AUTHOR]))->toBeFalse()
        ->and(ProcessAccess::canView($staff, $version))->toBeFalse()
        ->and(ProcessAccess::visibleQuery($staff, $team->id)->count())->toBe(0)
        ->and(ProcessAccess::canView($manager, $version))->toBeTrue();
});
