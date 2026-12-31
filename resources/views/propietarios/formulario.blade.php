@php
    /**
     * «Formulario del propietario» / «Link de registro» (OwnerIntakeController), in ES, EN or TR. CLARTO identity v2.0
     * (App\Support\Brand: logo and favicon of the orange-needle isotipo as data URIs, DM Sans when installed, the same
     * look as the valuation link page). Inline CSS and JS (nonce), no external resources, no cookies.
     */
    use App\Models\PropertyTerms;
    use App\Support\Brand;
    use App\Owners\OwnerIntakes;
    use App\Owners\OwnerProfile;
    // A sale link (only owner, location and account; the agency sets the rest): its own wording where it differs.
    $sale = isset($intake) && $intake->isSale();
    $capture = $sale && \App\Capture\Mandates::forIntake($intake) !== null;   // the mandate is agreed: every owner, start at once
    $t = fn (string $k, array $r = []) => __('propietarios.formulario.'.($sale && \Illuminate\Support\Facades\Lang::has('propietarios.formulario.venta.'.$k) ? 'venta.' : '').$k, $r);
    $c = fn (string $k) => __('propietarios.formulario.campo.'.$k);
    $v = fn (string $k) => $old[$k] ?? null;
    $sel = fn (string $k, string $value) => (string) ($old[$k] ?? '') === $value ? 'selected' : '';
    $rentSet = isset($intake) && OwnerIntakes::rentAlreadySet($intake);
    $mode = $old['rent_mode'] ?? null;
    $hasIban = filled($old['iban_masked'] ?? null);
    $empresa = (array) config('clarto.empresa');
    $isCompany = ($old['person_type'] ?? 'fisica') === 'juridica';
    // Unticked boxes are not sent: after a sending with errors, absent means «no»; on opening, «yes» by default.
    $sameOffice = array_key_exists('registered_same_as_fiscal', $old) ? filter_var($old['registered_same_as_fiscal'], FILTER_VALIDATE_BOOLEAN) : empty($problems);
    $f = fn (string $k) => __('propietarios.fields.'.$k);
    $holding = fn (?string $chosen): string => collect(OwnerProfile::HOLDER_TYPES)->map(fn (string $type): string => '<option value="'.$type.'"'.($chosen === $type ? ' selected' : '').'>'.e(__('propietarios.titulares.tipos.'.$type)).'</option>')->implode('');
    $svg = fn (string $file) => 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(public_path($file)));
    $lang = app()->getLocale();
    $langs = ['es' => 'Español', 'en' => 'English', 'tr' => 'Türkçe'];
    $contacto = trim(implode(' · ', array_filter([$empresa['telefono'] ?? null, $empresa['correo'] ?? null])));
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="referrer" content="no-referrer">
<title>{{ $capture ? __('captacion.formulario.titulo') : $t('titulo') }} · CLARTO</title>
<link rel="icon" type="image/svg+xml" href="{{ $svg(Brand::ISOTIPO) }}">
<meta name="theme-color" content="#{{ Brand::GREEN }}">
<style nonce="{{ $nonce }}">
    :root { --green: #108474; --blue: #117D9B; --navy: #0B3C4D; --emerald: #094D43; --orange: #EF6500; --orange-text: #B84A00;
        --muted: #46626C; --line: #D8ECEA; --sun: #FFFDF9; --sand: #F6EFE2; --aqua: #E6F3F1; }
    * { box-sizing: border-box; }
    body { margin: 0; font: 16px/1.55 'DM Sans', system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: var(--navy); background: var(--sand); }
    header { background: var(--sun); border-bottom: 3px solid var(--green); padding: 14px 16px; }
    header .wrap { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
    header img { display: block; height: 44px; width: auto; }
    nav.lang { display: flex; gap: 4px; font-size: .85rem; }
    nav.lang a { color: var(--green); text-decoration: none; padding: 4px 9px; border-radius: 999px; border: 1px solid var(--line); }
    nav.lang a[aria-current] { background: var(--green); color: #fff; border-color: var(--green); }
    .wrap { max-width: 760px; margin: 0 auto; }
    main { padding: 20px 16px 8px; }
    .card { background: var(--sun); border: 1px solid var(--line); border-radius: 14px; padding: 20px; margin-bottom: 16px; }
    .card.lead { border-top: 5px solid var(--orange); }
    h1 { font-size: 1.45rem; line-height: 1.25; margin: 0 0 6px; color: var(--green); font-weight: 800; }
    h2 { font-size: 1.05rem; margin: 0 0 8px; color: var(--navy); }
    h2::before { content: ""; display: inline-block; width: 14px; height: 3px; background: var(--orange); vertical-align: middle; margin-right: 8px; border-radius: 2px; }
    label { display: block; font-weight: 600; margin: 12px 0 4px; font-size: .95rem; }
    input[type=text], input[type=email], input[type=tel], input[type=number], input[type=date], select, textarea { width: 100%; padding: 10px; border: 1px solid #b9cfcc; border-radius: 10px; font: inherit; color: inherit; background: #fff; }
    input:focus, select:focus, textarea:focus { outline: 2px solid var(--blue); outline-offset: 1px; border-color: var(--blue); }
    textarea { min-height: 70px; }
    .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0 12px; }
    .grid3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 0 12px; }
    @media (max-width: 560px) { .grid, .grid3 { grid-template-columns: 1fr; } header img { height: 36px; } }
    /* «*» on every required field, from its own «required» (so also the ones a choice switches on) */
    label:has(+ :is(input, select, textarea)[required]:not(:disabled))::after, label:has(+ .choice input[required])::after,
    .check:has(input[required]) > span::after { content: " *"; color: var(--orange-text); }
    .check { display: flex; gap: 10px; align-items: flex-start; font-weight: 400; }
    .check input { margin-top: 4px; accent-color: var(--green); }
    .choice label { font-weight: 400; display: flex; gap: 8px; align-items: center; margin: 6px 0; }
    .choice input { accent-color: var(--green); }
    button { margin-top: 10px; background: var(--green); color: #fff; border: 0; border-radius: 999px; padding: 13px 26px; font: inherit; font-weight: 700; cursor: pointer; }
    button:hover { background: var(--emerald); }
    .ok { border-color: #9cc8b5; background: var(--aqua); }
    .err { border-color: #e2a99b; background: #fbefec; }
    .help { color: var(--muted); font-size: .88rem; }
    a { color: var(--green); }
    .hidden { display: none; }
    fieldset.titular { border: 1px solid var(--line); border-radius: 12px; padding: 4px 14px 14px; margin: 16px 0 0; min-width: 0; }
    fieldset.titular legend { font-weight: 700; padding: 0 6px; color: var(--green); }
    button.secundario { margin-top: 14px; padding: 8px 18px; background: #fff; color: var(--green); border: 1px solid var(--green); font-weight: 600; }
    button.secundario:hover { background: var(--aqua); }
    input[type=file] { width: 100%; font: inherit; font-size: .88rem; color: var(--muted); }
    input[type=file]::file-selector-button { margin-right: 10px; padding: 7px 16px; border-radius: 999px; background: #fff; color: var(--green); border: 1px solid var(--green); font: inherit; font-weight: 600; cursor: pointer; }
    .archivos { list-style: none; padding: 0; margin: 4px 0 0; font-size: .9rem; }
    .archivos li { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 4px 0; overflow-wrap: anywhere; }
    .archivos button.secundario { margin: 0; padding: 4px 12px; font-size: .85rem; }
    p.err { padding: 10px 12px; border-radius: 10px; }
    .rc-opciones { list-style: none; padding: 0; margin: 6px 0; max-height: 260px; overflow-y: auto; }
    .rc-opciones button { margin: 4px 0; width: 100%; text-align: left; padding: 8px 12px; border-radius: 8px; background: #fff; color: var(--navy); border: 1px solid #d6dde3; font-weight: 400; }
    .rc-opciones button:hover { background: var(--aqua); }
    footer { color: var(--muted); font-size: .8rem; text-align: center; padding: 8px 16px 28px; }
    footer strong { color: var(--navy); }
    footer .tag { color: var(--orange-text); font-weight: 700; letter-spacing: .04em; }
</style>
</head>
<body>
<header><div class="wrap"><img src="{{ $svg(Brand::LOGO) }}" alt="CLARTO SOLUTIONS" height="44">
    <nav class="lang" aria-label="{{ $t('idioma') }}">@foreach ($langs as $code => $name)<a href="{{ $path }}?lang={{ $code }}{{ ($equipo ?? null) && isset($action) ? '&equipo='.$intake->teamToken($equipo->id) : '' }}" lang="{{ $code }}" hreflang="{{ $code }}" @if ($code === $lang) aria-current="true" @endif>{{ $name }}</a>@endforeach</nav>
</div></header>
<main><div class="wrap">
@if ($estado === 'enviado')
    <div class="card ok"><h1>{{ $t('gracias') }}</h1><p>{{ ($equipo ?? null) ? __('captacion.formulario.equipo_gracias') : ($capture ? __('captacion.formulario.gracias') : $t('gracias_texto')) }}</p></div>
    @if ($sinGuardar ?? [])<div class="card err" role="alert"><p>{{ __('captacion.formulario.archivos_sin_guardar') }}</p><ul>@foreach ($sinGuardar as $name)<li>{{ $name }}</li>@endforeach</ul></div>@endif
@elseif ($estado !== 'activo')
    <div class="card err"><h1>{{ $t('estado_'.$estado) }}</h1><p>{{ $t($estado === 'pagina_caducada' ? 'pagina_caducada_texto' : 'estado_texto') }}</p>
        @if ($contacto)<p><strong>CLARTO</strong> · {{ $contacto }}</p>@endif</div>
@else
    @if ($equipo ?? null)<div class="card err" role="note"><strong>{{ __('captacion.formulario.equipo', ['nombre' => $equipo->name]) }}</strong><br>{{ __('captacion.formulario.equipo_ayuda') }}</div>@endif
    <div class="card lead"><h1>{{ $capture ? __('captacion.formulario.titulo') : $t('titulo') }}</h1><p>{{ $capture ? __('captacion.formulario.intro') : $t('intro') }}</p><p class="help">{{ $capture ? __('captacion.formulario.sin_bloqueo') : $t('obligatorios') }}</p>
        <p class="help">{{ $t('caduca', ['fecha' => $intake->expires_at->timezone('Europe/Madrid')->format('d/m/Y')]) }}</p></div>
    @if (! empty($problems))<div class="card err" role="alert">@foreach ($problems as $e)<div>{{ $e }}</div>@endforeach</div>@endif

    <form method="post" action="{{ $action }}" enctype="multipart/form-data" autocomplete="on" @if ($capture) novalidate @endif>
        <input type="hidden" name="_token" value="{{ $token }}">
        <input type="hidden" name="lang" value="{{ $lang }}">
        @if ($equipo ?? null)<input type="hidden" name="equipo" value="{{ $intake->teamToken($equipo->id) }}">@endif
        <div class="card"><h2>{{ $t('seccion_tipo') }}</h2>
            <div class="choice">
                <label><input type="radio" name="person_type" value="fisica" @checked(! $isCompany)> {{ __('propietarios.person_types.fisica') }}</label>
                <label><input type="radio" name="person_type" value="juridica" @checked($isCompany)> {{ __('propietarios.person_types.juridica') }} · {{ $t('empresa') }}</label>
            </div>
        </div>

        <div class="card {{ $isCompany ? 'hidden' : '' }}" data-tipo="fisica"><h2>{{ $t('seccion_tus_datos') }}</h2>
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
            </div>
            @if ($capture)
            <div class="grid">
                <div><label for="holder_type">{{ $f('holder_type') }}</label><select id="holder_type" name="holder_type">{!! $holding($v('holder_type')) !!}</select></div>
                <div><label for="ownership_pct">{{ $f('ownership_pct') }} ({{ __('propietarios.titulares.opcional') }})</label><input type="number" id="ownership_pct" name="ownership_pct" value="{{ $v('ownership_pct') }}" min="0.01" max="100" step="0.01" inputmode="decimal"></div>
            </div>
            @endif
        </div>

        <div class="{{ $isCompany ? '' : 'hidden' }}" data-tipo="juridica">
            <div class="card"><h2>{{ $t('seccion_empresa') }}</h2>
                <input type="hidden" name="tax_id_type" value="cif">
                <label for="legal_name">{{ $f('legal_name') }}</label><input type="text" id="legal_name" name="legal_name" value="{{ $v('legal_name') }}" required maxlength="200" autocomplete="organization">
                <div class="grid3">
                    <div><label for="legal_form">{{ $f('legal_form') }}</label><select id="legal_form" name="legal_form" required><option value="">—</option>
                        @foreach (OwnerProfile::LEGAL_FORMS as $form)<option value="{{ $form }}" {{ $sel('legal_form', $form) }}>{{ __('propietarios.legal_forms.'.$form) }}</option>@endforeach
                    </select></div>
                    <div><label for="company_tax_id">CIF</label><input type="text" id="company_tax_id" name="tax_id" value="{{ $v('tax_id') }}" required maxlength="20"></div>
                    <div><label for="incorporation_date">{{ $f('incorporation_date') }}</label><input type="date" id="incorporation_date" name="incorporation_date" value="{{ $v('incorporation_date') }}"></div>
                </div>
            </div>
            <div class="card"><h2>{{ __('propietarios.sections.registered_address') }}</h2>
                <label class="check"><input type="checkbox" id="registered_same_as_fiscal" name="registered_same_as_fiscal" value="1" @checked($sameOffice)> <span>{{ $t('domicilio_social_igual') }}</span></label>
                <div id="domicilio-social" class="{{ $sameOffice ? 'hidden' : '' }}">
                    <label for="registered_address">{{ $c('fiscal_address') }}</label><input type="text" id="registered_address" name="registered_address" value="{{ $v('registered_address') }}" required maxlength="255" data-places='{"cp":"registered_postal_code","city":"registered_city","ine":"registered_city_ine","country":"registered_country"}'>
                    <div class="grid">
                        <div><label for="registered_postal_code">{{ $c('fiscal_postal_code') }}</label><input type="text" id="registered_postal_code" name="registered_postal_code" value="{{ $v('registered_postal_code') }}" required maxlength="12"></div>
                        <div><label for="registered_city">{{ $c('fiscal_city') }}</label><input type="text" id="registered_city" name="registered_city" value="{{ $v('registered_city') }}" required maxlength="120" list="registered-municipios" data-municipio="registered" data-falta-cp="{{ $t('municipio_cp') }}"><datalist id="registered-municipios"></datalist><input type="hidden" name="registered_city_ine" value="{{ $v('registered_city_ine') }}"></div>
                        <div data-provincia="registered"><label for="registered_province">{{ $c('fiscal_province') }}</label><input type="text" id="registered_province" name="registered_province" value="{{ $v('registered_province') }}" maxlength="120"></div>
                        <div><label for="registered_country">{{ $c('fiscal_country') }}</label><select id="registered_country" name="registered_country" required>
                            @foreach (OwnerIntakes::countries() as $code => $name)<option value="{{ $code }}" {{ ($old['registered_country'] ?? 'ES') === $code ? 'selected' : '' }}>{{ $name }}</option>@endforeach
                        </select></div>
                    </div>
                </div>
            </div>
            <div class="card"><h2>{{ __('propietarios.sections.registry') }}</h2>
                <label for="registry_name">{{ $f('registry_name') }}</label><input type="text" id="registry_name" name="registry_name" value="{{ $v('registry_name') }}" maxlength="150" placeholder="Registro Mercantil de Valencia">
                <div class="grid">
                    @foreach (['registry_volume' => 20, 'registry_folio' => 20, 'registry_sheet' => 30, 'registry_entry' => 20] as $field => $max)
                        <div><label for="{{ $field }}">{{ $f($field) }}</label><input type="text" id="{{ $field }}" name="{{ $field }}" value="{{ $v($field) }}" maxlength="{{ $max }}"></div>
                    @endforeach
                </div>
                <p class="help">{{ $t('registro_mercantil_ayuda') }}</p>
                <label for="board_type">{{ $f('board_type') }}</label><select id="board_type" name="board_type" required><option value="">—</option>
                    @foreach (OwnerProfile::BOARD_TYPES as $board)<option value="{{ $board }}" {{ $sel('board_type', $board) }}>{{ __('propietarios.board_types.'.$board) }}</option>@endforeach
                </select>
            </div>
            @foreach (OwnerProfile::REPRESENTATIVES as $p)
                @php $second = $p === 'representative2'; $attorney = ($old[$p.'_capacity'] ?? null) === 'apoderado'; @endphp
                <div class="card {{ $second && ($old['board_type'] ?? null) !== 'mancomunados' ? 'hidden' : '' }}" @if ($second) data-mancomunados @endif>
                    <h2>{{ __('propietarios.sections.'.$p) }}</h2>
                    @unless ($second)<p class="help">{{ $t('representante_ayuda') }}</p>@endunless
                    <div class="grid3">
                        <div><label for="{{ $p }}_first_name">{{ $f('rep_first_name') }}</label><input type="text" id="{{ $p }}_first_name" name="{{ $p }}_first_name" value="{{ $v($p.'_first_name') }}" required maxlength="200"></div>
                        <div><label for="{{ $p }}_last_name">{{ $f('rep_last_name') }}</label><input type="text" id="{{ $p }}_last_name" name="{{ $p }}_last_name" value="{{ $v($p.'_last_name') }}" required maxlength="200"></div>
                        <div><label for="{{ $p }}_second_last_name">{{ $f('rep_second_last_name') }}</label><input type="text" id="{{ $p }}_second_last_name" name="{{ $p }}_second_last_name" value="{{ $v($p.'_second_last_name') }}" maxlength="200"></div>
                    </div>
                    <div class="grid">
                        <div><label for="{{ $p }}_tax_id_type">{{ $f('rep_tax_id_type') }}</label><select id="{{ $p }}_tax_id_type" name="{{ $p }}_tax_id_type" required>
                            @foreach (OwnerIntakes::PERSON_ID_TYPES as $type)<option value="{{ $type }}" {{ $sel($p.'_tax_id_type', $type) }}>{{ $t('documentos.'.$type) }}</option>@endforeach
                        </select></div>
                        <div><label for="{{ $p }}_tax_id">{{ $f('rep_tax_id') }}</label><input type="text" id="{{ $p }}_tax_id" name="{{ $p }}_tax_id" value="{{ $v($p.'_tax_id') }}" required maxlength="20"></div>
                        <div><label for="{{ $p }}_position">{{ $f('rep_position') }}</label><input type="text" id="{{ $p }}_position" name="{{ $p }}_position" value="{{ $v($p.'_position') }}" required maxlength="100" placeholder="{{ $t('cargo_ejemplo') }}"></div>
                        <div><label for="{{ $p }}_capacity">{{ $f('rep_capacity') }}</label><select id="{{ $p }}_capacity" name="{{ $p }}_capacity" required data-poder="{{ $p }}"><option value="">—</option>
                            @foreach (OwnerProfile::CAPACITIES as $capacity)<option value="{{ $capacity }}" {{ $sel($p.'_capacity', $capacity) }}>{{ __('propietarios.capacities.'.$capacity) }}</option>@endforeach
                        </select></div>
                        <div><label for="{{ $p }}_appointed_at">{{ $f('rep_appointed_at') }}</label><input type="date" id="{{ $p }}_appointed_at" name="{{ $p }}_appointed_at" value="{{ $v($p.'_appointed_at') }}"></div>
                    </div>
                    <div class="grid {{ $attorney ? '' : 'hidden' }}" id="{{ $p }}-poder">
                        <div><label for="{{ $p }}_notary">{{ $f('rep_notary') }}</label><input type="text" id="{{ $p }}_notary" name="{{ $p }}_notary" value="{{ $v($p.'_notary') }}" required maxlength="150"></div>
                        <div><label for="{{ $p }}_power_protocol">{{ $f('rep_power_protocol') }}</label><input type="text" id="{{ $p }}_power_protocol" name="{{ $p }}_power_protocol" value="{{ $v($p.'_power_protocol') }}" required maxlength="30"></div>
                        <div><label for="{{ $p }}_power_valid_until">{{ $f('rep_power_valid_until') }}</label><input type="date" id="{{ $p }}_power_valid_until" name="{{ $p }}_power_valid_until" value="{{ $v($p.'_power_valid_until') }}"></div>
                    </div>
                    <div class="grid">
                        <div><label for="{{ $p }}_email">{{ $f('rep_email') }}</label><input type="email" id="{{ $p }}_email" name="{{ $p }}_email" value="{{ $v($p.'_email') }}" required maxlength="255"></div>
                        <div><label for="{{ $p }}_phone">{{ $f('rep_phone') }}</label><input type="tel" id="{{ $p }}_phone" name="{{ $p }}_phone" value="{{ $v($p.'_phone') }}" required maxlength="30"></div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="card"><h2>{{ $t('seccion_contacto') }}</h2>
            <div class="grid">
                <div><label for="phone">{{ $c('phone') }}</label><input type="tel" id="phone" name="phone" value="{{ $v('phone') }}" required maxlength="30" autocomplete="tel"></div>
                <div><label for="email">{{ $c('email') }}</label><input type="email" id="email" name="email" value="{{ $v('email') }}" required maxlength="255" autocomplete="email"></div>
            </div>
        </div>

        <div class="card"><h2>{{ $t('seccion_domicilio') }}</h2>
            <label for="fiscal_address">{{ $c('fiscal_address') }}</label><input type="text" id="fiscal_address" name="fiscal_address" value="{{ $v('fiscal_address') }}" required maxlength="255" autocomplete="street-address" data-places='{"cp":"fiscal_postal_code","city":"fiscal_city","ine":"fiscal_city_ine","country":"fiscal_country"}'>
            <div class="grid">
                <div><label for="fiscal_postal_code">{{ $c('fiscal_postal_code') }}</label><input type="text" id="fiscal_postal_code" name="fiscal_postal_code" value="{{ $v('fiscal_postal_code') }}" required maxlength="12" autocomplete="postal-code"></div>
                <div><label for="fiscal_city">{{ $c('fiscal_city') }}</label><input type="text" id="fiscal_city" name="fiscal_city" value="{{ $v('fiscal_city') }}" required maxlength="120" autocomplete="address-level2" list="fiscal-municipios" data-municipio="fiscal" data-falta-cp="{{ $t('municipio_cp') }}"><datalist id="fiscal-municipios"></datalist><input type="hidden" name="fiscal_city_ine" value="{{ $v('fiscal_city_ine') }}"></div>
                <div data-provincia="fiscal"><label for="fiscal_province">{{ $c('fiscal_province') }}</label><input type="text" id="fiscal_province" name="fiscal_province" value="{{ $v('fiscal_province') }}" maxlength="120" autocomplete="address-level1"></div>
                <div><label for="fiscal_country">{{ $c('fiscal_country') }}</label><select id="fiscal_country" name="fiscal_country" required autocomplete="country">
                    @foreach (OwnerIntakes::countries() as $code => $name)<option value="{{ $code }}" {{ $sel('fiscal_country', $code) }}>{{ $name }}</option>@endforeach
                </select></div>
            </div>
            <p class="help">{{ $t('provincia_ayuda') }}</p>
        </div>

        @if ($capture)
        @php($others = array_values((array) ($old['co_owners'] ?? [])))
        <div class="card" data-tipo="fisica"><h2>{{ __('captacion.formulario.titulares') }}</h2>
            <p class="help">{{ __('captacion.formulario.titulares_ayuda') }}</p>
            <div id="otros-titulares" data-max="{{ OwnerIntakes::coOwnerRows($intake) }}">
            @foreach ([...array_keys($others), '__i__'] as $i)
                @if ($i === '__i__')</div><template id="otro-titular">@endif
                <fieldset class="titular">
                    <legend data-titulo="{{ __('captacion.formulario.titular', ['n' => '__n__']) }}">{{ __('captacion.formulario.titular', ['n' => is_int($i) ? $i + 2 : '']) }}</legend>
                    <div class="grid">
                        <div><label for="co_{{ $i }}_name">{{ __('captacion.formulario.nombre') }}</label><input type="text" id="co_{{ $i }}_name" name="co_owners[{{ $i }}][name]" value="{{ $others[$i]['name'] ?? '' }}" required maxlength="200"></div>
                        <div><label for="co_{{ $i }}_tax_id">{{ __('captacion.formulario.documento') }}</label><input type="text" id="co_{{ $i }}_tax_id" name="co_owners[{{ $i }}][tax_id]" value="{{ $others[$i]['tax_id'] ?? '' }}" required maxlength="20"></div>
                        <div><label for="co_{{ $i }}_email">{{ $c('email') }}</label><input type="email" id="co_{{ $i }}_email" name="co_owners[{{ $i }}][email]" value="{{ $others[$i]['email'] ?? '' }}" required maxlength="255"></div>
                        <div><label for="co_{{ $i }}_phone">{{ $c('phone') }} ({{ __('propietarios.titulares.opcional') }})</label><input type="tel" id="co_{{ $i }}_phone" name="co_owners[{{ $i }}][phone]" value="{{ $others[$i]['phone'] ?? '' }}" maxlength="30" aria-describedby="co_{{ $i }}_phone_ayuda"><span class="help" id="co_{{ $i }}_phone_ayuda">{{ __('propietarios.titulares.sin_movil') }}</span></div>
                        <div><label for="co_{{ $i }}_type">{{ $f('holder_type') }}</label><select id="co_{{ $i }}_type" name="co_owners[{{ $i }}][type]">{!! $holding($others[$i]['type'] ?? null) !!}</select></div>
                        <div><label for="co_{{ $i }}_share">{{ $f('ownership_pct') }} ({{ __('propietarios.titulares.opcional') }})</label><input type="number" id="co_{{ $i }}_share" name="co_owners[{{ $i }}][share]" value="{{ $others[$i]['share'] ?? '' }}" min="0.01" max="100" step="0.01" inputmode="decimal"></div>
                    </div>
                    <button type="button" class="secundario" data-quitar>{{ __('captacion.formulario.quitar') }}</button>
                </fieldset>
            @endforeach
            </template>
            <button type="button" class="secundario" id="anadir-titular">+ {{ __('captacion.formulario.anadir') }}</button>
        </div>
        @endif

        <div class="card"><h2>{{ $t('seccion_inmueble') }}</h2>
            @unless ($sale && ! $capture)
            <label for="property_type">{{ $c('property_type') }}</label><select id="property_type" name="property_type" required>
                <option value="">—</option>
                @foreach (OwnerIntakes::propertyTypes() as $key => $label)<option value="{{ $key }}" {{ $sel('property_type', $key) }}>{{ $label }}</option>@endforeach
            </select>
            @endunless
            <label for="property_address">{{ $c('property_address') }}</label><input type="text" id="property_address" name="property_address" value="{{ $v('property_address') }}" required maxlength="255" data-places='{"cp":"property_postal_code","city":"property_city","ine":"property_city_ine"}'>
            <div class="grid">
                <div><label for="property_postal_code">{{ $c('property_postal_code') }}</label><input type="text" id="property_postal_code" name="property_postal_code" value="{{ $v('property_postal_code') }}" required inputmode="numeric" maxlength="5"></div>
                <div><label for="property_city">{{ $c('property_city') }}</label><input type="text" id="property_city" name="property_city" value="{{ $v('property_city') }}" required maxlength="120" list="property-municipios" data-municipio="property" data-falta-cp="{{ $t('municipio_cp') }}"><datalist id="property-municipios"></datalist><input type="hidden" name="property_city_ine" value="{{ $v('property_city_ine') }}"></div>
            </div>
            <label for="cadastral_reference">{{ $c('cadastral_reference') }}</label><input type="text" id="cadastral_reference" name="cadastral_reference" value="{{ $v('cadastral_reference') }}" required maxlength="30">
            <p class="help">{{ __('propietarios.cadastral_reference_help') }}</p>
            <div class="buscar-rc">
                <button type="button" id="buscar-rc" class="secundario" data-url="{{ $action }}/catastro" data-buscando="{{ $t('buscar_rc.buscando') }}"
                    data-error="{{ $t('buscar_rc.error') }}" data-falta="{{ $t('buscar_rc.falta_direccion') }}" data-puesta="{{ $t('buscar_rc.puesta') }}">{{ $t('buscar_rc.boton') }}</button>
                <div id="buscar-rc-resultado" class="help" aria-live="polite"></div>
            </div>
            <p class="help">{{ $t('catastro_consulta') }} <a href="{{ OwnerIntakes::CATASTRO_URL }}" target="_blank" rel="noopener noreferrer">{{ $t('catastro_enlace') }}</a>. {{ $t('catastro_pasos') }}</p>
            @unless ($rentSet || $sale)
                <label>{{ $c('rent_mode') }}</label>
                <div class="choice">
                    @foreach (PropertyTerms::RENT_MODES as $m)
                        <label><input type="radio" name="rent_mode" value="{{ $m }}" @checked($mode === $m) required> {{ __('propietarios.rent_modes.'.$m) }}</label>
                    @endforeach
                </div>
                <p class="help">{{ __('propietarios.rent_mode_help') }}</p>
                <div id="renta-fija" class="{{ $mode === 'fija' ? '' : 'hidden' }}"><label for="rent_fixed">{{ $c('rent_fixed') }}</label><input type="number" id="rent_fixed" name="rent_fixed" value="{{ $v('rent_fixed') }}" required min="1" step="0.01"></div>
                <div id="renta-negociable" class="grid {{ $mode === 'negociable' ? '' : 'hidden' }}">
                    <div><label for="rent_min">{{ $c('rent_min') }}</label><input type="number" id="rent_min" name="rent_min" value="{{ $v('rent_min') }}" required min="1" step="0.01"></div>
                    <div><label for="rent_max">{{ $c('rent_max') }}</label><input type="number" id="rent_max" name="rent_max" value="{{ $v('rent_max') }}" required min="1" step="0.01"></div>
                </div>
            @endunless
            @unless ($sale)<label for="expenses_included">{{ $c('expenses_included') }}</label><textarea id="expenses_included" name="expenses_included" required maxlength="500" placeholder="{{ $t('gastos_ejemplo') }}">{{ $v('expenses_included') }}</textarea>@endunless
        </div>

        @unless ($sale)
        <div class="card"><h2>{{ $t('seccion_cobro') }}</h2>
            <p class="help">{{ $t('cobro_ayuda') }}</p>
            <div class="grid">
                <div><label for="iban">{{ $c('iban') }}</label><input type="text" id="iban" name="iban" value="" @unless ($hasIban) required @endunless maxlength="42" autocomplete="off" placeholder="{{ $hasIban ? $old['iban_masked'] : 'ES00 0000 0000 0000 0000 0000' }}"></div>
                <div><label for="iban_holder">{{ $c('iban_holder') }}</label><input type="text" id="iban_holder" name="iban_holder" value="{{ $v('iban_holder') }}" maxlength="200"></div>
            </div>
            @if ($hasIban)<p class="help">{{ $t('iban_guardado', ['iban' => $old['iban_masked']]) }}</p>@endif
        </div>
        @endunless

        @unless ($sale)
        <div class="card"><h2>{{ $t('seccion_notas') }}</h2>
            <label for="notes">{{ $c('notes') }}</label><textarea id="notes" name="notes" maxlength="2000" placeholder="{{ $t('notas_ejemplo') }}">{{ $v('notes') }}</textarea>
        </div>
        @endunless

        @if (OwnerIntakes::takesFiles($intake))
        <div class="card" id="adjuntar" data-max="{{ OwnerIntakes::MAX_FILES }}" data-max-mb="{{ OwnerIntakes::MAX_FILES_MB }}" data-max-uno="{{ intdiv(\App\Documents\RecordDocument::MAX_KB, 1024) }}" data-quitar="{{ __('captacion.formulario.quitar') }}"><h2>{{ __('captacion.formulario.adjuntar') }}</h2>
            <p>{{ __('captacion.formulario.adjuntar_texto') }}</p>
            <p class="help" id="adjuntar-ayuda">{{ __('captacion.formulario.adjuntar_ayuda') }}</p>
            @foreach (array_keys(OwnerIntakes::FILES) as $category)
            <div @if (str_starts_with($category, 'dni_')) data-tipo="{{ $category === 'dni_nie' ? 'fisica' : 'juridica' }}" @class(['hidden' => $isCompany === ($category === 'dni_nie')]) @endif>
                <label for="doc_{{ $category }}">{{ __('captacion.formulario.adjuntos.'.$category) }}</label>
                <input type="file" id="doc_{{ $category }}" name="documentos[{{ $category }}][]" multiple accept="{{ implode(',', OwnerIntakes::FILE_TYPES) }}" aria-describedby="adjuntar-ayuda">
                <ul class="archivos"></ul>
            </div>
            @endforeach
            <p class="err hidden" id="adjuntar-limite" role="alert">{{ __('captacion.formulario.adjuntar_limite', ['uno' => intdiv(\App\Documents\RecordDocument::MAX_KB, 1024), 'todos' => OwnerIntakes::MAX_FILES_MB, 'numero' => OwnerIntakes::MAX_FILES]) }}</p>
        </div>
        @endif

        <div class="card"><h2>{{ $t('seccion_privacidad') }}</h2>
            @if ($equipo ?? null)<p>{{ __('captacion.formulario.equipo_privacidad') }}</p>@else
            <p class="help">{{ $t('privacidad_resumen') }}</p>
            <label class="check"><input type="checkbox" name="privacy" value="1" required> <span>{{ $t('privacidad_acepto') }} <a href="{{ OwnerIntakes::PRIVACY_URL }}" target="_blank" rel="noopener noreferrer">{{ $t('privacidad_enlace') }}</a>.</span></label>
            @endif
            <button type="submit" data-enviando="{{ __('captacion.formulario.enviando') }}">{{ $t('enviar') }}</button>
            <p class="help">{{ ($equipo ?? null) ? __('captacion.formulario.equipo_tras_enviar') : ($capture ? __('captacion.formulario.tras_enviar') : $t('tras_enviar')) }}</p>
        </div>
    </form>
    <script nonce="{{ $nonce }}">
        (function () {
            var form = document.querySelector('form');
            function show(el, on) {   // a hidden block's fields are disabled: not required and not sent
                el.classList.toggle('hidden', !on);
                el.querySelectorAll('input, select, textarea').forEach(function (i) { i.disabled = !on; });
            }
            function sync() {
                // The province is asked only abroad: in Spain it comes from the municipality (INE code) or the postcode.
                form.querySelectorAll('[data-provincia]').forEach(function (b) {
                    show(b, (form.querySelector('[name=' + b.getAttribute('data-provincia') + '_country]') || {}).value !== 'ES');
                });
                var company = (form.querySelector('input[name=person_type]:checked') || {}).value === 'juridica';
                form.querySelectorAll('[data-tipo]').forEach(function (b) { show(b, (b.getAttribute('data-tipo') === 'juridica') === company); });
                var mode = form.querySelector('input[name=rent_mode]:checked'), fixed = document.getElementById('renta-fija');
                if (fixed) {
                    show(fixed, !!mode && mode.value === 'fija');
                    show(document.getElementById('renta-negociable'), !!mode && mode.value === 'negociable');
                }
                if (!company) { return; }
                var same = document.getElementById('registered_same_as_fiscal').checked;
                show(document.getElementById('domicilio-social'), !same);
                var joint = document.getElementById('board_type').value === 'mancomunados';
                form.querySelectorAll('[data-mancomunados]').forEach(function (b) { show(b, joint); });
                form.querySelectorAll('select[data-poder]').forEach(function (s) {
                    var box = document.getElementById(s.getAttribute('data-poder') + '-poder');
                    if (!s.disabled) { show(box, s.value === 'apoderado'); }
                });
            }
            form.addEventListener('change', sync);
            sync();

            // The other owners: one more each time, as many as the contract has room for.
            var others = document.getElementById('otros-titulares'), more = document.getElementById('anadir-titular'), next = others ? others.children.length : 0;
            function renumber() {
                others.querySelectorAll('legend').forEach(function (l, i) { l.textContent = l.getAttribute('data-titulo').replace('__n__', i + 2); });
                more.classList.toggle('hidden', others.children.length >= Number(others.getAttribute('data-max')));
            }
            if (others) {
                more.addEventListener('click', function () {
                    others.insertAdjacentHTML('beforeend', document.getElementById('otro-titular').innerHTML.replaceAll('__i__', next++));
                    renumber();
                    others.lastElementChild.querySelector('input').focus();
                });
                others.addEventListener('click', function (e) {
                    if (e.target.closest('[data-quitar]')) { e.target.closest('fieldset').remove(); renumber(); more.focus(); }
                });
                renumber();
            }

            // Papers: each choice adds to the ones before (a phone gives its photos one by one) and any can be taken off.
            var papers = document.getElementById('adjuntar'), send = form.querySelector('button[type=submit]'), sendText = send.textContent;
            function fits() {
                if (!papers) { return true; }
                var all = [], mb = 1048576;
                papers.querySelectorAll('input[type=file]').forEach(function (i) { if (!i.disabled) { all = all.concat(Array.from(i.files)); } });
                var ok = all.length <= Number(papers.dataset.max) && all.every(function (f) { return f.size <= papers.dataset.maxUno * mb; })
                    && all.reduce(function (sum, f) { return sum + f.size; }, 0) <= papers.dataset.maxMb * mb;
                document.getElementById('adjuntar-limite').classList.toggle('hidden', ok);
                return ok;
            }
            if (papers) {
                papers.querySelectorAll('input[type=file]').forEach(function (input) {
                    var list = input.parentNode.querySelector('.archivos'), kept = [];
                    function draw() {
                        var box = new DataTransfer();
                        list.textContent = '';
                        kept.forEach(function (file, i) {
                            box.items.add(file);
                            var row = document.createElement('li'), name = document.createElement('span'), off = document.createElement('button');
                            name.textContent = file.name;
                            off.type = 'button';
                            off.className = 'secundario';
                            off.textContent = papers.dataset.quitar;
                            off.setAttribute('aria-label', papers.dataset.quitar + ' ' + file.name);
                            off.addEventListener('click', function () { kept.splice(i, 1); draw(); input.focus(); });
                            row.append(name, off);
                            list.append(row);
                        });
                        input.files = box.files;
                        fits();
                    }
                    input.addEventListener('change', function () { kept = kept.concat(Array.from(input.files)); draw(); });
                });
            }
            // Photos take a while to go up: once is enough, because the link works only once.
            form.addEventListener('submit', function (e) {
                if (!fits()) { e.preventDefault(); papers.scrollIntoView(); return; }
                send.disabled = true;
                send.textContent = send.getAttribute('data-enviando');
            });
            window.addEventListener('pageshow', function () { send.disabled = false; send.textContent = sendText; });

            // Municipality from the INE's official list (as in the valuations web): suggestions for the postcode's
            // province; the one chosen leaves its INE code in «…_city_ine». The server checks it either way.
            form.querySelectorAll('input[data-municipio]').forEach(function (input) {
                var p = input.getAttribute('data-municipio'), code = form.querySelector('[name=' + p + '_city_ine]'), list = document.getElementById(p + '-municipios'),
                    cp = form.querySelector('[name=' + p + '_postal_code]'), country = form.querySelector('[name=' + p + '_country]'), known = {}, timer;
                input.addEventListener('input', function () {
                    code.value = known[input.value] || '';
                    clearTimeout(timer);
                    if ((country && country.value !== 'ES') || input.value.trim().length < 2 || known[input.value]) { return; }
                    if (!/^\d{5}$/.test(cp.value.trim())) { input.setCustomValidity(''); input.title = input.getAttribute('data-falta-cp'); return; }
                    timer = setTimeout(function () {
                        fetch('{{ $action }}/municipios?q=' + encodeURIComponent(input.value.trim()) + '&cp=' + cp.value.trim(), { headers: { Accept: 'application/json' }, credentials: 'omit' })
                            .then(function (r) { return r.json(); })
                            .then(function (answer) {
                                list.textContent = '';
                                (answer.municipios || []).forEach(function (m) {
                                    known[m.nombre] = m.ine;
                                    var option = document.createElement('option');
                                    option.value = m.nombre;
                                    if (m.texto !== m.nombre) { option.label = m.texto; }
                                    list.appendChild(option);
                                });
                                code.value = known[input.value] || '';
                            })
                            .catch(function () {});
                    }, 250);
                });
            });

            // «Buscar mi referencia»: Catastro's dwellings at the address written above; picking one fills the field.
            var find = document.getElementById('buscar-rc'), out = document.getElementById('buscar-rc-resultado');
            function value(name) { return (form.querySelector('[name=' + name + ']') || {}).value || ''; }
            function say(text) { out.textContent = text; }
            find.addEventListener('click', function () {
                if (!value('property_address').trim() || !value('property_city').trim()) { say(find.getAttribute('data-falta')); return; }
                function fields() {
                    var data = new FormData();
                    data.append('_token', value('_token'));
                    data.append('direccion', value('property_address'));
                    data.append('municipio', value('property_city'));
                    data.append('cp', value('property_postal_code'));
                    data.append('municipio_ine', value('property_city_ine'));
                    return data;
                }
                function ask(data) {
                    return fetch(find.getAttribute('data-url') + location.search, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'omit' })
                        .then(function (r) { return r.json(); });
                }
                // Catastro from this browser (CORS «*»): the server says which call it lacks («necesita»), the page fetches it
                // and asks again with it. If Catastro cannot be reached from here, the server asks it instead (plan B).
                function fromBrowser(answers) {
                    var data = fields();
                    data.append('modo', 'navegador');
                    data.append('respuestas', JSON.stringify(answers));
                    return ask(data).then(function (answer) {
                        if (answer.estado !== 'necesita') { return answer; }
                        return fetch(answer.url, { headers: { Accept: 'application/json' }, credentials: 'omit', referrerPolicy: 'no-referrer' })
                            .then(function (r) { if (!r.ok) { throw new Error('catastro ' + r.status); } return r.text(); })
                            .then(function (text) { answers[answer.clave] = text; return fromBrowser(answers); });
                    });
                }
                find.disabled = true;
                say(find.getAttribute('data-buscando'));
                fromBrowser({})
                    .catch(function () { return ask(fields()); })
                    .then(function (answer) {
                        say(answer.mensaje || find.getAttribute('data-error'));
                        if (!answer.candidatos || !answer.candidatos.length) { return; }
                        var list = document.createElement('ul');
                        list.className = 'rc-opciones';
                        answer.candidatos.forEach(function (c) {
                            var item = document.createElement('li'), pick = document.createElement('button');
                            pick.type = 'button';
                            pick.textContent = c.texto + ' — ' + c.rc;
                            pick.title = c.direccion;
                            pick.addEventListener('click', function () {
                                var field = document.getElementById('cadastral_reference');
                                field.value = c.rc;
                                say(find.getAttribute('data-puesta').replace(':rc', c.rc));
                                field.focus();
                            });
                            item.appendChild(pick);
                            list.appendChild(item);
                        });
                        out.appendChild(list);
                    })
                    .catch(function () { say(find.getAttribute('data-error')); })
                    .then(function () { find.disabled = false; });
            });
        })();
    </script>
@endif
</div></main>
<footer><strong>{{ $empresa['razon_social'] ?? 'CLARTO SOLUTIONS, S.L.' }}</strong> · CIF {{ $empresa['cif'] ?? '' }} · {{ $empresa['domicilio'] ?? '' }}<br>
    @if ($contacto){{ $contacto }} · @endif<a href="https://clarto.es" rel="noopener noreferrer">clarto.es</a> · <span class="tag">Lo complejo, claro.</span></footer>
@if (filled($placesKey ?? null) && isset($action))
    @include('clarto.google-places', ['key' => $placesKey, 'municipios' => $action.'/municipios'])
@endif
</body>
</html>
