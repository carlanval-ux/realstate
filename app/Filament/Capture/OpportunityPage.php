<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use Filament\Actions\ActionGroup;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;

/** One opportunity: the advert, whether its owner may be written to, the conversation, the appointments and what happened. */
final class OpportunityPage extends Page
{
    use InCapture;
    use OnOpportunity;

    private const GROUP = null;

    private const NEEDS = [CaptureAccess::SALES, CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    protected static ?string $slug = 'embudo/{oportunidad}';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $oportunidad = 0;

    public function mount(int|string $oportunidad): void
    {
        $this->oportunidad = (int) $oportunidad;
        $this->on();
    }

    public function getTitle(): string
    {
        return $this->on()->reference().' · '.($this->on()->town() ?? __('captacion.campos.sin_municipio'));
    }

    public function getSubheading(): ?string
    {
        return $this->on()->lead?->titulo;
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [FunnelPage::getUrl() => FunnelPage::getNavigationLabel(), $this->on()->reference()];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Html::make(function (): View {
            $on = $this->on()->load(['lead', 'servicio', 'campaign', 'responsable', 'permisoPor', 'messages.text', 'appointments.user', 'firma.signers']);

            return view('captacion::ficha', ['on' => $on, 'messages' => $on->messages->where('direccion', '!=', 'int')->sortBy('id'), 'events' => $on->events()->with('user')->latest('id')->limit(40)->get(), 'appointments' => $on->appointments->sortByDesc('empieza_en')]);
        })]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->revisarAction(), $this->aclararAction(), $this->permisoAction(), $this->resultadoAction(), $this->propuestaEnviadaAction(), $this->formularioAction(), $this->borradorAction(), $this->encargoAction(), $this->reintentarEncargoAction(),
            ActionGroup::make([$this->moverAction(), $this->escribirAction(), $this->citaAction(), $this->asignarAction(), $this->datosAction(), $this->retirarPermisoAction(), $this->bajaAction()])
                ->label(__('captacion.acciones.mas'))->dropdownWidth(Width::ExtraSmall)->button()->color('gray')->icon('heroicon-m-chevron-down'),
        ];
    }
}
