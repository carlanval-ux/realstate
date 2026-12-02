<?php

declare(strict_types=1);

namespace App\Filament;

use App\Ai\AiClient;
use App\Collaborators\CollaboratorAccess;
use App\Filament\Colaboradores\Pages\CollaboratorManual;
use App\Filament\Pages\UserManual;
use App\Processes\Assistant\Text;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Throwable;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Floating «Preguntar a CLARTO» chat on every page of the staff panels and of the collaborator panel (render hook
 * BODY_END, see ClartoServiceProvider). Stateless on the server: the conversation lives in the browser tab
 * (sessionStorage) and each question returns, at once, the entries the manual search finds among the sections of the
 * active modules, plus the records of the panel the question names that the person asking may open (PanelDataSearch).
 * Staff get the staff manual; an external collaborator only ever gets the collaborators' manual and their own records.
 */
final class ManualChat extends Component
{
    public const PANELS = ['admin', 'app', CollaboratorAccess::PANEL];

    public const MAX_QUESTION = 300;

    /** Seconds the person waits for the AI before keeping the links only. */
    public const AI_TIMEOUT = 25;

    private const SYSTEM = <<<'TXT'
        Eres «Preguntar a CLARTO», la ayuda del panel de gestión de CLARTO (inmobiliaria). Contesta en español, :trato.
        Reglas:
        - Usa SOLO lo que dicen los apartados del manual [M…]. No inventes pantallas, botones, campos, plazos ni datos.
        - Explica dónde y cómo hacerlo: menú, pantalla, botón y campos, con los nombres exactos del manual. Breve: como mucho 7 líneas, con pasos numerados si hay pasos. Sin markdown.
        - Elige de las pantallas [P…] como mucho 2 a las que debe ir la persona para hacerlo, la principal primero. Solo números de la lista.
        - «crear»: true si lo que pide es dar de alta o crear algo nuevo en esa pantalla.
        - Devuelve SOLO JSON: {"respuesta": "…", "pantallas": [números], "crear": true|false}
        - Si el manual no responde la pregunta: {"respuesta": "SIN_RESPUESTA", "pantallas": [las pantallas relacionadas, si las hay], "crear": false}
        TXT;

    /** Manual page of the panel (and tenant) the chat was rendered on: answers link there. */
    #[Locked]
    public string $manualUrl = '';

    /** Collaborator panel: informal wording («tú») and the collaborators' manual. */
    #[Locked]
    public bool $forCollaborators = false;

    /** Panel the chat was rendered on: data is only searched while the request is still in that panel. */
    #[Locked]
    public string $panelId = '';

    /**
     * The panel's menu as the person asking sees it (PanelScreens), taken on the page itself: a Livewire update runs
     * without the middleware that translates the menu. Locked: no screen they may not open can be slipped in.
     *
     * @var list<array{label: string, group: string, url: string, terms: string, group_terms: string}>
     */
    #[Locked]
    public array $screens = [];

    public function mount(): void
    {
        $page = ManualGlobalSearchProvider::manualPage() ?? UserManual::class;
        $this->forCollaborators = $page::MANUAL === CollaboratorManual::MANUAL;
        $this->manualUrl = $page::getUrl();
        $this->panelId = (string) Filament::getCurrentPanel()?->getId();
        $this->screens = PanelScreens::forCurrentUser();
    }

    /** Shown only to signed-in users, on the panels whose menu has a manual. */
    public static function renders(): bool
    {
        $panel = Filament::getCurrentPanel();

        return auth()->check() && $panel !== null && in_array($panel->getId(), self::PANELS, true)
            && ManualGlobalSearchProvider::manualPage() !== null;
    }

    /**
     * The screens of the panel the question is about («Abrir Colaboradores», each with its section of the manual), the
     * manual's sections that explain it and, under «En tus datos», the records of this panel it names
     * (PanelDataSearch: the screens' own queries and policies, so only what the person asking may open).
     *
     * @return array{screens: list<array{label: string, group: string, url: string, manual: string}>, entries: list<array{title: string, section: string, excerpt: string, url: string}>, records: list<array{title: string, category: string, details: string, url: string}>}
     */
    public function ask(string $question): array
    {
        abort_unless(auth()->check(), 403);
        $question = mb_substr(trim($question), 0, self::MAX_QUESTION);
        // Decided by who asks, not by the page: a collaborator never searches the staff manual.
        $manual = $this->forCollaborators || CollaboratorAccess::isCollaborator(auth()->user()) ? CollaboratorManual::class : UserManual::class;
        $screens = $question === '' || Filament::getCurrentPanel()?->getId() !== $this->panelId ? [] : PanelScreens::search($question, $this->screens);

        $samePanel = Filament::getCurrentPanel()?->getId() === $this->panelId;

        return ['screens' => array_map(fn (array $screen): array => $this->screenLink($screen, $manual), $screens),
            'records' => $question === '' ? [] : PanelDataSearch::search($question, $this->panelId),
            'ai' => $question !== '' && AiClient::forReading()->missingConfiguration() === null,
            'entries' => array_map(fn (array $entry): array => [
                'title' => $entry['title'],
                'section' => $entry['section'] !== $entry['title'] ? $entry['section'] : '',
                'excerpt' => $entry['excerpt'],
                // No «?buscar=»: the page filter wants every word, a sentence would hide the very section linked.
                'url' => $this->manualUrl.'#'.$entry['anchor'],
                // The screen the section explains («Abrir Solicitudes de inmuebles»), when it is in this person's menu.
                'screen' => $samePanel ? $this->screenOfSection($entry, $manual) : null,
            ], $question === '' ? [] : $manual::search($question, limit: 3, minCoverage: 0.5))];
    }

    /**
     * The answer itself, written by the AI from the manual sections that best match the question and the menu of the
     * person asking: the steps, and the screens (their own menu only, by number: the model cannot invent a link) where
     * to do it. The question is masked (DNI, IBAN, e-mail, phone) first; no records of the panel are ever sent.
     * Free models first, then OpenCode; never the paid fallback. Empty answer when the AI is off, fails or the manual
     * does not say.
     *
     * @return array{answer: string, screens: list<array{label: string, group: string, url: string, manual: string, create: string}>}
     */
    public function explain(string $question): array
    {
        abort_unless(auth()->check(), 403);
        $none = ['answer' => '', 'screens' => []];
        $question = Text::mask(mb_substr(trim($question), 0, self::MAX_QUESTION));
        $ai = AiClient::forReading();
        if ($question === '' || $ai->missingConfiguration() !== null) {
            return $none;
        }
        $manual = $this->forCollaborators || CollaboratorAccess::isCollaborator(auth()->user()) ? CollaboratorManual::class : UserManual::class;
        $screens = Filament::getCurrentPanel()?->getId() === $this->panelId ? $this->screens : [];
        $passages = $manual::search($question, limit: 4, minCoverage: 0.34);
        if ($passages === [] && $screens === []) {
            return $none;
        }

        $prompt = "Pregunta: {$question}\n\nApartados del manual:\n"
            .collect($passages)->map(fn (array $p, int $i): string => '[M'.($i + 1).'] '.$p['title']."\n".$p['text'])->implode("\n\n")
            ."\n\nPantallas de su menú:\n"
            .collect($screens)->map(fn (array $s, int $i): string => '[P'.($i + 1).'] '.$s['label'].($s['group'] !== '' ? ' ('.$s['group'].')' : ''))->implode("\n");
        $system = str_replace(':trato', $manual === CollaboratorManual::class ? 'tuteando' : 'tratando de usted', self::SYSTEM);
        try {
            $reply = $ai->complete('writing', $system, $prompt, paidFallback: false, timeout: self::AI_TIMEOUT);
        } catch (Throwable $e) {
            report($e);

            return $none;
        }

        $json = json_decode(preg_match('/\{.*\}/s', $reply['content'], $m) === 1 ? $m[0] : '', true);
        $answer = trim(str_replace(['**', '__'], '', (string) data_get($json, 'respuesta', '')));
        $picked = collect((array) data_get($json, 'pantallas', []))->map(fn ($n): int => (int) $n)
            ->filter(fn (int $n): bool => isset($screens[$n - 1]))->unique()->take(2)
            ->map(fn (int $n): array => $this->screenLink($screens[$n - 1], $manual, (bool) data_get($json, 'crear', false)))->values()->all();

        return ['answer' => $answer === '' || str_contains($answer, 'SIN_RESPUESTA') ? '' : mb_substr($answer, 0, 1500), 'screens' => $picked];
    }

    /** @param array{label: string, group: string, url: string} $screen */
    private function screenLink(array $screen, string $manual, bool $withCreate = false): array
    {
        $anchor = PanelScreens::manualAnchor($screen['label'], $manual, $this->screens);

        return ['label' => $screen['label'], 'group' => $screen['group'], 'url' => $screen['url'],
            'manual' => $anchor === null ? '' : $this->manualUrl.'#'.$anchor,
            'create' => $withCreate ? self::createUrl($screen['url']) : ''];
    }

    /** «{list}/create» when that page exists (its own authorization still applies when opened). */
    private static function createUrl(string $url): string
    {
        $create = rtrim($url, '/').'/create';
        try {
            app('router')->getRoutes()->match(Request::create($create));
        } catch (Throwable) {
            return '';
        }

        return $create;
    }

    /**
     * The screen a manual entry (or the «##» section it belongs to) is about: a screen of the menu whose own section of
     * the manual is that one.
     *
     * @param  array{title: string, section: string, anchor: string}  $entry
     * @return array{label: string, url: string}|null
     */
    private function screenOfSection(array $entry, string $manual): ?array
    {
        foreach (array_unique([$entry['title'], $entry['section']]) as $title) {
            foreach (PanelScreens::search($title, $this->screens, 3) as $screen) {
                if (PanelScreens::manualAnchor($screen['label'], $manual, $this->screens) === UserManual::anchor($title)) {
                    return ['label' => $screen['label'], 'url' => $screen['url']];
                }
            }
        }

        return null;
    }

    public function render(): View
    {
        return view('filament.manual-chat');
    }
}
