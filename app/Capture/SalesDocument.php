<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Settings;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * The company's own PDF that explains how it sells, uploaded in «Configuración». Whoever accepts on the call gets it with the
 * message that asks for their data. It is the same for everybody and has nothing of any owner in it.
 */
final class SalesDocument
{
    public const NAME = 'CLARTO-propuestas-de-venta.pdf';

    private const LINK_DAYS = 60;

    public static function folder(int|string $teamId): string
    {
        return 'captacion/documentos/'.$teamId;
    }

    /** The PDF, or null when there is none. Only what is in its own folder: nothing else is ever given out by its link. */
    public static function stored(int|string $teamId): ?string
    {
        $path = (string) Settings::forTeam($teamId)->get('documento_propuestas');

        return dirname($path) === self::folder($teamId) ? Storage::disk(config('firma.disk'))->get($path) : null;
    }

    /** It opens without a session, for some days. It is always the last one uploaded. */
    public static function link(int|string $teamId): ?string
    {
        return blank(self::stored($teamId)) ? null : URL::temporarySignedRoute('captacion.documento', now()->addDays(self::LINK_DAYS), ['team' => $teamId]);
    }
}
