<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Message;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Communications\Communications;
use App\Filament\Capture\OpportunityPage;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Owners\Responsible;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Notices to the team, and to nobody else: the bell and, to whoever has to do something at a given time, also WhatsApp
 * (their number of «Informe semanal») and e-mail. Those go once each, whatever happens, and never at night, on a weekend or on a holiday.
 */
final class Notices
{
    /** @return Collection<int, User> the people of the company who hold the permission, also with the module off: opt-outs do not wait for it */
    public static function people(int $teamId, string $permission): Collection
    {
        return Team::query()->find($teamId)?->allUsers()->filter(fn (User $user): bool => IntelligenceAccess::allows($user, $teamId, $permission))->values() ?? collect();
    }

    public static function toOperators(int $teamId, string $title, string $body): void
    {
        foreach (self::people($teamId, CaptureAccess::OPERATE) as $user) {
            rescue(fn () => Notification::make()->warning()->title($title)->body($body)->sendToDatabase($user), report: true);
        }
    }

    /**
     * To whoever carries it (or had that appointment), once per key. While simulating only the bell rings.
     *
     * @param  ?string  $action  the action its screen opens with
     * @param  bool  $outside  also by WhatsApp and e-mail
     */
    public static function closer(Opportunity $on, string $key, string $title, ?string $detail = null, ?User $to = null, ?string $action = null, bool $outside = true): void
    {
        $mark = Message::query()->firstOrCreate(['clave' => 'aviso:'.$key], ['team_id' => $on->team_id, 'opportunity_id' => $on->getKey(), 'direccion' => 'int', 'etapa' => 'aviso', 'estado' => 'interno', 'enviado_en' => now()]);
        if (! $mark->wasRecentlyCreated) {
            return;
        }
        $user = $to ?? $on->responsable;
        self::about($on, $title, $detail === null ? null : str_replace("\n", ' · ', $detail), $user, $action);
        if (! $outside || ! $user instanceof User || Settings::forTeam($on->team_id)->get('simulacion')) {
            return;
        }
        $id = $on->getKey();
        $body = implode("\n", array_filter([$title, implode(' · ', array_filter([$on->reference(), $on->person(), $on->phone(), $on->town()])), $detail, self::url($on, $action)]));
        dispatch(function () use ($id, $user, $title, $body, $key): void {
            $on = Opportunity::query()->find($id);
            if ($on === null) {
                return;
            }
            Responsible::whatsApp($on->team_id, $user, $body, 'captacion:'.$key.':wa', $on);
            rescue(fn () => Communications::send($on->team_id, null, 'email', (string) $user->email, $body, ['key' => 'captacion:'.$key.':mail', 'source' => 'captacion', 'subject' => $title.' · '.$on->reference(), 'related' => $on]), report: true);
        })->afterCommit()->delay(Clock::next(now(), ...Clock::TEAM));
    }

    public static function url(Opportunity $on, ?string $action = null): string
    {
        return OpportunityPage::getUrl(['oportunidad' => $on->getKey(), ...($action === null ? [] : ['action' => $action])], panel: 'admin', tenant: Team::query()->find($on->team_id));
    }

    /** To whoever carries it. */
    public static function about(Opportunity $on, string $title, ?string $detail = null, ?User $user = null, ?string $action = null): void
    {
        $user ??= $on->responsable;
        $body = implode(' · ', array_filter([$on->reference(), $on->town(), $detail]));
        if (! $user instanceof User) {
            self::toOperators($on->team_id, $title, $body);

            return;
        }
        rescue(fn () => Notification::make()->info()->title($title)->body($body)
            ->actions([Action::make('abrir')->label(__('captacion.abrir'))->url(self::url($on, $action))])
            ->sendToDatabase($user), report: true);
    }
}
