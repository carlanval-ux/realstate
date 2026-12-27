@if ($errors->has('socialstream'))
@elseif ($errors->any())
    <div {{ $attributes->merge(['class' => 'cs-errors', 'role' => 'alert']) }}>
        <div class="cs-errors__title">{{ __('Whoops! Something went wrong.') }}</div>

        <ul>
            @foreach ($errors->getMessages() as $field => $messages)
                @foreach ($messages as $message)
                    <li id="error-{{ $field }}-{{ $loop->index }}">{{ $message }}</li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif
