<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Dedup;

use Illuminate\Support\Str;

/**
 * A street address reduced to what identifies the building, so that «C/ de Sueca, 12, 3ª» typed by a salesperson,
 * «CARRER SUECA 12» from the MVI and «Carrer de Sueca, 12, València» from Google compare equal: lower case without
 * accents or punctuation, without the kind of street (calle, carrer, avenida…) and the particles (de, del, la…), and
 * with the first number after the street name as the street number. What comes after the first comma that follows the
 * number (floor, door, town) is not part of it.
 */
final class Address
{
    /** Kinds of street in Spanish and Valencian, with their usual abbreviations. */
    private const KINDS = ['calle', 'c', 'cl', 'cr', 'carrer', 'avenida', 'avda', 'av', 'avd', 'avinguda', 'plaza', 'pl', 'pza', 'placa', 'paseo', 'po', 'pso',
        'passeig', 'camino', 'cno', 'cami', 'ronda', 'rda', 'travesia', 'trv', 'partida', 'pda', 'urbanizacion', 'urb', 'glorieta', 'carretera', 'ctra', 'pasaje', 'passatge'];

    private const PARTICLES = ['de', 'del', 'la', 'el', 'les', 'los', 'las', 'l', 'd', 'dels', 'en', 'na'];

    /** @return array{calle: ?string, numero: ?string} */
    public static function normalize(?string $address): array
    {
        $text = Str::lower(Str::ascii((string) $address));
        $text = (string) preg_replace("/[^a-z0-9,ºª\s]/", ' ', str_replace(["'", '’', '/', '.'], ' ', $text));
        if (! preg_match('/^\s*([^0-9,]+?)[\s,]+(?:n[oº]?\s*)?(\d{1,4})[a-z]?\b/', $text, $m)) {
            $street = trim((string) strtok($text, ','));

            return ['calle' => self::street($street), 'numero' => null];
        }

        return ['calle' => self::street($m[1]), 'numero' => ltrim($m[2], '0') ?: '0'];
    }

    private static function street(string $name): ?string
    {
        $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while ($words !== [] && in_array($words[0], self::KINDS, true)) {
            array_shift($words);
        }
        $words = array_values(array_filter($words, fn (string $w): bool => ! in_array($w, self::PARTICLES, true) && $w !== 'n'));

        return $words === [] ? null : implode(' ', $words);
    }
}
