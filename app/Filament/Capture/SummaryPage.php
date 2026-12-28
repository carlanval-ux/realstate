<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Clock;
use App\Capture\Funnel;
use App\Capture\Ghl;
use App\Capture\Metrics;
use App\Capture\Models\Appointment;
use App\Capture\Models\Event;
use App\Capture\Models\Line;
use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Casafari\Spending;
use App\Filament\Casafari\PicksPeriod;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/** «Resumen»: whether it is working, what it has done and the button that stops everything. */
final class SummaryPage extends Page
{
    use InCapture;
    use PicksPeriod;

    private const GROUP = null;

    private const NEEDS = [CaptureAccess::METRICS, CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'resumen';

    /** The card whose list is seen; empty, the first that asks for somebody. */
    #[Url]
    public string $panel = '';

    public function content(Schema $schema): Schema
    {
        return $schema->components([self::banner(), Html::make(fn (): View => view('captacion::resumen', $this->data()))]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('parar')->label(__('captacion.parada.parar'))->icon('heroicon-m-stop-circle')->color('danger')
                ->visible(fn (): bool => self::may(CaptureAccess::OPERATE, CaptureAccess::CONFIGURE) && ! self::settings()->stopped())
                ->modalHeading(__('captacion.parada.parar'))->modalDescription(__('captacion.parada.parar_ayuda'))->modalSubmitActionLabel(__('captacion.parada.parar'))
                ->schema([TextInput::make('motivo')->label(__('captacion.campos.motivo'))->required()->maxLength(200)])
                ->action(fn (array $data) => self::attempt(fn () => self::settings()->stop($data['motivo']), __('captacion.parada.parada_hecha'))),
            Action::make('reanudar')->label(__('captacion.parada.reanudar'))->icon('heroicon-m-play')->color('success')->requiresConfirmation()
                ->visible(fn (): bool => self::may(CaptureAccess::CONFIGURE) && self::settings()->stopped())
                ->modalDescription(__('captacion.parada.reanudar_ayuda'))
                ->action(fn () => self::attempt(fn () => self::settings()->resume(), __('captacion.parada.reanudada_hecha'))),
        ];
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $t = fn (string $key, array $r = []): string => __('captacion.resumen.'.$key, $r);
        $team = self::team();
        $today = now(Clock::TZ)->startOfDay()->utc();
        $month = now(Clock::TZ)->startOfMonth()->utc();
        $metrics = new Metrics($team, $month, now());
        $settings = self::settings();
        $all = fn () => Opportunity::query()->where('team_id', $team)->where('prueba', false);
        $sent = fn (string ...$states): int => Message::query()->where('team_id', $team)->where('direccion', 'out')->whereIn('estado', $states)->where('enviado_en', '>=', $today)->count();
        $line = Line::query()->where('team_id', $team)->first();
        $details = self::may(CaptureAccess::OPERATE);
        $states = $all()->toBase()->selectRaw('estado, count(*) as n')->groupBy('estado')->pluck('n', 'estado');
        $next = Appointment::query()->where('team_id', $team)->where('estado', 'confirmada')->where('empieza_en', '>=', now());
        $wrong = Event::query()->where('team_id', $team)->whereIn('tipo', ['error', 'bloqueo'])->where('created_at', '>=', now()->subWeek())->count();
        $counts = ['incidencias' => $wrong, 'revision' => $all()->where('revision', true)->count(), 'permiso' => $all()->whereIn('estado', ['elegible', 'pendiente_permiso'])->count(), 'citas' => $next->count(),
            'nuevos' => $all()->where('created_at', '>=', $today)->count(), 'mensajes' => $sent(...Message::SENT), 'captados' => $metrics->count('captado')];
        $notes = ['incidencias' => $t('incidencias_nota'), 'revision' => $t('revision_nota'), 'permiso' => $t('elegibles_nota', ['n' => $all()->where('estado', 'autorizado')->count()]), 'citas' => $t('citas_nota', ['n' => $metrics->count('cita_realizada')]),
            'nuevos' => $t('hoy_nota', ['n' => $metrics->count('detectado')]), 'mensajes' => $t('mensajes_nota', ['n' => $sent('simulado')]), 'captados' => $t('captados_nota')];
        $names = ['permiso' => 'elegibles', 'nuevos' => 'hoy'];
        $cards = [];
        foreach ($counts as $key => $n) {
            $cards[] = ['clave' => $key, 'etiqueta' => $t($names[$key] ?? $key), 'valor' => $n, 'nota' => $notes[$key], 'ojo' => $n > 0 && in_array($key, ['incidencias', 'revision', 'permiso'], true)];
        }
        $cards[] = ['clave' => 'actividad', 'etiqueta' => $t('actividad'), 'valor' => Event::query()->where('team_id', $team)->where('created_at', '>=', $today)->count(), 'nota' => $t('actividad_nota')];
        $first = array_key_first(array_filter(array_intersect_key($counts, ['incidencias' => 1, 'revision' => 1, 'permiso' => 1, 'citas' => 1, 'nuevos' => 1]))) ?? 'actividad';
        $panel = in_array($this->panel, array_column($cards, 'clave'), true) ? $this->panel : $first;
        $period = $this->period();
        $before = $period->previous();
        [$now, $old] = [new Metrics($team, $period->from->utc(), $period->to->utc()), new Metrics($team, $before->from->utc(), $before->to->utc())];

        return [
            'details' => $details, 'cards' => $details ? $cards : array_values(array_filter($cards, fn (array $card): bool => ! in_array($card['clave'], ['incidencias', 'actividad'], true))),
            'panel' => $panel, 'title' => $t($names[$panel] ?? $panel), 'rows' => $details ? self::rows($panel, $team, $today, $month) : collect(), 'link' => $details ? self::link($panel) : null,
            'control' => $now->control(), 'period' => $period, 'charts' => array_map(fn (string $measure, string $state): array => ['titulo' => __('captacion.estadisticas.'.$measure), 'valores' => $now->series($state, $period), 'antes' => $old->series($state, $before), 'alto' => '180px'], ['detectados', 'citas'], ['detectado', 'cita_concertada']),
            'parts' => [
                [$t('partes.analisis'), $settings->get('analisis') ? 'si' : 'no', $t($settings->get('analisis') ? 'encendido' : 'apagado')],
                [$t('partes.comunicacion'), $settings->get('comunicacion') ? 'si' : 'no', $settings->get('comunicacion') ? $t($settings->get('simulacion') ? 'simulando' : 'encendido') : $t('apagado')],
                [$t('partes.whatsapp'), $line === null || $line->status === 'SIN_CREAR' ? 'no' : ($line->ready() ? 'si' : 'mal'), $line === null || $line->status === 'SIN_CREAR' ? $t('sin_vincular') : ($line->suspendida_en !== null ? Event::why($line->suspendida_motivo) : __('captacion.linea.estados.'.$line->status))],
                ['GoHighLevel', Ghl::on($settings) ? 'si' : 'no', $t(Ghl::on($settings) ? 'encendido' : 'apagado')],
                ['CASAFARI', 'si', $t('casafari', ['gasto' => Spending::euros(Spending::spent('mensual'))])],
            ],
            'funnel' => collect(Funnel::BOARD)->map(fn (string $state): array => [__('captacion.estados.'.$state), (int) ($states[$state] ?? 0)])->all(),
        ];
    }

    /** What a card stands for, one by one. @return Collection<int, mixed> */
    private static function rows(string $panel, int $team, mixed $today, mixed $month): Collection
    {
        $events = fn () => Event::query()->where('team_id', $team)->with(['opportunity', 'user'])->latest('id')->limit(12);
        $these = Opportunity::query()->where('team_id', $team)->where('prueba', false)->with('lead')->limit(12);

        return match ($panel) {
            'incidencias' => $events()->whereIn('tipo', ['error', 'bloqueo'])->where('created_at', '>=', now()->subWeek())->get(),
            'actividad' => $events()->whereNotIn('tipo', ['error', 'bloqueo'])->get(),
            'citas' => Appointment::query()->where('team_id', $team)->where('estado', 'confirmada')->where('empieza_en', '>=', now())->with(['opportunity.lead', 'user'])->orderBy('empieza_en')->limit(12)->get(),
            'mensajes' => Message::query()->where('team_id', $team)->where('direccion', 'out')->whereIn('estado', [...Message::SENT, 'simulado'])->where('enviado_en', '>=', $today)->with('opportunity')->latest('enviado_en')->limit(12)->get(),
            'revision' => $these->where('revision', true)->latest('id')->get(),
            'permiso' => $these->whereIn('estado', ['elegible', 'pendiente_permiso'])->latest('estado_en')->get(),
            'captados' => $these->where('estado', 'captado')->where('estado_en', '>=', $month)->latest('estado_en')->get(),
            default => $these->where('created_at', '>=', $today)->latest('id')->get(),
        };
    }

    /** All of them, in the funnel. */
    private static function link(string $panel): ?string
    {
        $filters = match ($panel) {
            'revision' => ['revision' => ['value' => 1]],
            'permiso' => ['estado' => ['values' => ['elegible', 'pendiente_permiso']]],
            'captados' => ['estado' => ['values' => ['captado']]],
            'nuevos' => ['estado' => ['values' => []]],
            default => null,
        };

        return match (true) {
            $filters !== null => FunnelPage::getUrl(['vista' => 'lista', 'filters' => $filters]),
            $panel === 'citas' => FunnelPage::getUrl(['vista' => 'citas']),
            default => null,
        };
    }
}
