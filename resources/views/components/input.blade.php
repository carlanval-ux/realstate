@props(['disabled' => false])

@php
    // Ids of the matching messages rendered by <x-validation-errors>.
    $name = $attributes->get('name', '');
    $errorIds = collect($errors->get($name))->keys()->map(fn (int $index): string => "error-{$name}-{$index}")->implode(' ');
@endphp

<input {{ $disabled ? 'disabled' : '' }} {!! $attributes->merge(['class' => 'cs-input', 'aria-invalid' => $errorIds ? 'true' : null, 'aria-describedby' => $errorIds ?: null]) !!}>
