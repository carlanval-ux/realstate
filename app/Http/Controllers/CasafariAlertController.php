<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Casafari\Alerts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** CASAFARI → CLARTO: one alert per request, signed (Standard Webhooks). 401 uniform; 200 for kept, repeated or unknown. */
final class CasafariAlertController
{
    public function __invoke(Request $request): JsonResponse
    {
        if (strlen($request->getContent()) > 1024 * 1024) {
            return response()->json(['error' => 'demasiado_grande'], 413);
        }
        [$status, $result] = Alerts::receive($request->getContent(), $request->header('webhook-id'), $request->header('webhook-timestamp'), $request->header('webhook-signature'));

        return response()->json(['resultado' => $result], $status);
    }
}
