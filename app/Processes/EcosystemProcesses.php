<?php

declare(strict_types=1);

namespace App\Processes;

use App\Processes\Models\Area;
use App\Processes\Models\Position;
use App\Processes\Models\Process;
use App\Processes\Models\ProcessMapEntry;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Loads, idempotently, the area «ECOSISTEMA DEL DESPACHO — ROSABAL / CLARTO» and its 14 processes
 * (database/data/procesos-ecosistema.json) into a company. Everything is a DRAFT: nothing is published (publishing real
 * procedures needs the owner's four-eyes), no owner or approver is assigned and no person is created, so the processes
 * show up in «Responsables sin asignar». Existing areas, positions, codes and map entries are left as they are.
 */
final class EcosystemProcesses
{
    /** Process.category is a fixed enum; the named category is an Area. */
    private const TEMPLATE_BY_CATEGORY = ['comercial' => 'comercial', 'operativo' => 'servicio_profesional', 'administrativo' => 'administrativo', 'soporte' => 'soporte_personas', 'financiero' => 'financiero'];

    /** @return array{area: bool, positions: int, map: int, processes: list<string>} */
    public static function load(Team $team): array
    {
        $teamId = $team->getKey();
        $data = json_decode((string) file_get_contents(database_path('data/procesos-ecosistema.json')), true, flags: JSON_THROW_ON_ERROR);
        $result = ['area' => false, 'positions' => 0, 'map' => 0, 'processes' => []];

        return DB::transaction(function () use ($teamId, $data, $result): array {
            $a = $data['area'];
            $area = Area::query()->firstOrCreate(['team_id' => $teamId, 'code' => $a['code']], [
                'name' => $a['name'], 'business_line' => $a['business_line'], 'proposal' => true, 'sort' => $a['sort'], 'description' => $a['description'],
            ]);
            $result['area'] = $area->wasRecentlyCreated;
            foreach ($data['positions'] as $i => $p) {
                $position = Position::query()->firstOrCreate(['team_id' => $teamId, 'key' => $p['key']], [
                    'area_id' => $area->getKey(), 'name' => $p['name'], 'proposal' => true, 'sort' => ($i + 1) * 10, 'description' => $a['description'],
                ]);
                $result['positions'] += (int) $position->wasRecentlyCreated;
            }
            $positions = Position::query()->where('team_id', $teamId)->pluck('id', 'key');

            foreach ($data['processes'] as $x) {
                if (Process::query()->where('team_id', $teamId)->where('code', $x['code'])->exists()) {
                    continue;
                }
                $template = self::TEMPLATE_BY_CATEGORY[$x['category']];
                $entry = ProcessMapEntry::query()->firstOrNew(['team_id' => $teamId, 'key' => $x['code']]);
                if (! $entry->exists) {
                    $entry->fill(['title' => $x['title'], 'area_code' => $area->code, 'category' => $x['category'], 'business_line' => $x['business_line'], 'kind' => 'completo',
                        'owner_position_key' => null, 'executing_position_keys' => $x['positions'], 'trigger' => $x['trigger'], 'liberu_refs' => [], 'tarmio_kinds' => null,
                        'priority' => 2, 'template_key' => $template, 'status' => 'a_validar']);
                    $entry->save();
                    $result['map']++;
                }
                $process = Process::query()->create([
                    'team_id' => $teamId, 'code' => $x['code'], 'area_id' => $area->getKey(), 'category' => $x['category'], 'business_line' => $x['business_line'],
                    'kind' => 'completo', 'status' => 'borrador', 'owner_user_id' => null, 'approver_user_id' => null, 'visibility' => 'empresa',
                    'ai_excluded' => false, 'template_key' => $template, 'map_entry_id' => $entry->getKey(), 'created_by' => null,
                ]);
                $entry->forceFill(['process_id' => $process->getKey()])->save();
                $process->positions()->sync(array_map(fn (string $k): int => (int) $positions[$k], $x['positions']));

                $prefix = strtolower(str_replace('-', '', $x['code']));
                $stepKey = fn (int $n): string => $prefix.'p'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
                $decisionKey = fn (int $n): string => $prefix.'d'.$n;
                $goto = fn (string $g): string => str_starts_with($g, 'step:') ? 'step:'.$stepKey((int) substr($g, 5)) : $g;
                $steps = array_map(fn (array $s, int $i): array => [
                    'key' => $stepKey($i + 1), 'title' => $s['title'], 'actor_position_id' => isset($s['actor']) ? (int) $positions[$s['actor']] : null,
                    'actor_label' => $s['actor_label'] ?? null, 'action' => $s['action'], 'done_when' => $s['done_when'], 'evidence' => null, 'deadline' => $s['deadline'],
                    'work_link' => $s['work_link'], 'tarmio_kind' => null, 'decision_key' => isset($s['decision']) ? $decisionKey((int) $s['decision']) : null, 'blocks' => [],
                ], $x['steps'], array_keys($x['steps']));
                $decisions = array_map(fn (array $d, int $i): array => [
                    'key' => $decisionKey($i + 1), 'question' => $d['question'], 'decider_position_id' => isset($d['decider']) ? (int) $positions[$d['decider']] : null,
                    'options' => array_map(fn (array $o): array => [...$o, 'goto' => $goto($o['goto'])], $d['options']),
                ], $x['decisions'], array_keys($x['decisions']));
                $version = $process->versions()->create([
                    'team_id' => $teamId, 'status' => 'borrador', 'title' => $x['title'], 'created_by' => null,
                    ...array_intersect_key($x, array_flip(['summary', 'objective', 'expected_result', 'trigger', 'requirements', 'required_data', 'exceptions', 'escalation',
                        'tools', 'evidences', 'deadlines', 'kpis', 'related', 'diagram_mermaid', 'keywords'])),
                    'steps' => $steps, 'decisions' => $decisions, 'no_decisions' => $decisions === [],
                    'blocks' => [
                        ['type' => 'callout', 'data' => ['tone' => 'info', 'markdown' => '**Automatizaciones.** '.$x['automatizaciones']]],
                        ['type' => 'callout', 'data' => ['tone' => 'importante', 'markdown' => '**Estado real.** '.$x['estado']]],
                    ],
                    'change_summary' => 'Borrador inicial del ecosistema del despacho; pendiente de responsables, aprobación y validación jurídica.',
                ]);
                Processes::event($process, $version, null, 'creado', 'ECO', ['code' => $x['code']]);
                $result['processes'][] = $x['code'];
            }

            return $result;
        });
    }
}
