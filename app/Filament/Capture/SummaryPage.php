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
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;

/** «Resumen»: whether it is working, what it has done and the button that stops everything. */
final class SummaryPage extends Page
{
    use InCapture;

    private const GROUP = null;

    private const NEEDS = [CaptureAccess::METRICS, CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'resumen';

    public function content(Schema $schema): Schema
    {
        return $schema->components([self::banner(), Html::make(fn (): View => view('captacion::resumen', self::data()))]);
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
    private static function data(): array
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

        return [
            'cards' => [
                [$t('hoy'), $all()->where('created_at', '>=', $today)->count(), $t('hoy_nota', ['n' => $metrics->count('detectado')])],
                [$t('elegibles'), $all()->whereIn('estado', ['elegible', 'pendiente_permiso'])->count(), $t('elegibles_nota', ['n' => $all()->where('estado', 'autorizado')->count()])],
                [$t('revision'), $all()->where('revision', true)->count(), $t('revision_nota')],
                [$t('mensajes'), $sent(...Message::SENT), $t('mensajes_nota', ['n' => $sent('simulado')])],
                [$t('citas'), Appointment::query()->where('team_id', $team)->where('estado', 'confirmada')->where('empieza_en', '>=', now())->count(), $t('citas_nota', ['n' => $metrics->count('cita_realizada')])],
                [$t('captados'), $metrics->count('captado'), $t('captados_nota')],
            ],
            'parts' => [
                [$t('partes.analisis'), $settings->get('analisis') ? 'si' : 'no', $t($settings->get('analisis') ? 'encendido' : 'apagado')],
                [$t('partes.comunicacion'), $settings->get('comunicacion') ? 'si' : 'no', $settings->get('comunicacion') ? $t($settings->get('simulacion') ? 'simulando' : 'encendido') : $t('apagado')],
                [$t('partes.whatsapp'), $line === null || $line->status === 'SIN_CREAR' ? 'no' : ($line->ready() ? 'si' : 'mal'), $line === null || $line->status === 'SIN_CREAR' ? $t('sin_vincular') : ($line->suspendida_en !== null ? Event::why($line->suspendida_motivo) : __('captacion.linea.estados.'.$line->status))],
                ['GoHighLevel', Ghl::on($settings) ? 'si' : 'no', $t(Ghl::on($settings) ? 'encendido' : 'apagado')],
                ['CASAFARI', 'si', $t('casafari', ['gasto' => Spending::euros(Spending::spent('mensual'))])],
            ],
            'funnel' => collect(Funnel::BOARD)->map(fn (string $state): array => [__('captacion.estados.'.$state), $all()->where('estado', $state)->count(), $metrics->count($state === 'cita' ? 'cita_concertada' : $state)])->all(),
            'appointments' => $details ? Appointment::query()->where('team_id', $team)->where('estado', 'confirmada')->where('empieza_en', '>=', now())->with(['opportunity.lead', 'user'])->orderBy('empieza_en')->limit(6)->get() : collect(),
            'events' => $details ? Event::query()->where('team_id', $team)->whereNotIn('tipo', ['error', 'bloqueo'])->with(['opportunity', 'user'])->latest('id')->limit(8)->get() : collect(),
            'errors' => $details ? Event::query()->where('team_id', $team)->whereIn('tipo', ['error', 'bloqueo'])->where('created_at', '>=', now()->subWeek())->with('opportunity')->latest('id')->limit(8)->get() : collect(),
            'details' => $details,
        ];
    }
}
