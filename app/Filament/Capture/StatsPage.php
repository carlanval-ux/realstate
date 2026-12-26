<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Clock;
use App\Capture\Funnel;
use App\Capture\Metrics;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;

/** «Estadísticas»: what came out of it in a time, by profile, area, campaign and person, and what each result cost. */
final class StatsPage extends Page
{
    use InCapture;

    private const GROUP = null;

    private const NEEDS = [CaptureAccess::METRICS, CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    public const PERIODS = ['semana', 'mes', 'trimestre', 'ano'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'estadisticas';

    #[Url]
    public string $periodo = 'mes';

    public function content(Schema $schema): Schema
    {
        return $schema->components([Html::make(fn (): View => view('captacion::estadisticas', $this->figures()))]);
    }

    /** @return array<string, mixed> */
    private function figures(): array
    {
        $t = fn (string $key, array $r = []): string => __('captacion.estadisticas.'.$key, $r);
        $from = now(Clock::TZ)->startOfDay();
        $from = match ($this->periodo) {
            'semana' => $from->subDays(6), 'trimestre' => $from->subMonths(3), 'ano' => $from->subYear(), default => $from->subMonth()
        };
        $m = new Metrics(self::team(), $from->utc(), now());
        $cost = $m->cost();
        $fees = $m->fees();
        $won = $m->count('captado');
        $met = $m->count('cita_realizada');
        $each = fn (int $n): string => $n > 0 ? Metrics::euros($cost['total'] / $n) : '—';

        return [
            'period' => in_array($this->periodo, self::PERIODS, true) ? $this->periodo : 'mes',
            'periods' => collect(self::PERIODS)->mapWithKeys(fn (string $p): array => [$p => $t('periodos.'.$p)])->all(),
            'cards' => [
                [$t('detectados'), $m->count('detectado'), $t('detectados_nota', ['n' => $m->valid()])], [$t('elegibles'), $m->count('elegible'), $t('elegibles_nota')],
                [$t('contactados'), $m->count('contactado'), $t('contactados_nota')], [$t('respuestas'), $m->count('respuesta'), $t('conversaciones', ['n' => $m->count('conversacion')])],
                [$t('citas'), $m->count('cita_concertada'), $t('citas_nota', ['n' => $met])], [$t('captados'), $won, $t('captados_nota')],
                [$t('tasa_respuesta'), Metrics::percent($m->rate('respuesta', 'contactado')), $t('tasa_respuesta_nota')], [$t('tasa_cualificacion'), Metrics::percent($m->rate('cualificado', 'conversacion')), $t('tasa_cualificacion_nota')],
                [$t('tasa_citas'), Metrics::percent($m->rate('cita_concertada', 'contactado')), $t('tasa_citas_nota')], [$t('tasa_asistencia'), Metrics::percent($m->rate('cita_realizada', ['cita_realizada', 'cita_fallida'])), $t('tasa_asistencia_nota')],
                [$t('coste'), Metrics::euros($cost['total']), $t('coste_nota', ['casafari' => Metrics::euros($cost['casafari']), 'otros' => Metrics::euros($cost['otros'])])],
                [$t('por_cita'), $each($met), $t('por_captado', ['c' => $each($m->count('cita_concertada')), 'n' => $each($won)])],
                [$t('honorarios'), $fees > 0 ? Metrics::euros($fees) : '—', $fees > 0 ? $t('rentabilidad', ['n' => Metrics::euros($fees - $cost['total'])]) : $t('honorarios_nota')],
            ],
            'funnel' => collect(['detectado', 'elegible', 'autorizado', 'contactado', 'conversacion', 'cita', 'negociacion', 'captado'])->map(fn (string $s): array => [__('captacion.estados.'.$s), $m->count($s === 'cita' ? 'cita_concertada' : $s)])->all(),
            'aside' => collect(Funnel::ASIDE)->map(fn (string $s): array => [__('captacion.estados.'.$s), $m->count($s)])->all(),
            'tables' => collect(['perfil', 'zona', 'campana', 'argumentario', ...(self::may(CaptureAccess::OPERATE, CaptureAccess::CONFIGURE) ? ['comercial'] : [])])->mapWithKeys(fn (string $by): array => [$t('por.'.$by) => $m->by($by)])->all(),
        ];
    }
}
