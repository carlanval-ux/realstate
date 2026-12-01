<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use App\Ai\AiQuotaExceeded;
use App\Ai\AiUnavailable;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Polite crawl of a collaborator's website: robots.txt respected (group «ClartoBot», else «*», Crawl-delay honoured),
 * one request every importacion.web.pausa seconds, CLARTO User-Agent, at most importacion.web.max_paginas requests
 * per run, same host only. The start URL is a sitemap (urlset / sitemapindex) or a listing page whose links are
 * followed; the optional pattern («*» wildcard) selects listing pages. A run that hits the cap or fails a page is
 * «incomplete»: the importer then retires nothing.
 */
final class WebCrawler
{
    private int $requests = 0;

    private float $pause = 0;

    /** @var array{allow: list<string>, disallow: list<string>} */
    private array $robots = ['allow' => [], 'disallow' => []];

    private bool $aiEnabled = true;

    public function __construct(private readonly ListingAi $ai) {}

    private string $host = '';

    private ?string $pattern = null;

    private int $aiCalls = 0;

    /** @var list<string> */
    private array $notes = [];

    /**
     * @return array{listings: list<array<string, mixed>>, pages: int, complete: bool, ai: int, notes: list<string>, candidates: int}
     */
    public function crawl(string $start, ?string $pattern): array
    {
        $max = (int) config('importacion.web.max_paginas', 150);
        $host = $this->host = Str::lower((string) parse_url($start, PHP_URL_HOST));
        $this->pattern = filled($pattern) ? $pattern : null;
        $this->notes = [];
        $complete = true;
        $this->pause = (float) config('importacion.web.pausa', 5);
        $this->loadRobots($start);
        if (! $this->allowed($start)) {
            return ['listings' => [], 'pages' => $this->requests, 'complete' => false, 'ai' => 0, 'notes' => [__('importacion.errors.robots', ['url' => $start])], 'candidates' => 0];
        }

        // 1. Candidate listing pages, from the sitemap(s) or the links of the listing page.
        $body = $this->fetch($start);
        $candidates = [];
        if (preg_match('~<(urlset|sitemapindex)\b~i', $body)) {
            $sitemaps = [$body];
            while (($xml = array_shift($sitemaps)) !== null) {
                foreach ($this->locs($xml) as $loc) {
                    if (preg_match('~<sitemapindex\b~i', $xml)) {
                        if ($this->requests < $max && $this->sameHost($loc, $host) && $this->allowed($loc)) {
                            $sitemaps[] = $this->fetch($loc);
                        } else {
                            $complete = false;
                        }
                    } else {
                        $candidates[] = $loc;
                    }
                }
            }
        } else {
            $candidates = PageExtractor::links($body, $start);
        }
        $candidates = array_values(array_unique(array_filter($candidates, fn (string $url): bool => $url !== $start && $this->isCandidate($url))));
        $found = count($candidates);

        // 2. Each listing page (robots.txt and the page cap first). With a pattern, listing pages linked from a listing
        // page join the queue too: some sitemaps leave listings out (Grocasa, 01/12/2026).
        $listings = [];
        $queued = array_fill_keys($candidates, true);
        $refs = [];
        while (($url = array_shift($candidates)) !== null) {
            if ($this->requests >= $max) {
                $complete = false;
                $this->notes[] = __('importacion.errors.page_cap', ['n' => $max]);
                break;
            }
            // The same listing under another URL (another slug): skip it once its reference has been read.
            if (! $this->allowed($url) || array_intersect(explode('/', (string) parse_url($url, PHP_URL_PATH)), $refs) !== []) {
                continue;
            }
            try {
                $html = $this->fetch($url);
            } catch (Throwable $e) {
                $complete = false;
                $this->notes[] = Str::limit($url.': '.$e->getMessage(), 200);

                continue;
            }
            if ($this->pattern !== null) {
                foreach (PageExtractor::links($html, $url) as $link) {
                    if (! isset($queued[$link]) && $this->isCandidate($link)) {
                        $queued[$link] = true;
                        $candidates[] = $link;
                        $found++;
                    }
                }
            }
            $listing = $this->read($html, $url);
            if ($listing === null) {
                continue;   // not a listing page (or nothing usable on it)
            }
            if (($listing['_ref_estable'] ?? false) === true) {
                $refs[] = (string) $listing['referencia'];
            }
            // The same listing in other languages (hreflang): every description, same politeness and cap.
            foreach ($listing['_alternates'] ?? [] as $lang => $alternate) {
                if ($this->requests >= $max || isset($listing['descripciones'][$lang]) || ! $this->sameHost($alternate, $host) || ! $this->allowed($alternate)) {
                    continue;
                }
                try {
                    $other = PageExtractor::extract($this->fetch($alternate), $alternate);
                    $listing['descripciones'][$lang] = $other['descripciones'][$other['_lang']] ?? null;
                    $listing['titulos'][$lang] = $other['titulos'][$other['_lang']] ?? null;
                } catch (Throwable $e) {
                    $this->notes[] = Str::limit($alternate.': '.$e->getMessage(), 200);
                }
            }
            $listings[] = $listing;
        }

        return ['listings' => $listings, 'pages' => $this->requests, 'complete' => $complete, 'ai' => $this->aiCalls, 'notes' => $this->notes, 'candidates' => $found];
    }

    /**
     * Opens again a listing that the last read did not find (before retiring it): the listing if the page still shows
     * one, false if it is gone (404/410, redirected away, not a listing any more), null if it cannot be checked now.
     *
     * @return array<string, mixed>|false|null
     */
    public function recheck(string $url): array|false|null
    {
        if ($this->requests >= (int) config('importacion.web.max_paginas', 150) || ! $this->sameHost($url, $this->host) || ! $this->allowed($url)) {
            return null;
        }
        try {
            $response = $this->request($url);
        } catch (Throwable) {
            return null;
        }
        if (in_array($response->status(), [404, 410], true)) {
            return false;
        }
        if (! $response->successful()) {
            return null;
        }

        return $this->read($response->body(), $url) ?? false;
    }

    public function requests(): int
    {
        return $this->requests;
    }

    /** Listing data of a page (markup, then the AI for what is missing); null when the page is not a listing. */
    private function read(string $html, string $url): ?array
    {
        $listing = self::guess(PageExtractor::extract($html, $url));
        $missing = array_filter(['precio', 'operacion', 'tipo', 'municipio', 'm2', 'habitaciones'], fn (string $k): bool => blank($listing[$k] ?? null));
        // Without a pattern every link is a candidate: only pages showing a price go to the AI.
        $looksLikeListing = $this->pattern !== null || filled($listing['precio']) || preg_match('/\d[\d.]{2,}\s?(€|eur)/iu', PageExtractor::text($html, 20000));
        if ($missing !== [] && $this->aiEnabled && $looksLikeListing) {
            try {
                $this->aiCalls++;
                $read = $this->ai->extract($url, PageExtractor::text($html));
                if (($read['es_inmueble'] ?? true) === false) {
                    return null;
                }
                foreach (ListingFields::KEYS as $key) {   // the AI only fills what the markup left empty
                    if (blank($listing[$key] ?? null) && ! in_array($key, ['url', 'titulo', 'descripcion'], true) && filled($read[$key] ?? null) && is_scalar($read[$key])) {
                        $listing[$key] = $read[$key];
                    }
                }
                foreach ((array) ($read['caracteristicas'] ?? []) as $feature) {
                    $listing['caracteristicas'][] = is_string($feature) ? (ListingFields::feature($feature) ?? Str::ucfirst($feature)) : null;
                }
                $listing = FeedParser::finish($listing);
            } catch (AiQuotaExceeded) {
                $this->aiEnabled = false;
                $this->notes[] = __('importacion.errors.ai_quota');
            } catch (AiUnavailable) {
                // keeps what the markup gave
            }
        }

        return blank($listing['precio'] ?? null) ? null : $listing;
    }

    private function isCandidate(string $url): bool
    {
        return $this->sameHost($url, $this->host) && ($this->pattern === null || self::matches($url, $this->pattern));
    }

    /** Operation and type from the page title / URL when the markup does not say (saves AI calls). */
    private static function guess(array $listing): array
    {
        $haystack = Str::lower(Str::ascii(($listing['titulo'] ?? '').' '.($listing['url'] ?? '')));
        $listing['operacion'] ??= match (true) {
            (bool) preg_match('/vacacion|temporada|holiday/', $haystack) => 'alquiler-temporal',
            (bool) preg_match('/alquil|arrend|for-rent|to-rent|\brent\b/', $haystack) => 'alquiler',
            (bool) preg_match('/venta|vende|for-sale|\bsale\b|comprar/', $haystack) => 'venta',
            default => null,
        };
        if (blank($listing['tipo']) && preg_match('/\b(piso|apartamento|atico|duplex|estudio|chalet|villa|adosado|pareado|casa|finca|local|oficina|nave|terreno|solar|parcela|garaje|edificio)\b/', $haystack, $m)) {
            $listing['tipo'] = $m[1];
        }

        return $listing;
    }

    /** «*» = anything. A pattern without scheme is matched against the path (+ query). */
    public static function matches(string $url, string $pattern): bool
    {
        $subject = preg_match('~^https?://~i', $pattern) ? $url : (parse_url($url, PHP_URL_PATH) ?? '/').(($q = parse_url($url, PHP_URL_QUERY)) ? '?'.$q : '');
        $regex = '~^'.str_replace('\*', '.*', preg_quote(trim($pattern), '~')).'$~i';

        return (bool) preg_match($regex, $subject);
    }

    private function fetch(string $url): string
    {
        return $this->request($url)->throw()->body();
    }

    /** One polite request: the pause first, counted against the page cap, size-capped. */
    private function request(string $url): \Illuminate\Http\Client\Response
    {
        if ($this->requests > 0 && $this->pause > 0) {
            Sleep::for($this->pause)->seconds();
        }
        $this->requests++;
        $response = ImportHttp::get($url, 20);
        throw_if(strlen($response->body()) > 5_000_000, new \RuntimeException(__('importacion.errors.too_big', ['url' => $url])));

        return $response;
    }

    /** @return list<string> also «<loc\n >…</loc\n>» (Grocasa's sitemaps break the tags over lines) */
    private function locs(string $xml): array
    {
        preg_match_all('~<loc\s*>\s*(?:<!\[CDATA\[)?\s*([^<\]]+?)\s*(?:\]\]>)?\s*</loc\s*>~i', $xml, $m);

        return array_map(fn (string $u) => html_entity_decode($u, ENT_QUOTES | ENT_XML1), $m[1]);
    }

    private function sameHost(string $url, string $host): bool
    {
        $h = Str::lower((string) parse_url($url, PHP_URL_HOST));

        return $h === $host || 'www.'.$h === $host || $h === 'www.'.$host;
    }

    private function loadRobots(string $start): void
    {
        $p = parse_url($start);
        try {
            $response = ImportHttp::get(($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '').'/robots.txt', 15);
            $this->requests++;
        } catch (Throwable) {
            $this->requests++;

            return;   // unreachable robots.txt = no rules
        }
        if (! $response->successful()) {
            return;
        }
        $groups = [];
        $agents = [];
        $inRules = false;
        foreach (preg_split('/\R/', $response->body()) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*/', '', $line));
            if (! str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = Str::lower($key);
            if ($key === 'user-agent') {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = Str::lower($value);
                foreach ($agents as $a) {
                    $groups[$a] ??= ['allow' => [], 'disallow' => [], 'delay' => null];
                }

                continue;
            }
            $inRules = true;
            foreach ($agents as $a) {
                match ($key) {
                    'allow' => $value !== '' ? $groups[$a]['allow'][] = $value : null,
                    'disallow' => $value !== '' ? $groups[$a]['disallow'][] = $value : null,
                    'crawl-delay' => $groups[$a]['delay'] = is_numeric($value) ? (float) $value : null,
                    default => null,
                };
            }
        }
        $group = $groups['clartobot'] ?? $groups['*'] ?? null;
        if ($group !== null) {
            $this->robots = ['allow' => $group['allow'], 'disallow' => $group['disallow']];
            $this->pause = max($this->pause, (float) ($group['delay'] ?? 0));
        }
    }

    /** Longest matching rule wins; Allow wins a tie. */
    private function allowed(string $url): bool
    {
        $path = (parse_url($url, PHP_URL_PATH) ?: '/').(($q = parse_url($url, PHP_URL_QUERY)) ? '?'.$q : '');
        $best = ['len' => -1, 'allow' => true];
        foreach (['allow' => true, 'disallow' => false] as $kind => $allow) {
            foreach ($this->robots[$kind] as $rule) {
                $regex = '~^'.str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '~')).'~';
                if (preg_match($regex, $path) && (strlen($rule) > $best['len'] || (strlen($rule) === $best['len'] && $allow))) {
                    $best = ['len' => strlen($rule), 'allow' => $allow];
                }
            }
        }

        return $best['allow'];
    }
}
