<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Capture\Ghl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * One company's configuration, all of it private data of its own row: fees, texts and calendars are never in the code.
 * Everything starts off and in simulation. Each change makes a new version, kept with every decision taken under it.
 *
 * @property int $team_id
 * @property int $version
 * @property array<string, mixed>|null $valores only what differs from DEFAULTS
 * @property ?Carbon $desde adverts received before this are not looked at
 * @property ?Carbon $parada_en the emergency stop is pulled
 * @property ?string $parada_motivo
 */
final class Settings extends Model
{
    public const DEFAULTS = [
        // The four things that can be turned on, each on its own, and the simulation that holds them back.
        'analisis' => false, 'comunicacion' => false, 'ghl' => false, 'agenda_ghl' => false, 'ia_ghl' => false,
        'simulacion' => true, 'ia_clasificar' => false, 'ia_respuestas' => false,
        // Days without anything happening after which each one is closed by itself (0: never); the last two are working days.
        'plazos' => ['clasificado' => 15, 'pendiente_permiso' => 30, 'autorizado' => 30, 'conversacion' => 7, 'cualificado' => 10, 'cita_cancelada' => 7, 'negociacion' => 14, 'encargo' => 14],
        // The same for whoever has left a question for a person: it is not silence, so it takes longer.
        'dudas_dias' => 21,
        // Working days after each thing for every message that goes by itself (0: at once; empty: that one is not sent).
        'secuencias' => [
            'llamada' => ['tras_llamada' => 0, 'seguir_1' => 2, 'seguir_2' => 5, 'seguir_3' => 10],
            'propuesta' => ['propuesta_1' => 2, 'propuesta_2' => 5, 'propuesta_3' => 10],
            'datos' => ['datos' => 0, 'datos_1' => 1, 'datos_2' => 3, 'datos_3' => 5],
            'firma' => ['firma' => 0, 'firma_1' => 1, 'firma_2' => 3, 'firma_3' => 7],
        ],
        'firma_dias' => 14,
        // The PDF that explains how the company sells, for whoever accepts on the call (SalesDocument).
        'documento_propuestas' => null,
        // Hours before an appointment to remind whoever has it, and hours after it to ask what came of it.
        'avisos_comercial' => [24, 1], 'avisos_resultado' => [1, 24, 72],
        'ia_max_mes' => 200,
        'historico_dias' => 7, 'zonas' => [],
        'dias' => [1, 2, 3, 4, 5], 'ventanas' => [['desde' => '10:00', 'hasta' => '13:30'], ['desde' => '16:00', 'hasta' => '19:00']],
        'seguimiento_dias' => 3, 'limite_diario' => 20,
        'anuncios_por_telefono' => 4,
        'palabras_agencia' => ['inmobiliaria', 'inmobiliarias', 'agencia', 'real estate', 'agente inmobiliario', 'asesor inmobiliario', 'personal shopper'],
        'palabras_oposicion' => ['abstenerse agencias', 'abstenerse inmobiliarias', 'agencias abstenerse', 'inmobiliarias abstenerse', 'abstenganse agencias', 'abstenganse inmobiliarias', 'no agencias', 'no inmobiliarias', 'agencias no', 'inmobiliarias no', 'sin agencias', 'sin inmobiliarias', 'no intermediarios', 'sin intermediarios', 'no acepto agencias', 'no quiero agencias'],
        'perfiles' => [],
        'llamada_min' => 15, 'video_min' => 25, 'recordatorios' => [24, 1], 'telefono_llamada' => null,
        // What the company's lawyers have validated, in words. While it is empty only whoever gave permission is written to.
        'criterio_contacto' => null,
        'privacidad_url' => null, 'pie_inicial' => null, 'web' => 'https://clarto.es', 'coste_otros' => 0,
        'ia_instrucciones' => null, 'ia_conocimiento' => null, 'ia_aislamiento' => null,
        'ghl_pipeline' => null, 'ghl_etapas' => [], 'ghl_etiqueta' => 'captacion-particulares',
    ];

    /** What can be turned on. */
    public const SWITCHES = ['analisis', 'comunicacion', 'ghl', 'agenda_ghl', 'ia_ghl'];

    protected $table = 'clarto_captacion_settings';

    protected $guarded = ['id'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['valores' => 'array', 'desde' => 'datetime', 'parada_en' => 'datetime', 'version' => 'integer'];
    }

    public static function forTeam(int|string $teamId): self
    {
        return self::query()->firstOrCreate(['team_id' => $teamId]);
    }

    public function get(string $key): mixed
    {
        if (! array_key_exists($key, self::DEFAULTS)) {
            throw new InvalidArgumentException("Unknown setting [{$key}].");
        }

        return $this->valores[$key] ?? self::DEFAULTS[$key];
    }

    /** @param array<string, mixed> $values only known settings; what does not change is not a new version */
    public function put(array $values): self
    {
        $values = array_intersect_key($values, self::DEFAULTS);
        $changed = array_keys(array_filter($values, fn (mixed $value, string $key): bool => $value != $this->get($key), ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return $this;
        }
        $this->valores = [...($this->valores ?? []), ...$values];
        $this->version++;
        if ($this->get('analisis') && $this->desde === null) {
            $this->desde = now()->subDays((int) $this->get('historico_dias'));
        }
        $this->save();
        Event::log($this->team_id, 'config', implode(', ', $changed));

        return $this;
    }

    public function stopped(): bool
    {
        return $this->parada_en !== null;
    }

    /** The emergency stop: from this moment nothing is analysed, sent or synchronised. */
    public function stop(string $why): void
    {
        $this->forceFill(['parada_en' => now(), 'parada_motivo' => mb_strimwidth($why, 0, 290, '…')])->save();
        Event::log($this->team_id, 'parada', $why);
        $id = $this->getKey();
        dispatch(fn () => Ghl::settle(self::query()->findOrFail($id)))->afterCommit();   // its agent is silenced now, not on the next round
    }

    public function resume(): void
    {
        $this->forceFill(['parada_en' => null, 'parada_motivo' => null])->save();
        Event::log($this->team_id, 'reanudado');
    }
}
