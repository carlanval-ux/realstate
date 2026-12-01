<?php

declare(strict_types=1);

namespace App\Filament;

use App\Collaborators\CollaboratorAccess;
use App\Filament\Colaboradores\Pages\CollaboratorManual;
use App\Filament\Pages\UserManual;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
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

        return ['screens' => array_map(function (array $screen) use ($manual): array {
            $anchor = PanelScreens::manualAnchor($screen['label'], $manual, $this->screens);

            return ['label' => $screen['label'], 'group' => $screen['group'], 'url' => $screen['url'], 'manual' => $anchor === null ? '' : $this->manualUrl.'#'.$anchor];
        }, $screens), 'records' => $question === '' ? [] : PanelDataSearch::search($question, $this->panelId), 'entries' => array_map(fn (array $entry): array => [
            'title' => $entry['title'],
            'section' => $entry['section'] !== $entry['title'] ? $entry['section'] : '',
            'excerpt' => $entry['excerpt'],
            // No «?buscar=»: the page filter wants every word, a sentence would hide the very section linked.
            'url' => $this->manualUrl.'#'.$entry['anchor'],
        ], $question === '' ? [] : $manual::search($question, limit: 3, minCoverage: 0.5))];
    }

    public function render(): View
    {
        return view('filament.manual-chat');
    }
}
