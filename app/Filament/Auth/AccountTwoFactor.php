<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use SensitiveParameter;

/**
 * The second step of the panel login, with the authenticator app and recovery
 * codes that the user already set up in their account.
 */
final class AccountTwoFactor extends AppAuthentication
{
    public function isEnabled(Authenticatable $user): bool
    {
        return $user->hasEnabledTwoFactorAuthentication();
    }

    public function isRecoverable(): bool
    {
        return true;
    }

    public function getSecret(mixed $user): string
    {
        return Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
    }

    public function verifyCode(#[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null, bool $shouldPreventCodeReuse = false): bool
    {
        return app(TwoFactorAuthenticationProvider::class)->verify($secret, $code);
    }

    /** Each recovery code works once. */
    public function verifyRecoveryCode(#[SensitiveParameter] string $recoveryCode, mixed $user = null): bool
    {
        return DB::transaction(function () use ($recoveryCode, $user): bool {
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());

            foreach ($user->recoveryCodes() as $code) {
                if (hash_equals($code, $recoveryCode)) {
                    $user->replaceRecoveryCode($code);

                    return true;
                }
            }

            return false;
        });
    }

    /** The setup stays in the account pages. */
    public function getManagementSchemaComponents(): array
    {
        return [];
    }
}
