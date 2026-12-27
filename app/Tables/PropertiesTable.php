<?php

namespace App\Tables;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Presentation of the admin property list. The columns and actions still come
 * from the published module; this decides what is shown first and applies the
 * property policy to the actions that change a property.
 */
class PropertiesTable extends Table
{
    /** The remaining columns are available from the column manager. */
    private const array VISIBLE_COLUMNS = ['title', 'address', 'photo', 'property_type', 'deal_type', 'status', 'price', 'bedrooms'];

    /** These do not change the property. Edit and delete already follow the policy. */
    private const array UNCHECKED_ACTIONS = ['edit', 'delete', 'favorite', 'similar', 'tax_estimate'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->stackedOnMobile();
    }

    public function columns(array $components): static
    {
        [$title, $others] = collect($components)
            ->partition(fn ($component): bool => $component instanceof Column && $component->getName() === 'title');

        // The title identifies the row, so it comes before the photo.
        $components = [...$title, ...$others];

        foreach ($components as $component) {
            if ($component instanceof Column) {
                $this->prepareColumn($component);
            }
        }

        return parent::columns($components);
    }

    public function recordActions(array|ActionGroup $actions, mixed $position = null): static
    {
        if (is_array($actions)) {
            foreach ($actions as $action) {
                if ($action instanceof Action && ! in_array($action->getName(), self::UNCHECKED_ACTIONS, true)) {
                    $action->authorize('update');
                }
            }

            [$edit, $others] = collect($actions)->partition(fn ($action): bool => $action instanceof EditAction);
            $actions = [...$edit, ActionGroup::make($others->all())];
        }

        return parent::recordActions($actions, $position);
    }

    private function prepareColumn(Column $column): void
    {
        $name = $column->getName();

        if ($name !== 'title') {
            $column->toggleable(isToggledHiddenByDefault: ! in_array($name, self::VISIBLE_COLUMNS, true));
        }

        if ($column instanceof ImageColumn) {
            $column->visibleFrom('sm');
        }

        // One link per row: every cell used to be a separate tab stop, and the empty ones had no name.
        $column->disabledClick(match ($name) {
            'title' => fn (Model $record): bool => blank($record->getAttribute('title')),
            'address' => fn (Model $record): bool => filled($record->getAttribute('title')),
            default => true,
        });
    }
}
