@php
    /** «Formulario del propietario» / «Link de registro» (OwnerIntakeController). Inline CSS and JS (nonce), no external resources, no cookies. */
    use App\Models\PropertyTerms;
    use App\Owners\OwnerIntakes;
    $t = fn (string $k, array $r = []) => __('propietarios.formulario.'.$k, $r);
    $c = fn (string $k) => __('propietarios.formulario.campo.'.$k);
    $v = fn (string $k) => $old[$k] ?? null;
    $sel = fn (string $k, string $value) => (string) ($old[$k] ?? '') === $value ? 'selected' : '';
    $rentSet = isset($intake) && OwnerIntakes::rentAlreadySet($intake);
    $mode = $old['rent_mode'] ?? null;
    $hasIban = filled($old['iban_masked'] ?? null);
    $empresa = (array) config('clarto.empresa');
    $contacto = trim(implode(' · ', array_filter([$empresa['telefono'] ?? null, $empresa['correo'] ?? null])));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="referrer" content="no-referrer">
<title>{{ $t('titulo') }} · CLARTO</title>
<style nonce="{{ $nonce }}">
    :root { --petrol: #108474; --terra: #EF6500; --ink: #0B3C4D; --muted: #46626C; --line: #D8ECEA; --bg: #FFFDF9; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--bg); line-height: 1.5; }
    header { background: var(--petrol); color: #fff; padding: 18px 16px; }
    header .wrap { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; flex-wrap: wrap; }
    .brand { font-weight: 800; letter-spacing: .08em; }
    .wrap { max-width: 760px; margin: 0 auto; }
    main { padding: 16px; }
    .card { background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 18px; margin-bottom: 16px; }
    h1 { font-size: 1.3rem; margin: 0 0 4px; }
    h2 { font-size: 1.05rem; margin: 0 0 8px; }
    label { display: block; font-weight: 600; margin: 12px 0 4px; font-size: .95rem; }
    input[type=text], input[type=email], input[type=tel], input[type=number], select, textarea { width: 100%; padding: 10px; border: 1px solid #c7d0cd; border-radius: 8px; font: inherit; background: #fff; }
    textarea { min-height: 70px; }
    .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 12px; }
    .grid3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0 12px; }
    @media (max-width: 560px) { .grid, .grid3 { grid-template-columns: 1fr; } }
    .check { display: flex; gap: 10px; align-items: flex-start; font-weight: 400; }
    .check input { margin-top: 4px; }
    .choice label { font-weight: 400; display: flex; gap: 8px; align-items: center; margin: 6px 0; }
    .soon { color: var(--muted); }
    button { margin-top: 8px; background: var(--petrol); color: #fff; border: 0; border-radius: 8px; padding: 12px 18px; font: inherit; font-weight: 700; cursor: pointer; }
    .ok { border-color: #9cc8b5; background: #eef7f2; }
    .err { border-color: #e2a99b; background: #fbefec; }
    .help { color: var(--muted); font-size: .88rem; }
    a { color: var(--petrol); }
    .hidden { display: none; }
</style>
</head>
<body>
<header><div class="wrap"><span class="brand">CLARTO</span><span>{{ $t('titulo') }}</span></div></header>
<main><div class="wrap">
@if ($estado === 'enviado')
    <div class="card ok"><h1>{{ $t('gracias') }}</h1><p>{{ $t('gracias_texto') }}</p></div>
@elseif ($estado === 'juridica')
    <div class="card"><h1>{{ $t('juridica_titulo') }}</h1><p>{{ $t('juridica_texto') }}</p>@if ($contacto)<p><strong>CLARTO</strong> · {{ $contacto }}</p>@endif</div>
@elseif ($estado !== 'activo')
    <div class="card err"><h1>{{ $t('estado_'.$estado) }}</h1><p>{{ $t($estado === 'pagina_caducada' ? 'pagina_caducada_texto' : 'estado_texto') }}</p>
        @if ($contacto)<p><strong>CLARTO</strong> · {{ $contacto }}</p>@endif</div>
@else
    <div class="card"><h1>{{ $t('titulo') }}</h1><p>{{ $t('intro') }}</p>
        <p class="help">{{ $t('caduca', ['fecha' => $intake->expires_at->timezone('Europe/Madrid')->format('d/m/Y')]) }}</p></div>
    @if (! empty($problems))<div class="card err" role="alert">@foreach ($problems as $e)<div>{{ $e }}</div>@endforeach</div>@endif

    <form method="post" action="{{ $action }}" autocomplete="on">
        <input type="hidden" name="_token" value="{{ $token }}">
        <div class="card"><h2>{{ $t('seccion_tipo') }}</h2>
            <div class="choice">
                <label><input type="radio" name="person_type" value="fisica" checked> {{ __('propietarios.person_types.fisica') }}</label>
                <label class="soon"><input type="radio" name="person_type" value="juridica" disabled> {{ __('propietarios.person_types.juridica') }} · {{ $t('proximamente') }}</label>
            </div>
            <p class="help">{{ $t('juridica_ayuda') }}@if ($contacto) {{ $contacto }}.@endif</p>
        </div>

        <div class="card"><h2>{{ $t('seccion_tus_datos') }}</h2>
            <div class="grid3">
                <div><label for="first_name">{{ $c('first_name') }}</label><input type="text" id="first_name" name="first_name" value="{{ $v('first_name') }}" required maxlength="200" autocomplete="given-name"></div>
                <div><label for="last_name">{{ $c('last_name') }}</label><input type="text" id="last_name" name="last_name" value="{{ $v('last_name') }}" required maxlength="200" autocomplete="family-name"></div>
                <div><label for="second_last_name">{{ $c('second_last_name') }}</label><input type="text" id="second_last_name" name="second_last_name" value="{{ $v('second_last_name') }}" maxlength="200"></div>
            </div>
            <div class="grid">
                <div><label for="tax_id_type">{{ $c('tax_id_type') }}</label><select id="tax_id_type" name="tax_id_type" required>
                    @foreach (OwnerIntakes::PERSON_ID_TYPES as $type)<option value="{{ $type }}" {{ $sel('tax_id_type', $type) }}>{{ $t('documentos.'.$type) }}</option>@endforeach
                </select></div>
                <div><label for="tax_id">{{ $c('tax_id') }}</label><input type="text" id="tax_id" name="tax_id" value="{{ $v('tax_id') }}" required maxlength="20"></div>
                <div><label for="phone">{{ $c('phone') }}</label><input type="tel" id="phone" name="phone" value="{{ $v('phone') }}" required maxlength="30" autocomplete="tel"></div>
                <div><label for="email">{{ $c('email') }}</label><input type="email" id="email" name="email" value="{{ $v('email') }}" required maxlength="255" autocomplete="email"></div>
            </div>
        </div>

        <div class="card"><h2>{{ $t('seccion_domicilio') }}</h2>
            <label for="fiscal_address">{{ $c('fiscal_address') }}</label><input type="text" id="fiscal_address" name="fiscal_address" value="{{ $v('fiscal_address') }}" required maxlength="255" autocomplete="street-address">
            <div class="grid">
                <div><label for="fiscal_postal_code">{{ $c('fiscal_postal_code') }}</label><input type="text" id="fiscal_postal_code" name="fiscal_postal_code" value="{{ $v('fiscal_postal_code') }}" required maxlength="12" autocomplete="postal-code"></div>
                <div><label for="fiscal_city">{{ $c('fiscal_city') }}</label><input type="text" id="fiscal_city" name="fiscal_city" value="{{ $v('fiscal_city') }}" required maxlength="120" autocomplete="address-level2"></div>
                <div><label for="fiscal_province">{{ $c('fiscal_province') }}</label><input type="text" id="fiscal_province" name="fiscal_province" value="{{ $v('fiscal_province') }}" maxlength="120" autocomplete="address-level1"></div>
                <div><label for="fiscal_country">{{ $c('fiscal_country') }}</label><select id="fiscal_country" name="fiscal_country" required autocomplete="country">
                    @foreach (OwnerIntakes::countries() as $code => $name)<option value="{{ $code }}" {{ $sel('fiscal_country', $code) }}>{{ $name }}</option>@endforeach
                </select></div>
            </div>
            <p class="help">{{ $t('provincia_ayuda') }}</p>
        </div>

        <div class="card"><h2>{{ $t('seccion_inmueble') }}</h2>
            <label for="property_type">{{ $c('property_type') }}</label><select id="property_type" name="property_type" required>
                <option value="">—</option>
                @foreach (OwnerIntakes::propertyTypes() as $key => $label)<option value="{{ $key }}" {{ $sel('property_type', $key) }}>{{ $label }}</option>@endforeach
            </select>
            <label for="property_address">{{ $c('property_address') }}</label><input type="text" id="property_address" name="property_address" value="{{ $v('property_address') }}" required maxlength="255">
            <div class="grid">
                <div><label for="property_postal_code">{{ $c('property_postal_code') }}</label><input type="text" id="property_postal_code" name="property_postal_code" value="{{ $v('property_postal_code') }}" required inputmode="numeric" maxlength="5"></div>
                <div><label for="property_city">{{ $c('property_city') }}</label><input type="text" id="property_city" name="property_city" value="{{ $v('property_city') }}" required maxlength="120"></div>
            </div>
            <label for="cadastral_reference">{{ $c('cadastral_reference') }}</label><input type="text" id="cadastral_reference" name="cadastral_reference" value="{{ $v('cadastral_reference') }}" required maxlength="30">
            <p class="help">{{ __('propietarios.cadastral_reference_help') }}</p>
            @unless ($rentSet)
                <label>{{ $c('rent_mode') }}</label>
                <div class="choice">
                    @foreach (PropertyTerms::RENT_MODES as $m)
                        <label><input type="radio" name="rent_mode" value="{{ $m }}" @checked($mode === $m) required> {{ __('propietarios.rent_modes.'.$m) }}</label>
                    @endforeach
                </div>
                <p class="help">{{ __('propietarios.rent_mode_help') }}</p>
                <div id="renta-fija" class="{{ $mode === 'fija' ? '' : 'hidden' }}"><label for="rent_fixed">{{ $c('rent_fixed') }}</label><input type="number" id="rent_fixed" name="rent_fixed" value="{{ $v('rent_fixed') }}" min="1" step="0.01"></div>
                <div id="renta-negociable" class="grid {{ $mode === 'negociable' ? '' : 'hidden' }}">
                    <div><label for="rent_min">{{ $c('rent_min') }}</label><input type="number" id="rent_min" name="rent_min" value="{{ $v('rent_min') }}" min="1" step="0.01"></div>
                    <div><label for="rent_max">{{ $c('rent_max') }}</label><input type="number" id="rent_max" name="rent_max" value="{{ $v('rent_max') }}" min="1" step="0.01"></div>
                </div>
            @endunless
            <label for="expenses_included">{{ $c('expenses_included') }}</label><textarea id="expenses_included" name="expenses_included" required maxlength="500" placeholder="{{ $t('gastos_ejemplo') }}">{{ $v('expenses_included') }}</textarea>
        </div>

        <div class="card"><h2>{{ $t('seccion_cobro') }}</h2>
            <p class="help">{{ $t('cobro_ayuda') }}</p>
            <div class="grid">
                <div><label for="iban">{{ $c('iban') }}</label><input type="text" id="iban" name="iban" value="" @unless ($hasIban) required @endunless maxlength="42" autocomplete="off" placeholder="{{ $hasIban ? $old['iban_masked'] : 'ES00 0000 0000 0000 0000 0000' }}"></div>
                <div><label for="iban_holder">{{ $c('iban_holder') }}</label><input type="text" id="iban_holder" name="iban_holder" value="{{ $v('iban_holder') }}" maxlength="200"></div>
            </div>
            @if ($hasIban)<p class="help">{{ $t('iban_guardado', ['iban' => $old['iban_masked']]) }}</p>@endif
        </div>

        <div class="card"><h2>{{ $t('seccion_notas') }}</h2>
            <label for="notes">{{ $c('notes') }}</label><textarea id="notes" name="notes" maxlength="2000" placeholder="{{ $t('notas_ejemplo') }}">{{ $v('notes') }}</textarea>
        </div>

        <div class="card"><h2>{{ $t('seccion_desistimiento') }}</h2>
            <p>{{ $t('desistimiento') }}</p>
            <label class="check"><input type="checkbox" name="early_start" value="1" @checked(! empty($old['early_start']))> <span>{{ $t('inicio_inmediato') }}</span></label>
        </div>

        <div class="card"><h2>{{ $t('seccion_privacidad') }}</h2>
            <p class="help">{{ $t('privacidad_resumen') }}</p>
            <label class="check"><input type="checkbox" name="privacy" value="1" required> <span>{{ $t('privacidad_acepto') }} <a href="{{ OwnerIntakes::PRIVACY_URL }}" target="_blank" rel="noopener noreferrer">{{ $t('privacidad_enlace') }}</a>.</span></label>
            <button type="submit">{{ $t('enviar') }}</button>
            <p class="help">{{ $t('tras_enviar') }}</p>
        </div>
    </form>
    @unless ($rentSet)
    <script nonce="{{ $nonce }}">
        document.querySelectorAll('input[name=rent_mode]').forEach(function (r) {
            r.addEventListener('change', function () {
                document.getElementById('renta-fija').classList.toggle('hidden', r.value !== 'fija');
                document.getElementById('renta-negociable').classList.toggle('hidden', r.value !== 'negociable');
            });
        });
    </script>
    @endunless
@endif
</div></main>
</body>
</html>
