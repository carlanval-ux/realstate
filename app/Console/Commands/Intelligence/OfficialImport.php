<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One importer per direct official source (#220): downloads only from the body's own open-data portal or API (never
 * scraping), reads everything first and then writes it in one transaction, so a source that is down or has changed
 * its format writes nothing and the data already loaded stays. Every run is logged in clarto_ii_source_runs; a failed
 * one marks the source «caida» and, the first time, warns in the panel whoever manages the module's providers. The
 * next good run puts it back to «activa».
 *
 * Series go to clarto_ii_indicators as shared rows (team_id NULL), one per indicator, scope, code and period: a new
 * period adds rows, a republished one updates them, nothing is ever deleted.
 */
abstract class OfficialImport extends Command
{
    public const AGENT = 'CLARTO-inteligencia/1.0 (datos abiertos)';

    /** Below this sample a mean or median is not published (MarketIndicators::MIN_CENTRAL). */
    public const MIN_SAMPLE = 5;

    protected Source $source;

    /** @var array{nuevas: int, actualizadas: int, sin_cambios: int} */
    protected array $counts = ['nuevas' => 0, 'actualizadas' => 0, 'sin_cambios' => 0];

    protected ?string $lastPeriod = null;

    /** The clarto_ii_sources key this importer feeds. */
    abstract protected function sourceKey(): string;

    /** Downloads, reads and stores; throws on anything that is not the expected data. Returns the summary line. */
    abstract protected function import(): string;

    public function handle(): int
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        $this->counts = ['nuevas' => 0, 'actualizadas' => 0, 'sin_cambios' => 0];   // the command object is reused within one process
        $this->lastPeriod = null;
        $this->source = Source::key($this->sourceKey()) ?? throw new RuntimeException("Falta la fuente «{$this->sourceKey()}» en clarto_ii_sources.");

        try {
            $summary = $this->import();
        } catch (Throwable $e) {
            $this->down($e->getMessage());

            return self::FAILURE;
        }
        $this->log('ok', $summary);
        if ($this->source->estado === 'caida') {
            $this->source->forceFill(['estado' => 'activa'])->save();
        }
        $this->info($summary);

        return self::SUCCESS;
    }

    /** GET from an official portal with an honest user agent; anything but data (an error, a web page) throws. */
    protected function fetch(string $url, int $timeout = 180): string
    {
        $response = Http::timeout($timeout)->connectTimeout(20)->withHeaders(['User-Agent' => self::AGENT])->get($url);
        if (! $response->successful()) {
            throw new RuntimeException("{$url} respondió {$response->status()}.");
        }
        $body = $response->body();
        if (preg_match('/^\s*(<!DOCTYPE html|<html)/i', substr($body, 0, 200))) {
            throw new RuntimeException("{$url} devolvió una página web en lugar de datos (descarga bloqueada o formato cambiado).");
        }

        return $body;
    }

    /** @return array<mixed> */
    protected function fetchJson(string $url, int $timeout = 180): array
    {
        try {
            return (array) json_decode($this->fetch($url, $timeout), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException("{$url} no devolvió JSON válido: {$e->getMessage()}");
        }
    }

    /**
     * Stores series rows in one transaction: [indicador, ambito, codigo, periodo, valor, unidad, muestra, metodologia].
     * Rows already there with the same value, unit, sample and method stay untouched.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: float, 5: string, 6: int|null, 7: string}>  $rows
     */
    protected function store(array $rows, CarbonImmutable $obtained): void
    {
        $key = fn (string $indicator, string $scope, string $code, string $period): string => "{$indicator}|{$scope}|{$code}|{$period}";
        $existing = Indicator::query()->whereNull('team_id')->where('source_id', $this->source->id)
            ->whereIn('indicador', array_unique(array_column($rows, 0)))->get()
            ->keyBy(fn (Indicator $i): string => $key((string) $i->indicador, (string) $i->ambito, (string) $i->ambito_codigo, (string) $i->periodo));

        DB::transaction(function () use ($rows, $obtained, $existing, $key): void {
            foreach ($rows as [$indicator, $scope, $code, $period, $value, $unit, $sample, $method]) {
                [$code, $period] = [(string) $code, (string) $period];   // numeric array keys («46», «2026») arrive as int
                $row = $existing[$key($indicator, $scope, $code, $period)] ?? new Indicator([
                    'team_id' => null, 'source_id' => $this->source->id, 'indicador' => $indicator, 'ambito' => $scope, 'ambito_codigo' => $code, 'periodo' => $period,
                ]);
                $row->fill([
                    'valor' => round($value, 4), 'unidad' => $unit, 'muestra' => $sample, 'metodologia' => mb_strimwidth($method, 0, 255),
                    'procedencia' => Provenance::Oficial, 'licencia' => $this->source->licencia, 'simulado' => false, 'conservar_hasta' => null,
                ]);
                $state = ! $row->exists ? 'nuevas' : ($row->isDirty() ? 'actualizadas' : 'sin_cambios');
                if ($state !== 'sin_cambios') {
                    $row->obtenido_en = $obtained;
                    $row->save();
                }
                $this->counts[$state]++;
                $this->lastPeriod = max($this->lastPeriod ?? '', $period);
            }
        });
    }

    /** «N nuevas, N actualizadas, N sin cambios» for the summary line. */
    protected function countsText(): string
    {
        return sprintf('%d series nuevas, %d actualizadas, %d sin cambios', $this->counts['nuevas'], $this->counts['actualizadas'], $this->counts['sin_cambios']);
    }

    /**
     * @param  list<float>  $values  sorted ascending
     */
    protected static function median(array $values): float
    {
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    private function down(string $message): void
    {
        $message = mb_strimwidth($message, 0, 2000);
        $this->error("Fuente caída ({$this->source->nombre}): {$message} No se ha cambiado ningún dato.");
        Log::warning("clarto:inteligencia · fuente caída {$this->source->clave}: {$message}");
        $this->log('caida', $message);
        $wasDown = $this->source->estado === 'caida';
        $this->source->forceFill(['estado' => 'caida'])->save();
        if (! $wasDown) {
            $this->warnPanel($message);
        }
    }

    private function log(string $state, string $message): void
    {
        DB::table('clarto_ii_source_runs')->insert([
            'source_id' => $this->source->id, 'comando' => (string) $this->getName(), 'estado' => $state, 'mensaje' => $message,
            ...$this->counts, 'datos_hasta' => $this->lastPeriod, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Panel notice to whoever manages the module's providers, once per outage (the next good run clears the state). */
    private function warnPanel(string $message): void
    {
        $users = User::query()->get()->filter(fn (User $u): bool => IntelligenceAccess::teamsAllowing($u, IntelligenceAccess::PROVIDERS) !== []);
        foreach ($users as $user) {
            rescue(fn () => Notification::make()->warning()->icon('heroicon-o-signal-slash')
                ->title("Fuente caída: {$this->source->nombre}")
                ->body("La actualización automática ({$this->getName()}) ha fallado: {$message} Se conservan los datos anteriores; se reintentará en la próxima ejecución programada.")
                ->sendToDatabase($user), report: true);
        }
    }
}
