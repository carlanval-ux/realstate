<?php

namespace App\Actions;

use Liberu\Foundation\Identity\Socialstream\Actions\GenerateRedirectForProvider as ModuleAction;
use Symfony\Component\HttpFoundation\RedirectResponse;

class GenerateRedirectForProvider extends ModuleAction
{
    public function generate(string $provider): RedirectResponse
    {
        // Read back by SpaAwareOAuthResponse once the provider calls back.
        session(['socialstream.spa_redirect' => request()->boolean('spa')]);

        return parent::generate($provider);
    }
}
