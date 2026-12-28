<?php

namespace App\Livewire;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Liberu\Foundation\OrganizationsFilament\App\Resources\TeamMemberResource;
use Liberu\RealEstate\MatchingFilament\Resources\MatchProfileResource;
use Liberu\RealEstate\MediaAndDocumentsFilament\Resources\MediaDocumentResource;
use Liberu\RealEstate\PropertiesFilament\Resources\PropertyResource;
use Liberu\RealEstate\ValuationsFilament\Resources\ValuationResource;
use Livewire\ComponentHook;

/**
 * Filament checks the policy for its own create, edit and delete actions, but not
 * for the custom actions of a resource. This applies the policy of the resource to
 * the table actions and page header actions that declare no authorization.
 *
 * shortcut: actions placed inside a form or infolist schema are not covered; extend
 * this when a module adds one.
 */
class AuthorizeResourceActions extends ComponentHook
{
    /** Actions that change nothing in the record, or only the user's own list. */
    private const array UNCHECKED_ACTIONS = [
        PropertyResource::class => ['favorite', 'similar', 'tax_estimate'],
        MatchProfileResource::class => ['recommend_properties'],
        MediaDocumentResource::class => ['brochure'],
        ValuationResource::class => ['property_estimate', 'mortgage_estimate', 'rental_yield_estimate'],
        // Every request to this resource already requires being able to manage the team.
        TeamMemberResource::class => ['addMember', 'changeRole', 'removeMember', 'setRole'],
    ];

    public function call(): void
    {
        $this->authorizeActions();
    }

    public function render(): void
    {
        $this->authorizeActions();
    }

    private function authorizeActions(): void
    {
        $page = $this->component;

        if (! $page instanceof Page) {
            return;
        }

        $actions = $page->getCachedHeaderActions();

        if ($page instanceof HasTable) {
            $actions = [...$actions, ...array_values($page->getTable()->getFlatActions()), ...array_values($page->getTable()->getFlatBulkActions())];
        }

        foreach ($actions as $action) {
            foreach ($action instanceof ActionGroup ? $action->getFlatActions() : [$action] as $flatAction) {
                $this->authorizeAction($flatAction, $page);
            }
        }
    }

    private function authorizeAction(Action $action, Page $page): void
    {
        $resource = $page::getResource();

        if ($action->hasAuthorization() || in_array($action->getName(), self::UNCHECKED_ACTIONS[$resource] ?? [], true)) {
            return;
        }

        // Filament's own actions keep their default; anything else needs permission to change the resource.
        $action->authorize(fn (Action $action): Response => $page->getDefaultActionAuthorizationResponse($action)
            ?? $this->response($action, $resource));
    }

    /** @param class-string<resource> $resource */
    private function response(Action $action, string $resource): Response
    {
        $record = $action->getRecord();

        if ($record === null && ! $action->isBulk()) {
            return $resource::getCreateAuthorizationResponse();
        }

        return $resource::getEditAuthorizationResponse($record instanceof Model ? $record : new ($resource::getModel()));
    }
}
