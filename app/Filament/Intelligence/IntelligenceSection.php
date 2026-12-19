<?php

declare(strict_types=1);

namespace App\Filament\Intelligence;

use App\Intelligence\Data\Models\Study;
use App\Intelligence\IntelligenceAccess;
use App\Intelligence\Studies\StudyFlow;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\HtmlString;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * «Inteligencia» on the property's «Detalles» tab (#192): «Valorar», «Estudio de mercado» and «Análisis de inversión»
 * start a study from the file's saved data (PropertySubject) and open it; the studies of the property are listed with
 * their state. Only for whoever may see the module in the property's team; the buttons need permission to create.
 */
final class IntelligenceSection
{
    public const TYPES = ['valoracion' => 'heroicon-o-scale', 'mercado' => 'heroicon-o-map', 'inversion' => 'heroicon-o-banknotes'];

    public static function section(): Section
    {
        return Section::make(__('inteligencia_pantallas.ficha.titulo'))->description(__('inteligencia_pantallas.ficha.ayuda'))
            ->collapsible()
            ->visible(fn (?Property $record): bool => $record !== null && IntelligenceAccess::menuVisible(auth()->user(), $record->team_id))
            ->schema([
                Text::make(fn (?Property $record): HtmlString => self::studies($record)),
                Actions::make(array_map(self::startAction(...), array_keys(self::TYPES)))->key('clarto_inteligencia'),
            ]);
    }

    public static function startAction(string $type): Action
    {
        return Action::make('clarto_ii_'.$type)->label(__('inteligencia_pantallas.ficha.'.$type))->icon(self::TYPES[$type])
            ->color($type === 'valoracion' ? 'primary' : 'gray')
            ->visible(fn (?Property $record): bool => $record !== null && IntelligenceAccess::allows(auth()->user(), $record->team_id, IntelligenceAccess::CREATE))
            ->requiresConfirmation()->modalIcon(self::TYPES[$type])
            ->modalHeading(__('inteligencia_pantallas.ficha.'.$type))->modalDescription(__('inteligencia_pantallas.ficha.'.$type.'_ayuda'))
            ->modalSubmitActionLabel(__('inteligencia_pantallas.ficha.empezar'))
            ->action(function (Property $record, Action $action) use ($type): void {
                try {
                    $study = StudyFlow::start($type, $record->team_id, auth()->user(), $record);
                } catch (AuthorizationException|DomainException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }
                $action->redirect(StudyResource::getUrl('edit', ['record' => $study]));
            });
    }

    /** The property's studies, newest first: title, type, version and state, each a link to its screen. */
    private static function studies(?Property $record): HtmlString
    {
        if ($record === null) {
            return new HtmlString('');
        }
        $studies = Study::query()->visibleTo(auth()->user())->where('team_id', $record->team_id)->where('property_id', $record->getKey())
            ->latest('id')->limit(10)->get();
        if ($studies->isEmpty()) {
            return new HtmlString('<p class="text-sm text-gray-500">'.e(__('inteligencia_pantallas.ficha.sin_estudios')).'</p>');
        }
        $rows = $studies->map(fn (Study $s): string => '<li style="display:flex;flex-wrap:wrap;align-items:center;gap:.5rem;padding:.2rem 0">'
            .'<a class="font-medium text-primary-600 underline" href="'.e(StudyResource::getUrl('edit', ['record' => $s])).'">'.e((string) $s->titulo).'</a>'
            .'<span class="text-xs text-gray-500">'.e(__('inteligencia.tipos.'.$s->tipo)).' · v'.(int) $s->version.' · '.e($s->updated_at?->format('d/m/Y')).'</span>'
            .StudyReport::stateBadge((string) $s->estado).'</li>')->implode('');

        return new HtmlString('<ul class="text-sm">'.$rows.'</ul>');
    }
}
