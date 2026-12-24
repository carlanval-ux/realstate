<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\CasafariException;
use App\Casafari\Spending;
use App\Casafari\Tools;
use App\Intelligence\IntelligenceAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\Width;

/** «CASAFARI › Consultas»: everything CASAFARI's API answers about Spain, each question with its price. */
final class ToolsPage extends Page
{
    use InCasafariMenu;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass-circle';

    protected static ?int $navigationSort = 15;

    protected static ?string $slug = 'inteligencia/casafari/consultas';

    protected string $view = 'casafari::herramientas';

    public static function getNavigationLabel(): string
    {
        return __('casafari_api.menu');
    }

    public function getTitle(): string
    {
        return __('casafari_api.titulo');
    }

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::COMPARABLES);
    }

    /** @param array<string, mixed> $data what the form comes written with */
    public static function urlTo(string $tool, array $data = []): string
    {
        return self::getUrl(['action' => 'consulta', 'actionArguments' => ['h' => $tool, 'datos' => $data]]);
    }

    /** The first window: the question and its price. What costs nothing is asked at once; the rest goes to the second. */
    public function consultaAction(): Action
    {
        $tool = fn (array $arguments): string => isset(Tools::all()[$arguments['h'] ?? '']) ? $arguments['h'] : abort(404);
        // The next page of an answer asks for the same thing: there is nothing to write.
        $next = fn (array $arguments): bool => array_intersect_key((array) ($arguments['datos'] ?? []), ['cursor' => 1, 'offset' => 1]) !== [];

        return Action::make('consulta')->visible(fn (): bool => self::mayRun())->slideOver()->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading(fn (array $arguments): string => Tools::name($tool($arguments)))
            ->modalDescription(fn (array $arguments): string => __('casafari_api.herramientas.'.$tool($arguments).'.1'))
            ->modalSubmitActionLabel(fn (array $arguments): string => Tools::get($tool($arguments))['tokens'] > 0 ? __('casafari.gasto.aceptar') : __('casafari_api.consultar_gratis'))
            ->fillForm(fn (array $arguments): array => $next($arguments) ? [] : ToolForm::start($tool($arguments), (array) ($arguments['datos'] ?? []), auth()->user()))
            ->schema(fn (array $arguments): array => [
                ...($next($arguments) ? [Text::make(__('casafari_api.pagina_siguiente'))] : ToolForm::fields($tool($arguments))),
                Callout::make(self::costOf($tool($arguments)))->info()
                    ->description(($tokens = Tools::get($tool($arguments))['tokens']) > 0 ? Spending::coverage($tokens) : null),
            ])
            ->action(function (array $data, array $arguments, Action $action) use ($tool, $next): void {
                $key = $tool($arguments);
                $data = $next($arguments) ? $arguments['datos'] : $data;
                try {
                    Tools::arguments($key, $data);   // what is missing is said here, before talking about money
                    if (Tools::get($key)['tokens'] === 0) {
                        abort_unless(self::mayRun(), 403);
                        $action->redirect(ReportPage::getUrl(['informe' => Tools::run($key, $data, Filament::getTenant()?->getKey(), auth()->user())]));

                        return;
                    }
                } catch (CasafariException $e) {
                    $this->refused($e);
                    $action->halt();
                }
                $this->replaceMountedAction('confirmarGasto', ['tipo' => 'herramienta', 'datos' => ['h' => $key, 'datos' => $data]]);
            });
    }

    public static function costOf(string $tool): string
    {
        $tokens = Tools::get($tool)['tokens'];

        return $tokens > 0 ? __('casafari.gasto.coste', ['precio' => Spending::price($tokens, $tokens)]) : __('casafari_api.gratis');
    }
}
