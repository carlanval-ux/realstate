<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Opportunity;
use App\Filament\Capture\OpportunityPage;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Liberu\Foundation\Organizations\Models\Team;

/** Notices inside the panel (the bell). Nothing here reaches anybody outside the team. */
final class Notices
{
    /** @return Collection<int, User> the people of the company who hold the permission */
    public static function people(int $teamId, string $permission): Collection
    {
        return Team::query()->find($teamId)?->allUsers()->filter(fn (User $user): bool => CaptureAccess::allows($user, $teamId, $permission))->values() ?? collect();
    }

    public static function toOperators(int $teamId, string $title, string $body): void
    {
        foreach (self::people($teamId, CaptureAccess::OPERATE) as $user) {
            rescue(fn () => Notification::make()->warning()->title($title)->body($body)->sendToDatabase($user), report: true);
        }
    }

    /** To whoever carries it. */
    public static function about(Opportunity $on, string $title, ?string $detail = null): void
    {
        $user = $on->responsable;
        $body = implode(' · ', array_filter([$on->reference(), $on->town(), $detail]));
        if (! $user instanceof User) {
            self::toOperators($on->team_id, $title, $body);

            return;
        }
        rescue(fn () => Notification::make()->info()->title($title)->body($body)
            ->actions([Action::make('abrir')->label(__('captacion.abrir'))->url(OpportunityPage::getUrl(['oportunidad' => $on->getKey()], panel: 'admin', tenant: Team::query()->find($on->team_id)))])
            ->sendToDatabase($user), report: true);
    }
}
