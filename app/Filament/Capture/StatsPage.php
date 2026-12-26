<?php

declare(strict_types=1);

namespace App\Filament\Capture;

use App\Capture\CaptureAccess;
use App\Capture\Funnel;
use App\Capture\Metrics;
use App\Casafari\Period;
use App\Filament\Casafari\PicksPeriod;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;

/** «Estadísticas»: what came out of it in a time, how it goes, by profile, area, campaign and person, and what each result cost. */
final class StatsPage extends Page
{
    use InCapture;
    use PicksPeriod;

    private const GROUP = null;

    private const NEEDS = [CaptureAccess::METRICS, CaptureAccess::OPERATE, CaptureAccess::CONFIGURE];

    /** What each card counts; the cost is not counted but added up. */
    private const MEASURES = ['detectados' => 'detectado', 'contactados' => 'contactado', 'respuestas' => 'respuesta', 'citas' => 'cita_concertada', 'captados' => 'captado', 'coste' => null];

    private const CUTS = ['perfil', 'zona', 'campana', 'argumentario', 'comercial'];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'estadisticas';

    /** The card whose chart is seen, and by what the table tells them apart. */
    #[Url]
    public string $medida = 'contactados';

    #[Url]
    public string $corte = 'perfil';

    public function content(Schema $schema): Schema
    {
        return $schema->components([Html::make(fn (): View => view('captacion::estadisticas', $this->figures()))]);
    }

    /** @return array<string, mixed> */
    private function figures(): array
    {
        $t = fn (string $key, array $r = []): string => __('captacion.estadisticas.'.$key, $r);
        $period = $this->period();
        $before = $period->previous();
        $m = new Metrics(self::team(), $period->from->utc(), $period->to->utc());
        $old = new Metrics(self::team(), $before->from->utc(), $before->to->utc());
        $cost = $m->cost();
        $fees = $m->fees();
        $won = $m->count('captado');
        $met = $m->count('cita_realizada');
        $each = fn (int $n): string => $n > 0 ? Metrics::euros($cost['total'] / $n) : '—';
        $notes = ['detectados' => $t('detectados_nota', ['n' => $m->valid()]), 'contactados' => $t('contactados_nota'), 'respuestas' => $t('conversaciones', ['n' => $m->count('conversacion')]),
            'citas' => $t('citas_nota', ['n' => $met]).(($unsaid = $m->count('cita_sin_confirmar')) > 0 ? ' · '.$t('sin_confirmar', ['n' => $unsaid]) : ''), 'captados' => $t('captados_nota'), 'coste' => $t('coste_nota', ['casafari' => Metrics::euros($cost['casafari']), 'otros' => Metrics::euros($cost['otros'])])];
        $series = fn (Metrics $of, Period $in, string $measure): array => self::MEASURES[$measure] === null ? $of->costs($in) : $of->series(self::MEASURES[$measure], $in);
        $cards = [];
        foreach (self::MEASURES as $key => $state) {
            $cards[] = ['clave' => $key, 'etiqueta' => $t($key), 'nota' => $notes[$key], 'serie' => $series($m, $period, $key),
                'valor' => $state === null ? Metrics::euros($cost['total']) : $m->count($state),
                'cambio' => $state === null ? Period::change($cost['total'], $old->cost()['total'], Metrics::euros(...)) : Period::change($m->count($state), $old->count($state))];
        }
        $measure = array_key_exists($this->medida, self::MEASURES) ? $this->medida : 'contactados';
        $cuts = self::may(CaptureAccess::OPERATE, CaptureAccess::CONFIGURE) ? self::CUTS : array_diff(self::CUTS, ['comercial']);
        $cut = in_array($this->corte, $cuts, true) ? $this->corte : 'perfil';

        return [
            'period' => $period, 'cards' => $cards, 'measure' => $measure, 'cuts' => $cuts, 'cut' => $cut, 'rows' => $m->by($cut),
            'chart' => ['titulo' => $t($measure).($measure === 'coste' ? ' (€)' : ''), 'valores' => $series($m, $period, $measure), 'antes' => $series($old, $before, $measure)],
            'funnel' => collect(['detectado', 'elegible', 'autorizado', 'contactado', 'conversacion', 'cita', 'negociacion', 'encargo', 'captado'])->map(fn (string $s): array => [__('captacion.estados.'.$s), $m->count($s === 'cita' ? 'cita_concertada' : $s)])->all(),
            'aside' => collect(Funnel::ASIDE)->map(fn (string $s): array => [__('captacion.estados.'.$s), $m->count($s)])->all(),
            'rates' => [
                [$t('tasa_entrega'), $m->rate('entregado', 'contactado'), $t('tasa_entrega_nota')],
                [$t('tasa_respuesta'), $m->rate('respuesta', 'contactado'), $t('tasa_respuesta_nota')], [$t('tasa_cualificacion'), $m->rate('cualificado', 'conversacion'), $t('tasa_cualificacion_nota')],
                [$t('tasa_citas'), $m->rate('cita_concertada', 'contactado'), $t('tasa_citas_nota')], [$t('tasa_asistencia'), $m->rate('cita_realizada', ['cita_realizada', 'cita_fallida']), $t('tasa_asistencia_nota')],
                [$t('tasa_positivas'), $m->rate('cualificado', 'respuesta'), $t('tasa_positivas_nota')], [$t('tasa_firma'), $m->rate('captado', 'encargo_enviado'), $t('tasa_firma_nota', ['n' => $m->count('encargo_enviado')])],
            ],
            'money' => [
                [$t('por_cita'), $each($met), $t('por_captado', ['c' => $each($m->count('cita_concertada')), 'n' => $each($won)])],
                [$t('honorarios'), $fees > 0 ? Metrics::euros($fees) : '—', $fees > 0 ? $t('rentabilidad', ['n' => Metrics::euros($fees - $cost['total'])]) : $t('honorarios_nota')],
            ],
        ];
    }
}
