<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Event;
use App\Capture\Models\Service;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use App\Models\PropertyTerms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The company's own services, texts and agent instructions from a file it keeps to itself, so that none of it is ever in
 * the code. Everything comes in as a draft and out of use: a person reads and approves it. It cannot turn anything on.
 */
final class PrivateSetup
{
    private const SERVICE = ['comision', 'comision_max', 'meses_min', 'meses_max', 'exclusiva', 'prorroga', 'penalizacion', 'impuestos', 'alcance', 'condiciones', 'argumentario'];

    private const SETTINGS = ['pie_inicial', 'privacidad_url', 'web', 'ia_instrucciones', 'ia_conocimiento'];

    /** @return array{servicios: int, textos: int} */
    public static function load(int $teamId, string $json): array
    {
        $data = json_decode($json, true);
        $validator = Validator::make(is_array($data) ? $data : [], [
            'servicios' => ['array', 'max:20'],
            'servicios.*.clave' => ['required', 'string', 'max:40'],
            'servicios.*.nombre' => ['required', 'string', 'max:120'],
            'servicios.*.comision' => ['nullable', 'numeric', 'between:0,100'],
            'servicios.*.comision_max' => ['nullable', 'numeric', 'between:0,100', 'gte:servicios.*.comision'],
            'servicios.*.meses_min' => ['nullable', 'integer', 'between:1,60'],
            'servicios.*.meses_max' => ['nullable', 'integer', 'between:1,60', 'gte:servicios.*.meses_min'],
            'servicios.*.exclusiva' => ['boolean'],
            'servicios.*.prorroga' => [Rule::in(PropertyTerms::SALE_RENEWALS)],
            'servicios.*.penalizacion' => ['nullable', 'numeric', 'between:0,10'],
            'servicios.*.impuestos' => ['nullable', 'string', 'max:160'],
            'servicios.*.alcance' => ['nullable', 'string', 'max:4000'],
            'servicios.*.condiciones' => ['nullable', 'string', 'max:4000'],
            'servicios.*.argumentario' => ['nullable', 'string', 'max:4000'],
            'textos' => ['array', 'max:200'],
            'textos.*.etapa' => ['required', Rule::in(Text::STAGES)],
            'textos.*.perfil' => ['nullable', Rule::in(array_keys(Profiles::ALL))],
            'textos.*.objecion' => ['nullable', 'string', 'max:60'],
            'textos.*.idioma' => ['nullable', Rule::in(Text::LANGUAGES)],
            'textos.*.variante' => ['nullable', Rule::in(Text::VARIANTS)],
            'textos.*.elemento' => ['nullable', 'required_with:textos.*.variante', Rule::in(Text::ELEMENTS)],
            'textos.*.cuerpo' => ['required', 'string', 'max:2000'],
            'perfiles' => ['array'],
            'perfiles.*.servicio' => ['nullable', 'string', 'max:40'],
            'ajustes.pie_inicial' => ['nullable', 'string', 'max:600'],
            'ajustes.privacidad_url' => ['nullable', 'url:https', 'max:300'],
            'ajustes.web' => ['nullable', 'url:https', 'max:300'],
            'ajustes.ia_instrucciones' => ['nullable', 'string', 'max:12000'],
            'ajustes.ia_conocimiento' => ['nullable', 'string', 'max:20000'],
        ]);
        if (! is_array($data) || $data === [] || $validator->fails()) {
            throw new CaptureException(is_array($data) && $data !== [] ? $validator->errors()->first() : 'archivo_no_valido');
        }
        foreach ($data['textos'] ?? [] as $text) {
            if (($problem = Text::problem($text['cuerpo'])) !== null) {
                throw new CaptureException($problem);
            }
        }

        return DB::transaction(function () use ($teamId, $data): array {
            $services = $added = [];
            foreach ($data['servicios'] ?? [] as $row) {
                $service = Service::query()->firstOrCreate(['team_id' => $teamId, 'nombre' => $row['nombre']], [...array_intersect_key($row, array_flip(self::SERVICE)), 'activo' => false]);
                $services[$row['clave']] = $service->getKey();
            }
            foreach ($data['textos'] ?? [] as $row) {
                $new = new Text(['team_id' => $teamId, 'campaign_id' => null, 'perfil' => $row['perfil'] ?? null, 'etapa' => $row['etapa'], 'objecion' => $row['objecion'] ?? null, 'idioma' => $row['idioma'] ?? 'es', 'variante' => $row['variante'] ?? null]);
                if (! $new->versions()->where('cuerpo', $row['cuerpo'])->exists()) {   // the same file twice adds nothing
                    $added[] = Text::draft([...$new->only(Text::KEY), 'elemento' => $row['elemento'] ?? null, 'cuerpo' => $row['cuerpo']]);
                }
            }
            $settings = Settings::forTeam($teamId);
            $profiles = (array) $settings->get('perfiles');
            foreach ($data['perfiles'] ?? [] as $key => $row) {
                if (isset(Profiles::ALL[$key], $services[$row['servicio'] ?? ''])) {
                    $profiles[$key] = [...($profiles[$key] ?? []), 'servicio_id' => $services[$row['servicio']]];
                }
            }
            $settings->put(['perfiles' => $profiles, ...array_filter(array_intersect_key($data['ajustes'] ?? [], array_flip(self::SETTINGS)), filled(...))]);
            Event::log($teamId, 'config', 'configuracion_privada');

            return ['servicios' => count($services), 'textos' => count($added)];
        });
    }
}
