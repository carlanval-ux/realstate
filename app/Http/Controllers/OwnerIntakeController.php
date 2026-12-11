<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Formulario del propietario» (https://panel…/p/{codigo}, no account needed):
 *  GET  /p/{codigo}   the form, with what the panel already knows, while the link is active
 *  POST /p/{codigo}   the owner's data, the privacy acceptance and the early-start choice
 * The code is the only credential (OwnerIntake). No session, no cookies; own rate limiter; same headers as the
 * other private links: noindex, no-referrer, strict CSP, nothing from third parties.
 */
final class OwnerIntakeController
{
    public function show(Request $request, string $codigo): Response
    {
        app()->setLocale('es');
        $found = OwnerIntake::resolve($codigo);
        if ($found['estado'] !== 'activo') {
            return $this->render(['estado' => $found['estado']], $found['estado'] === 'desconocido' ? 404 : 410);
        }

        return $this->render(['estado' => 'activo', 'intake' => $found['intake'], 'old' => OwnerIntakes::defaults($found['intake']), 'codigo' => $codigo], 200);
    }

    public function store(Request $request, string $codigo): Response
    {
        app()->setLocale('es');
        $found = OwnerIntake::resolve($codigo);
        if ($found['estado'] !== 'activo') {
            return $this->render(['estado' => $found['estado']], $found['estado'] === 'desconocido' ? 404 : 410);
        }
        $input = $request->only(['first_name', 'last_name', 'tax_id', 'fiscal_address', 'fiscal_postal_code', 'fiscal_city', 'phone', 'email', 'property_address',
            'property_postal_code', 'property_city', 'cadastral_reference', 'rent_mode', 'rent_fixed', 'rent_min', 'rent_max', 'expenses_included', 'privacy', 'early_start']);
        $result = OwnerIntakes::submit($found['intake'], $input, $request->ip(), $request->userAgent());
        if (! $result['ok']) {
            $state = $found['intake']->refresh()->state();

            return $state === 'activo'
                ? $this->render(['estado' => 'activo', 'intake' => $found['intake'], 'old' => array_diff_key($input, ['privacy' => 1]), 'codigo' => $codigo, 'problems' => $result['errors']], 422)
                : $this->render(['estado' => $state], 410);
        }

        return $this->render(['estado' => 'enviado'], 200);
    }

    /** @param array<string, mixed> $data */
    private function render(array $data, int $status): Response
    {
        $nonce = Str::random(24);
        $html = view('propietarios.formulario', $data + ['nonce' => $nonce, 'problems' => $data['problems'] ?? [], 'old' => $data['old'] ?? []])->render();

        return response($html, $status, InformeEnlaceController::headers(
            "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; img-src data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        ) + ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
