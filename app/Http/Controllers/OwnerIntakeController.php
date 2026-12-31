<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Valuations\Catastro;
use App\Valuations\CatastroNeedsFetch;
use App\Valuations\Municipalities;
use App\Valuations\Provinces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Formulario del propietario» and «Link de registro» (https://panel…/alta/{codigo}, no account needed):
 *  GET  /alta/{codigo}   the form, with what the panel already knows of this owner, while the link is active
 *  POST /alta/{codigo}   the owner's data and the privacy acceptance
 * The code is the only credential (OwnerIntake). No session, no cookies: the anti-CSRF token is the page's own
 * (OwnerIntake::formToken) and a POST from another site's page (Origin) is refused. Own rate limiter; same headers as
 * the other private links: noindex, no-referrer, strict CSP, nothing from third parties.
 *
 * Language: ES, EN or TR (?lang=, then the one chosen before, then the browser's). Page, privacy texts and validation
 * messages follow it; what is saved and the contract stay in Spanish.
 */
final class OwnerIntakeController
{
    public function show(Request $request, string $codigo): Response
    {
        $found = OwnerIntake::resolve($codigo);
        $this->locale($request, $found['intake'] ?? null);
        if ($found['estado'] !== 'activo') {
            return $this->render(['estado' => $found['estado']], $found['estado'] === 'desconocido' ? 404 : 410);
        }

        return $this->form($found['intake'], $codigo, OwnerIntakes::defaults($found['intake']), [], 200, $found['intake']->teamUser($request->query('equipo')));
    }

    public function store(Request $request, string $codigo): Response
    {
        $found = OwnerIntake::resolve($codigo);
        $this->locale($request, $found['intake'] ?? null);
        if ($found['estado'] !== 'activo') {
            return $this->render(['estado' => $found['estado']], $found['estado'] === 'desconocido' ? 404 : 410);
        }
        $intake = $found['intake'];
        if (! $intake->validToken($request->input('_token')) || ! $this->sameOrigin($request)) {
            return $this->render(['estado' => 'pagina_caducada'], 419);
        }
        // A public page: a field that comes as a list instead of a text is as if it had not come.
        $plain = fn (mixed $fields): array => array_filter((array) $fields, fn (mixed $value): bool => $value === null || is_scalar($value));
        $sent = $request->only(OwnerIntakes::FIELDS);
        $input = $plain($sent) + ['co_owners' => array_map($plain, array_values((array) ($sent['co_owners'] ?? [])))];
        $team = $intake->teamUser($request->input('equipo'));
        $files = (array) $request->file('documentos');
        $result = OwnerIntakes::submit($intake, $input, $request->ip(), $request->userAgent(), strtoupper($codigo), $team);
        if (! $result['ok']) {
            $state = $intake->refresh()->state();

            return $state === 'activo'
                ? $this->form($intake, $codigo, array_diff_key($input, ['privacy' => 1, 'iban' => 1]) + array_intersect_key(OwnerIntakes::defaults($intake), ['iban_masked' => 1]),
                    [...$result['errors'], ...$files === [] ? [] : [__('captacion.formulario.archivos_otra_vez')]], 422, $team)
                : $this->render(['estado' => $state], 410);
        }

        return $this->render(['estado' => 'enviado', 'intake' => $intake, 'equipo' => $team, 'sinGuardar' => OwnerIntakes::attach($intake->refresh(), $files, $team)], 200);
    }

    /**
     * Municipality autocomplete of the form: the INE's official list in the province of the postcode written, with the
     * same matching as the web's valuations («puerto sagunto» → Sagunt/Sagunto). Only for an open link.
     */
    public function municipalities(Request $request, string $codigo, Municipalities $municipalities): JsonResponse
    {
        $found = OwnerIntake::resolve($codigo);
        $this->locale($request, $found['intake'] ?? null);
        if ($found['estado'] !== 'activo') {
            return response()->json(['estado' => $found['estado']], $found['estado'] === 'desconocido' ? 404 : 410);
        }
        $postcode = trim((string) $request->query('cp'));
        $text = Str::limit(trim((string) $request->query('q')), 80, '');
        $province = preg_match('/^\d{5}$/', $postcode) ? Provinces::code($postcode) : null;
        if ($province === null) {
            return response()->json(['estado' => 'falta_cp', 'mensaje' => __('propietarios.formulario.municipio_cp'), 'municipios' => []], 422);
        }
        if (mb_strlen($text) < 2) {
            return response()->json(['estado' => 'ok', 'municipios' => []]);
        }

        return response()->json(['estado' => 'ok', 'municipios' => array_map(fn (array $m): array => ['nombre' => $m['nombre'], 'ine' => $m['ine'], 'texto' => $m['texto']],
            $municipalities->search($province, $text, 12)['municipios'])]);
    }

    /**
     * «Buscar mi referencia»: the dwellings Catastro has at the property's address (street and number, town, postcode
     * for the province), to pick the one whose reference goes into the field. Only for an open link, with the form's
     * token, from this page; Catastro's own wording is not passed on (it is Spanish only).
     */
    /** Catastro calls one «Buscar mi referencia» may ask the browser for (municipalities, street, number, detail, map). */
    private const MAX_BROWSER_CALLS = 8;

    public function catastro(Request $request, string $codigo, Catastro $catastro): JsonResponse
    {
        $found = OwnerIntake::resolve($codigo);
        $this->locale($request, $found['intake'] ?? null);
        $say = fn (string $key, int $status): JsonResponse => response()->json(['estado' => $key, 'mensaje' => __('propietarios.formulario.buscar_rc.'.$key)], $status);
        if ($found['estado'] !== 'activo') {
            return response()->json(['estado' => $found['estado']], $found['estado'] === 'desconocido' ? 404 : 410);
        }
        if (! $found['intake']->validToken($request->input('_token')) || ! $this->sameOrigin($request)) {
            return $say('caducada', 419);
        }
        $address = Str::limit(trim((string) $request->input('direccion')), 200, '');
        $city = Str::limit(trim((string) $request->input('municipio')), 120, '');
        $postcode = trim((string) $request->input('cp'));
        if ($address === '' || $city === '') {
            return $say('falta_direccion', 422);
        }
        $ine = preg_match('/^\d{5}$/', (string) $request->input('municipio_ine')) ? (string) $request->input('municipio_ine') : null;
        // «navegador»: the owner's browser fetches Catastro (the server's IP may be cut off) and this only does the rest;
        // each call it lacks is asked for («necesita»), up to MAX_BROWSER_CALLS. Without it, the server calls (plan B).
        if ($request->input('modo') === 'navegador') {
            $answers = json_decode((string) $request->input('respuestas', '{}'), true);
            $answers = is_array($answers) ? array_filter(array_slice($answers, 0, self::MAX_BROWSER_CALLS, true), 'is_string') : [];
            $catastro->fromBrowser($answers);
        }
        try {
            $result = $catastro->search($address, $city, preg_match('/^\d{5}$/', $postcode) ? $postcode : null, $ine);
        } catch (CatastroNeedsFetch $e) {
            return count($answers ?? []) >= self::MAX_BROWSER_CALLS
                ? $say('no_disponible', 200)
                : response()->json(['estado' => 'necesita', 'url' => $e->url, 'clave' => $e->key]);
        }
        if (! in_array($result['estado'], ['ok', 'varias'], true)) {
            return $say(match (true) {
                $result['estado'] === 'catastro_no_disponible' => 'no_disponible',
                ($result['motivo'] ?? null) === 'catastro_foral' => 'foral',
                default => 'no_encontrada',
            }, 200);
        }
        return response()->json(['estado' => 'ok', 'mensaje' => __('propietarios.formulario.buscar_rc.elige'),
            'candidatos' => array_map(fn (array $c): array => ['rc' => (string) $c['rc'], 'texto' => \App\Filament\CatastroActions::unit($c), 'direccion' => (string) $c['direccion']],
                array_slice($result['candidatos'], 0, 80))]);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  list<string>  $problems
     */
    private function form(OwnerIntake $intake, string $codigo, array $old, array $problems, int $status, ?User $team = null): Response
    {
        return $this->render(['estado' => 'activo', 'intake' => $intake, 'old' => $old, 'problems' => $problems, 'equipo' => $team,
            'action' => '/alta/'.strtoupper($codigo), 'token' => $intake->formToken()], $status);
    }

    private function locale(Request $request, ?OwnerIntake $intake): void
    {
        $asked = (string) $request->input('lang', '');
        app()->setLocale(in_array($asked, OwnerIntake::LOCALES, true) ? $asked
            : ($intake?->locale ?: $request->getPreferredLanguage(OwnerIntake::LOCALES)));   // the first one, «es», when nothing matches
    }

    /** A form POST from another site's page carries its Origin: refused. Absent or «null» (this page sends no referrer) is allowed: the token still applies. */
    /** «https://ovc.catastro.meh.es» of a URL: what the CSP lets the page call. */
    private static function origin(string $url): string
    {
        return parse_url($url, PHP_URL_SCHEME).'://'.parse_url($url, PHP_URL_HOST).(parse_url($url, PHP_URL_PORT) ? ':'.parse_url($url, PHP_URL_PORT) : '');
    }

    private function sameOrigin(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        return $origin === null || $origin === 'null' || parse_url($origin, PHP_URL_HOST) === $request->getHost();
    }

    /** @param array<string, mixed> $data */
    private function render(array $data, int $status): Response
    {
        $nonce = Str::random(24);
        $places = filled(config('services.google_places.key')) ? (string) config('services.google_places.key') : null;
        $html = view('propietarios.formulario', $data + ['nonce' => $nonce, 'placesKey' => $places, 'path' => '/'.request()->path(), 'problems' => $data['problems'] ?? [], 'old' => $data['old'] ?? []])->render();

        return response($html, $status, InformeEnlaceController::headers(
            "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; connect-src 'self' ".self::origin((string) config('valoraciones.catastro.url_navegador')).($places !== null ? ' https://places.googleapis.com' : '')."; img-src data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        ) + ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
