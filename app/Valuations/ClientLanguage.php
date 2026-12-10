<?php

declare(strict_types=1);

namespace App\Valuations;

use Carbon\CarbonInterface;

/**
 * The language the client chose in the website form (owner, 10/12/2026: «nos enfocamos en el mercado internacional»):
 * everything the client receives — PDF, e-mail, WhatsApp, summary — goes out in it. Valencian is «va», the code the
 * panel already uses (lang/va, PropertyText::LOCALES, catalogue API); the API also accepts «ca». What the team reads
 * (ficha, notice, panel, GHL) stays in Spanish.
 *
 * Texts live in lang/{es,va,en,tr}/valoracion_cliente.php and are always looked up with an explicit locale (t()), never
 * with the app's locale: the panel user's or the worker's locale must not leak into a client text, and a team text
 * never changes language because a client chose another one. use() sets the language for a piece of work and restores
 * the previous one afterwards (Octane-safe: nothing stays set between requests).
 */
final class ClientLanguage
{
    /** code => own name (GHL «idioma» field: «en · English»). */
    public const LANGUAGES = ['es' => 'Español', 'va' => 'Valencià', 'en' => 'English', 'tr' => 'Türkçe'];

    /** Name for the team (ficha, notice), in Spanish. */
    public const TEAM_NAMES = ['es' => 'castellano', 'va' => 'valenciano', 'en' => 'inglés', 'tr' => 'turco'];

    public const DEFAULT = 'es';

    /** What the API accepts in «idioma» (any case; «ca-ES», «en-GB», «tr-TR» too). */
    public const ACCEPTED = ['es', 'va', 'ca', 'en', 'tr'];

    private static ?string $active = null;

    /** «ca», «ca-ES-valencia», «VA» → va; «en-GB» → en; anything else (or nothing) → es. */
    public static function normalize(?string $code): string
    {
        $base = explode('-', str_replace('_', '-', strtolower(trim((string) $code))))[0];

        return match ($base) {
            'ca', 'va', 'val' => 'va',
            'en' => 'en',
            'tr' => 'tr',
            default => self::DEFAULT,
        };
    }

    /** Whether the API value is one of the accepted ones («es», «ca», «va», «en», «tr», with an optional region). */
    public static function accepted(mixed $value): bool
    {
        return is_string($value) && in_array(explode('-', str_replace('_', '-', strtolower(trim($value))))[0], self::ACCEPTED, true);
    }

    public static function of(ValuationRequest $request): string
    {
        return self::normalize($request->language ?? null);
    }

    /** «tr · Türkçe» (GHL contact field «idioma»; OwnerProfile reads its first two letters). */
    public static function label(string $code): string
    {
        $code = self::normalize($code);

        return $code.' · '.self::LANGUAGES[$code];
    }

    /** «turco (tr)» for the team. */
    public static function teamName(string $code): string
    {
        $code = self::normalize($code);

        return self::TEAM_NAMES[$code].' ('.$code.')';
    }

    /**
     * Runs $work with the client texts and formats in $code, then restores the previous language.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function use(string $code, callable $work): mixed
    {
        $previous = self::$active;
        self::$active = self::normalize($code);
        try {
            return $work();
        } finally {
            self::$active = $previous;
        }
    }

    /** The language in use (use()), Spanish outside it. */
    public static function current(): string
    {
        return self::$active ?? self::DEFAULT;
    }

    /** A client text (lang/{code}/valoracion_cliente.php) in the language in use. */
    public static function t(string $key, array $replace = []): string
    {
        return (string) __('valoracion_cliente.'.$key, $replace, self::current());
    }

    /** @return array<array-key, mixed> a whole group of client texts (lists, maps) */
    public static function group(string $key): array
    {
        return (array) __('valoracion_cliente.'.$key, [], self::current());
    }

    /** Pluralised client text («{1} :n dormitorio|[2,*] :n dormitorios»). */
    public static function choice(string $key, int|float $count, array $replace = []): string
    {
        return trans_choice('valoracion_cliente.'.$key, $count, $replace, self::current());
    }

    // ── Formats (the euro stays: «152.000 €», «€152,000») ────────────────────────────────────────────────

    public static function number(float|int|string|null $value, int $decimals = 0): string
    {
        [$point, $thousands] = self::current() === 'en' ? ['.', ','] : [',', '.'];

        return number_format((float) $value, $decimals, $point, $thousands);
    }

    /** Capitals of the language in use: Turkish keeps the dot (i → İ, ı → I), which mb_strtoupper() drops. */
    public static function upper(string $text): string
    {
        return mb_strtoupper(self::current() === 'tr' ? strtr($text, ['i' => 'İ', 'ı' => 'I']) : $text);
    }

    /** One decimal at most, without trailing zeros: 85,5 · 85 (85.5 in English). */
    public static function decimal(float|int|string|null $value, int $decimals = 1): string
    {
        $point = self::current() === 'en' ? '.' : ',';

        return rtrim(rtrim(self::number($value, $decimals), '0'), $point);
    }

    public static function eur(float|int|string|null $value): string
    {
        return self::current() === 'en' ? '€'.self::number($value) : self::number($value).' €';
    }

    public static function eurPerM2(float|int|string|null $value): string
    {
        return self::eur($value).'/m²';
    }

    /** A fraction as a percentage: «+3 %» (es, va), «+3%» (en), «+%3» (tr). */
    public static function pct(float $fraction, bool $signed = true, int $decimals = 1): string
    {
        $value = round($fraction * 100, $decimals);
        $sign = $value > 0 && $signed ? '+' : ($value < 0 ? '-' : '');
        $number = self::decimal(abs($value), $decimals);

        return match (self::current()) {
            'en' => $sign.$number.'%',
            'tr' => $sign.'%'.$number,
            default => $sign.$number.' %',
        };
    }

    /** 10/12/2026 (es, va) · 10.12.2026 (tr) · 10 December 2026 (en), in Spain's time. */
    public static function date(CarbonInterface $date): string
    {
        $date = $date->copy()->timezone('Europe/Madrid');

        return match (self::current()) {
            'en' => $date->format('j F Y'),
            'tr' => $date->format('d.m.Y'),
            default => $date->format('d/m/Y'),
        };
    }
}
