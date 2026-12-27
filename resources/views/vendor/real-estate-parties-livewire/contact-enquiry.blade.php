<div>
    @if ($submitted)
        <p role="status" tabindex="-1" class="mb-4">Thank you. We will be in touch soon.</p>
    @endif

    {{-- Disabling the button drops focus, so it goes to the first invalid field or to the confirmation. --}}
    <form
        x-data
        x-on:submit.prevent="$wire.submit().then(() => $nextTick(() => $root.parentElement.querySelector('[aria-invalid=true], [role=status]')?.focus()))"
        class="grid grid-cols-1 gap-4 sm:grid-cols-2"
    >
        <div class="flex flex-col gap-1">
            <label for="contact-name">Name</label>
            <input id="contact-name" wire:model="name" autocomplete="name" required @error('name') aria-invalid="true" aria-describedby="contact-name-error" @enderror class="w-full rounded border px-3 py-2">
            @error('name') <p id="contact-name-error" role="alert" class="text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="flex flex-col gap-1">
            <label for="contact-email">Email</label>
            <input id="contact-email" type="email" wire:model="email" autocomplete="email" required @error('email') aria-invalid="true" aria-describedby="contact-email-error" @enderror class="w-full rounded border px-3 py-2">
            @error('email') <p id="contact-email-error" role="alert" class="text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="flex flex-col gap-1">
            <label for="contact-phone">Phone</label>
            <input id="contact-phone" type="tel" wire:model="phone" autocomplete="tel" @error('phone') aria-invalid="true" aria-describedby="contact-phone-error" @enderror class="w-full rounded border px-3 py-2">
            @error('phone') <p id="contact-phone-error" role="alert" class="text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="flex flex-col gap-1">
            <label for="contact-interest">I am interested in</label>
            <select id="contact-interest" wire:model="interest" @error('interest') aria-invalid="true" aria-describedby="contact-interest-error" @enderror class="w-full rounded border px-3 py-2">
                <option value="">Please select</option>
                <option value="buying">Buying</option>
                <option value="selling">Selling</option>
                <option value="renting">Renting</option>
                <option value="letting">Letting</option>
                <option value="other">Other</option>
            </select>
            @error('interest') <p id="contact-interest-error" role="alert" class="text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="flex flex-col gap-1 sm:col-span-2">
            <label for="contact-message">Message</label>
            <textarea id="contact-message" rows="4" wire:model="message" required @error('message') aria-invalid="true" aria-describedby="contact-message-error" @enderror class="w-full rounded border px-3 py-2"></textarea>
            @error('message') <p id="contact-message-error" role="alert" class="text-red-700 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="sm:col-span-2">
            <button type="submit" wire:loading.attr="disabled">Send message</button>
        </div>
    </form>
</div>
