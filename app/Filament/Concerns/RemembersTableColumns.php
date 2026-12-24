<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Remembers, per person, which columns of a list are shown and in what order. Filament keeps them in the session, which
 * is lost on logout and not shared between computers; here the saved choice feeds that session on opening the page.
 * For ListRecords pages (they inherit Filament's column manager, so parent:: is Filament's).
 *
 * ponytail: plain columns only; a list with ColumnGroup needs its groups saved too.
 */
trait RemembersTableColumns
{
    #[Unexposed]
    public function initTableColumnManager(): void
    {
        if (blank($this->tableColumns)) {
            $this->restoreTableLayout();
        }

        parent::initTableColumnManager();
    }

    /** @param  array<int, array<string, mixed>>|null  $state */
    #[Exposed]
    public function applyTableColumnManager(?array $state = null, bool $wasReordered = false): void
    {
        parent::applyTableColumnManager($state, $wasReordered);

        if (filled($state)) {
            $this->saveTableLayout();
        }
    }

    #[Exposed]
    public function resetTableColumnManager(): void
    {
        parent::resetTableColumnManager();

        $this->tableLayout()->delete();
    }

    private function restoreTableLayout(): void
    {
        $saved = json_decode((string) $this->tableLayout()->value('layout'), true);
        if (! is_array($saved)) {   // never chosen, or reset from another computer
            session()->forget([$this->getTableColumnsSessionKey(), $this->getHasReorderedTableColumnsSessionKey()]);

            return;
        }

        $default = collect($this->getDefaultTableColumnState())->keyBy('name');
        $shown = array_intersect_key((array) ($saved['columns'] ?? []), $default->all());   // columns that no longer exist drop out
        $columns = collect($shown)->map(fn (mixed $isToggled, string $name): array => [...$default[$name], 'isToggled' => (bool) $isToggled])
            ->concat($default->diffKeys($shown)->values());   // new ones, as they come by default

        session()->put($this->getTableColumnsSessionKey(), $columns->values()->all());
        session()->put($this->getHasReorderedTableColumnsSessionKey(), (bool) ($saved['reordered'] ?? false));
    }

    private function saveTableLayout(): void
    {
        $known = array_column($this->getDefaultTableColumnState(), 'name');
        $columns = collect($this->tableColumns)->whereIn('name', $known)->mapWithKeys(fn (array $c): array => [$c['name'] => (bool) $c['isToggled']])->all();

        DB::table('clarto_table_layouts')->updateOrInsert(['user_id' => auth()->id(), 'list' => static::class], [
            'layout' => json_encode(['reordered' => (bool) session()->get($this->getHasReorderedTableColumnsSessionKey()), 'columns' => $columns]),
            'updated_at' => now(),
        ]);
    }

    private function tableLayout(): Builder
    {
        return DB::table('clarto_table_layouts')->where('user_id', auth()->id())->where('list', static::class);
    }
}
