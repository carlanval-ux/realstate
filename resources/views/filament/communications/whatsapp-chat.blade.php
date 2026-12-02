{{-- WhatsApp window of a client or a collaborator (App\Filament\Communications\WhatsAppChat): chat + box to write. --}}
@use('App\Models\Communication')
@php
    $tz = 'Europe/Madrid';
    $today = now($tz)->toDateString();
    $yesterday = now($tz)->subDay()->toDateString();
    $ticks = ['pendiente' => '🕓', 'enviado' => '✓', 'entregado' => '✓✓', 'leido' => '✓✓', 'error' => '⚠'];
    $tickColor = ['leido' => '#0ea5e9', 'error' => '#dc2626', 'pendiente' => '#d97706'];
    $lastId = $items->last()?->getKey() ?? 0;
    $day = null;
@endphp
<div wire:poll.5s.visible style="display:flex;flex-direction:column;gap:.6rem" x-data x-intersect.once="$wire.markSeen()">
    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.25rem 1rem;font-size:.8rem">
        <strong>{{ $name }}</strong>
        <span style="opacity:.75">{{ $phone ?? '—' }}</span>
        <span style="display:inline-flex;align-items:center;gap:.3rem;opacity:.75">
            <span style="width:.5rem;height:.5rem;border-radius:999px;background:{{ $lineOk ? '#16a34a' : '#d97706' }}"></span>
            {{ __('chat_whatsapp.line', ['status' => $lineLabel]) }}
        </span>
        @if ($kind === 'colaborador')
            <span style="opacity:.6">{{ __('chat_whatsapp.not_ghl') }}</span>
        @endif
    </div>

    <div wire:key="whatsapp-chat-hilo-{{ $lastId }}" x-data x-init="$nextTick(() => $el.scrollTop = $el.scrollHeight)"
         style="display:flex;flex-direction:column;gap:.35rem;height:26rem;overflow-y:auto;padding:.75rem;border-radius:.75rem;background:rgba(37,211,102,.06);border:1px solid rgba(127,127,127,.15)">
        @forelse ($items as $m)
            @php
                $out = $m->direction === Communication::OUT;
                $at = ($m->sent_at ?? $m->created_at)?->timezone($tz);
                $date = $at?->toDateString();
                $source = 'chat_whatsapp.sources.'.($m->source ?: 'otro');
                $who = $out ? ($m->author?->name ?? (\Illuminate\Support\Facades\Lang::has($source) ? __($source) : __('chat_whatsapp.sources.otro'))) : null;
            @endphp
            @if ($date !== $day)
                @php $day = $date; @endphp
                <div style="align-self:center;margin:.35rem 0;padding:.15rem .6rem;border-radius:999px;font-size:.7rem;background:rgba(127,127,127,.15)">
                    {{ $date === $today ? __('chat_whatsapp.today') : ($date === $yesterday ? __('chat_whatsapp.yesterday') : $at?->format('d/m/Y')) }}
                </div>
            @endif
            <div wire:key="wa-{{ $m->getKey() }}" style="align-self:{{ $out ? 'flex-end' : 'flex-start' }};max-width:80%;padding:.4rem .65rem;border-radius:.75rem;{{ $out ? 'border-bottom-right-radius:.2rem' : 'border-bottom-left-radius:.2rem' }};font-size:.875rem;line-height:1.4;white-space:pre-wrap;word-break:break-word;background:{{ $out ? 'rgba(37,211,102,.22)' : 'rgba(127,127,127,.16)' }};{{ $m->status === 'error' ? 'outline:1px solid #dc2626' : '' }}">{{ $m->body }}<div style="margin-top:.2rem;font-size:.68rem;opacity:.8;text-align:right;white-space:nowrap">@if ($who){{ $who }} · @endif{{ $at?->format('H:i') }}@if ($out) <span title="{{ $m->statusLabel() }}" style="color:{{ $tickColor[$m->status] ?? 'inherit' }};font-weight:600">{{ $ticks[$m->status] ?? '' }} {{ $m->statusLabel() }}</span>@endif</div>@if ($m->status === 'error' && $m->error)<div style="font-size:.7rem;color:#dc2626">{{ $m->error }}</div>@endif</div>
        @empty
            <p style="margin:auto;font-size:.875rem;opacity:.7;text-align:center">{{ __('chat_whatsapp.empty') }}</p>
        @endforelse
    </div>

    @if ($phone)
        <div style="display:flex;gap:.5rem;align-items:flex-end">
            <textarea wire:model="body" rows="2" maxlength="{{ \App\Filament\Communications\WhatsAppChat::MAX_LENGTH }}"
                      placeholder="{{ __('chat_whatsapp.placeholder') }}" aria-label="{{ __('chat_whatsapp.placeholder') }}"
                      x-on:keydown.enter="if (! $event.shiftKey) { $event.preventDefault(); $wire.send() }"
                      class="fi-input" style="flex:1;resize:vertical;min-height:2.6rem;padding:.5rem .75rem;border-radius:.6rem;border:1px solid rgba(127,127,127,.35);background:transparent;font-size:.875rem"></textarea>
            {{-- type="button": the window can sit inside a record's form (collaborator), which must not be submitted --}}
            <x-filament::button type="button" wire:click="send" icon="heroicon-m-paper-airplane" color="success" wire:loading.attr="disabled" wire:target="send">
                {{ __('chat_whatsapp.send') }}
            </x-filament::button>
        </div>
        <p style="font-size:.72rem;opacity:.65;margin:0">{{ __('chat_whatsapp.hint') }}</p>
    @else
        <p style="font-size:.85rem;color:#d97706;margin:0">{{ $kind === 'colaborador' ? __('chat_whatsapp.no_phone_collaborator') : __('chat_whatsapp.no_phone_client') }}</p>
    @endif
</div>
