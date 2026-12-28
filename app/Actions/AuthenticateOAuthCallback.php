<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use JoelButcher\Socialstream\Actions\AuthenticateOAuthCallback as PackageAction;
use JoelButcher\Socialstream\Socialstream;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

class AuthenticateOAuthCallback extends PackageAction
{
    /**
     * Both steps use the user of the connected account. The package looks the
     * user up again by email, and Telegram accounts have no provider to do it.
     */
    protected function loginPipeline(Request $request, Authenticatable $user): Pipeline
    {
        /** @var User $user */
        return (new Pipeline(app()))->send($request)->through([
            function (Request $request, callable $next) use ($user) {
                if ($user->hasEnabledTwoFactorAuthentication()) {
                    $request->session()->put(['login.id' => $user->getAuthIdentifier(), 'login.remember' => false]);
                    TwoFactorAuthenticationChallenged::dispatch($user);

                    return redirect()->route('two-factor.login');
                }

                $this->guard->login($user, Socialstream::hasRememberSessionFeatures());

                return $next($request);
            },
            PrepareAuthenticatedSession::class,
        ]);
    }
}
