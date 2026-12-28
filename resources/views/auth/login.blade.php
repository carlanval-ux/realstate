<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <h1 class="sr-only">{{ __('Login') }}</h1>

        <x-validation-errors id="login-errors" class="mb-4" />

        @if (session('status'))
            <div class="cs-status mb-4" role="status">
                {{ session('status') }}
            </div>
        @endif

        <form method="POST" action="{{ route('login') }}">
            @csrf

            <div>
                <x-label for="email" value="{{ __('Email') }}" />
                <x-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autofocus autocomplete="username" :aria-invalid="$errors->has('email') ? 'true' : null" :aria-describedby="$errors->has('email') ? 'login-errors' : null" />
            </div>

            <div class="mt-4">
                <x-label for="password" value="{{ __('Password') }}" />
                <x-input id="password" class="block mt-1 w-full" type="password" name="password" required autocomplete="current-password" :aria-invalid="$errors->hasAny(['email', 'password']) ? 'true' : null" :aria-describedby="$errors->hasAny(['email', 'password']) ? 'login-errors' : null" />
            </div>

            <div class="block mt-2">
                <label for="remember_me" class="flex items-center min-h-11">
                    <x-checkbox id="remember_me" name="remember" />
                    <span class="ml-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Remember me') }}</span>
                </label>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-2 mt-2">
                @if (Route::has('password.request'))
                    <a class="inline-flex items-center min-h-11 underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-[#2E7D5C]" href="{{ route('password.request') }}">
                        {{ __('Forgot your password?') }}
                    </a>
                @endif

                <x-button>
                    {{ __('Login') }}
                </x-button>
            </div>
        </form>

        @unless (config('app.staff_only'))
            <x-socialstream />
        @endunless
    </x-authentication-card>
</x-guest-layout>
