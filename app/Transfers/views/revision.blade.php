@use('App\Filament\Transfers\Figures')
@use('App\Transfers\Reviews')
{{-- Over the findings of an independent review: what it is about, how it stands and what has been handed over. The risk is always written, never only a colour. --}}
@php
    $texto = fn (string $clave, array $datos = []): string => __('traspasos_revision.cabecera.'.$clave, $datos);
    $alcance = $presupuesto?->entrada['revision'] ?? [];
    $datos = array_filter([
        __('traspasos.campos.areas') => implode(', ', array_map(fn (string $area): string => __('traspasos.areas.'.$area), $alcance['areas'] ?? [])),
        ...collect(['ejercicios', 'sociedades', 'centros', 'volumen', 'muestras', 'profesionales', 'plazo_dias', 'entregables'])->mapWithKeys(fn (string $campo): array => [__('traspasos.campos.'.$campo) => $alcance[$campo] ?? null]),
    ], filled(...));
@endphp
<div class="tra">
    @include('traspasos::estilos')

    @if ($revisiones->count() > 1)
        <label class="tra-fila">
            <span>{{ $texto('cual') }}</span>
            <select wire:model.live="revision" style="max-width: 100%; border: 1px solid rgba(128,128,128,.45); border-radius: .5rem; padding: .4rem .6rem; background: transparent; font: inherit">
                @foreach ($revisiones as $una)
                    <option value="{{ $una->id }}" @selected($una->is($revision))>{{ $texto('opcion', ['parte' => mb_strtolower(__('traspasos_documentos.partes.'.$una->para)), 'estado' => __('traspasos_revision.estados.'.$una->estado), 'fecha' => $una->created_at->timezone('Europe/Madrid')->format('d/m/Y'), 'referencia' => $una->quote?->referencia]) }}</option>
                @endforeach
            </select>
        </label>
    @endif

    @if ($aviso !== null)
        <p class="tra-aviso tra-aviso--ojo" role="status">{{ __('traspasos_revision.motivos.'.$aviso) }}</p>
    @endif

    <div class="tra-box tra">
        <dl class="tra-pagadores">
            <div class="tra-fila"><dt>{{ $texto('estado') }}</dt><dd><strong>{{ __('traspasos_revision.estados.'.$revision->estado) }}</strong></dd></div>
            @if (filled($revision->motivo))
                <div class="tra-fila"><dt>{{ $texto($revision->estado === 'cancelada' ? 'motivo' : 'motivo_reapertura') }}</dt><dd>{{ $revision->motivo }}</dd></div>
            @endif
            <div class="tra-fila"><dt>{{ $texto('para') }}</dt><dd>{{ __('traspasos_documentos.partes.'.$revision->para) }}@if (filled($cliente)) · {{ $cliente }}@endif @if ($presupuesto) · {{ $presupuesto->referencia }}@endif</dd></div>
            <div class="tra-fila"><dt>{{ $texto('encargado') }}</dt><dd>{{ $revision->encargado->name ?? '—' }}</dd></div>
            <div class="tra-fila">
                <dt>{{ $texto('plazo') }}</dt>
                <dd>{{ $revision->plazo_el?->format('d/m/Y') ?? '—' }}
                    @if ($revision->plazo_el !== null && in_array($revision->estado, Reviews::OPEN, true) && $revision->plazo_el->toDateString() < now('Europe/Madrid')->toDateString())
                        <span class="tra-tag tra-tag--caducado">{{ $texto('vencido') }}</span>
                    @endif
                </dd>
            </div>
        </dl>
    </div>

    <section class="tra-box tra" aria-label="{{ $texto('riesgos') }}">
        <h3>{{ $texto('riesgos') }}</h3>
        <ul class="tra-botones" style="margin: 0; padding: 0; list-style: none">
            @foreach ($resumen['riesgos'] as $riesgo => $cuantos)
                <li class="tra-tag {{ $cuantos === 0 ? '' : (['critico' => 'tra-tag--rechazado', 'alto' => 'tra-tag--caducado'][$riesgo] ?? '') }}">{{ __('traspasos_revision.riesgos.'.$riesgo) }}: <strong>{{ $cuantos }}</strong></li>
            @endforeach
        </ul>
        <p class="tra-total"><span>{{ $texto('impacto') }}</span> <strong>{{ $resumen['impacto'] === null ? $texto('sin_impacto') : Figures::euros($resumen['impacto']) }}</strong></p>
        <p class="tra-soft">{{ $texto('sin_descartados') }}</p>
    </section>

    @if ($entregas->isNotEmpty())
        <section class="tra-box tra" aria-label="{{ $texto('entregas') }}">
            <h3>{{ $texto('entregas') }}</h3>
            <ul class="tra-pagadores">
                @foreach ($entregas as $entrega)
                    @php $nombre = $texto('version', ['documento' => __('traspasos_documentos.tipos.'.$entrega->tipo), 'version' => $entrega->version]); @endphp
                    <li class="tra-fila">
                        <span>{{ $nombre }}<br><span class="tra-soft">{{ $texto('entregado', ['fecha' => $entrega->entregado_el->format('d/m/Y')]) }}</span></span>
                        <button type="button" class="tra-btn" wire:click="descargar({{ $entrega->id }})" wire:loading.attr="disabled" wire:target="descargar" aria-label="{{ $texto('descargar') }}: {{ $nombre }}">{{ $texto('descargar') }}</button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($datos !== [])
        <details class="tra-box">
            <summary>{{ $texto('alcance') }}</summary>
            <dl class="tra-pagadores">
                @foreach (array_filter([$texto('nivel') => $presupuesto->resultado['revision']['nombre'] ?? null, ...$datos], filled(...)) as $nombre => $valor)
                    <div><dt class="tra-soft">{{ $nombre }}</dt><dd style="margin: 0; white-space: pre-line">{{ $valor }}</dd></div>
                @endforeach
            </dl>
        </details>
    @endif

    @if (filled($revision->conclusiones))
        <details class="tra-box">
            <summary>{{ $texto('conclusiones') }}</summary>
            <p style="white-space: pre-line">{{ $revision->conclusiones }}</p>
        </details>
    @endif
</div>
