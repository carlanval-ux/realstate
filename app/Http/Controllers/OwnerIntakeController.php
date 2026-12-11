<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Formulario del propietario» and «Link de registro» (https://panel…/alta/{codigo}, no account needed):
 *  GET  /alta/{codigo}   the form, with what the panel already knows of this owner, while the link is active
 *  POST /alta/{codigo}   the owner's data, the privacy acceptance and the early-start choice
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

        return $this->form($found['intake'], $codigo, OwnerIntakes::defaults($found['intake']), [], 200);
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
        $input = $request->only(OwnerIntakes::FIELDS);
        $result = OwnerIntakes::submit($intake, $input, $request->ip(), $request->userAgent(), strtoupper($codigo));
        if (! $result['ok']) {
            $state = $intake->refresh()->state();

            return $state === 'activo'
                ? $this->form($intake, $codigo, array_diff_key($input, ['privacy' => 1, 'iban' => 1]) + array_intersect_key(OwnerIntakes::defaults($intake), ['iban_masked' => 1]), $result['errors'], 422)
                : $this->render(['estado' => $state], 410);
        }

        return $this->render(['estado' => 'enviado'], 200);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  list<string>  $problems
     */
    private function form(OwnerIntake $intake, string $codigo, array $old, array $problems, int $status): Response
    {
        return $this->render(['estado' => 'activo', 'intake' => $intake, 'old' => $old, 'problems' => $problems,
            'action' => '/alta/'.strtoupper($codigo), 'token' => $intake->formToken()], $status);
    }

    private function locale(Request $request, ?OwnerIntake $intake): void
    {
        $asked = (string) $request->input('lang', '');
        app()->setLocale(in_array($asked, OwnerIntake::LOCALES, true) ? $asked
            : ($intake?->locale ?: $request->getPreferredLanguage(OwnerIntake::LOCALES)));   // the first one, «es», when nothing matches
    }

    /** A form POST from another site's page carries its Origin: refused. Absent or «null» (this page sends no referrer) is allowed: the token still applies. */
    private function sameOrigin(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        return $origin === null || $origin === 'null' || parse_url($origin, PHP_URL_HOST) === $request->getHost();
    }

    /** @param array<string, mixed> $data */
    private function render(array $data, int $status): Response
    {
        $nonce = Str::random(24);
        $html = view('propietarios.formulario', $data + ['nonce' => $nonce, 'path' => '/'.request()->path(), 'problems' => $data['problems'] ?? [], 'old' => $data['old'] ?? []])->render();

        return response($html, $status, InformeEnlaceController::headers(
            "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; img-src data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        ) + ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
