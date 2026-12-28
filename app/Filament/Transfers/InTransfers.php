<?php

declare(strict_types=1);

namespace App\Filament\Transfers;

use App\Models\User;
use App\Transfers\TransferAccess;
use App\Transfers\TransferException;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\ConcurrencyErrorDetector;
use PDOException;

/** What the screens of «Traspasos» share: whose company, who is asking and how a refusal is told. */
trait InTransfers
{
    /** None: without this the strip on top shows the group that NavigationGroups left on Filament's own class. */
    public static function getNavigationGroup(): ?string
    {
        return null;
    }

    protected static function may(string ...$permissions): bool
    {
        return TransferAccess::allows(auth()->user(), Filament::getTenant()?->getKey(), ...$permissions);
    }

    protected static function team(): int
    {
        return (int) Filament::getTenant()?->getKey();
    }

    protected static function person(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Does it, or says why it cannot be done and stops there with everything as it was typed.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws Halt
     */
    protected static function orSay(Closure $work): mixed
    {
        try {
            return $work();
        } catch (TransferException|PDOException $e) {
            // Two at once: the database lets only one of them write, and the other finds it locked.
            if ($e instanceof PDOException) {
                $e = (new ConcurrencyErrorDetector())->causedByConcurrencyError($e) ? new TransferException('ocupado', previous: $e) : throw $e;
            }
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw (new Halt())->rollBackDatabaseTransaction();
        }
    }

    /** @param  string  $texts  the file of lang with its «hecho» */
    protected static function done(string $what, string $texts = 'traspasos'): void
    {
        Notification::make()->success()->title(__($texts.'.hecho.'.$what))->send();
    }
}
