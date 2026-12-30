@use('App\Filament\Transfers\Figures')
@use('App\Filament\Transfers\QuoteResource')
@use('App\Filament\Transfers\TransferResource')
@use('App\Transfers\Documents')
@use('App\Transfers\Signatures')
@use('App\Transfers\Quotes')
@use('App\Transfers\TransferAccess')
{{-- How a quote stands: its state, what it is waiting for and, once issued, the papers and the answer of each one who pays. --}}
@php
    $estado = QuoteResource::state($quote);
    $ofrecido = in_array($quote->estado, ['emitido', 'aceptado'], true);
    $aprobacion = $quote->aprobacion['estado'] ?? null;
    $conflicto = $quote->conflicto['sin_conflicto'] ?? null;
    $dos = $quote->editable() && Quotes::bothServices($quote);
    $enlace = fn ($otro) => $otro !== null && QuoteResource::canView($otro) ? QuoteResource::getUrl('edit', ['record' => $otro]) : null;
    $relacionados = array_filter([
        ['texto' => 'sustituye_a', 'quote' => $quote->replaces],
        ...$quote->replacements->map(fn ($otro) => ['texto' => $quote->estado === 'sustituido' && $otro->estado !== 'simulacion' ? 'sustituido_por' : 'revisado_en', 'quote' => $otro])->all(),
    ], fn ($relacion) => $relacion['quote'] !== null);
@endphp
<div class="tra">
    @include('traspasos::estilos')

    <p>
        <span class="tra-tag tra-tag--{{ $estado }}">{{ __('traspasos.estados.'.$estado) }}</span>
        {{ __('traspasos.estados_ayuda.'.$estado) }}
        @if ($estado === 'emitido' && $quote->valido_hasta !== null)
            {{ __('traspasos.situacion.valido_hasta', ['fecha' => $quote->valido_hasta->format('d/m/Y')]) }}
        @endif
    </p>

    @if ($quote->transfer !== null)
        <p class="tra-soft">
            {{ __('traspasos_ficha.de_traspaso') }}
            @if (TransferResource::canView($quote->transfer))
                <a href="{{ TransferResource::getUrl('edit', ['record' => $quote->transfer]) }}">{{ $quote->transfer->referencia }} · {{ $quote->transfer->nombre }}</a>
            @else
                {{ $quote->transfer->referencia }}
            @endif
        </p>
    @endif
    @if ($propuesta !== null)
        @include('traspasos::recalculo')
    @endif
    @if (filled($quote->motivo_cambio))
        <p class="tra-soft">{{ __('traspasos.situacion.motivo', ['motivo' => $quote->motivo_cambio]) }}</p>
    @endif
    @foreach ($relacionados as $relacion)
        <p class="tra-soft">
            {{ __('traspasos.situacion.'.$relacion['texto']) }}
            @if ($url = $enlace($relacion['quote']))
                <a href="{{ $url }}">{{ $relacion['quote']->referencia }}</a>
            @else
                {{ $relacion['quote']->referencia }}
            @endif
        </p>
    @endforeach

    @if ($quote->editable())
        @if ($aprobacion !== null)
            <p class="tra-aviso {{ ['aprobada' => 'tra-aviso--bien', 'rechazada' => 'tra-aviso--mal'][$aprobacion] ?? 'tra-aviso--ojo' }}">
                {{ __('traspasos.situacion.aprobacion_'.$aprobacion) }}
                @if (filled($quote->aprobacion['respuesta'] ?? null))
                    «{{ $quote->aprobacion['respuesta'] }}»
                @endif
            </p>
        @elseif ($falta_aprobacion)
            <p class="tra-aviso tra-aviso--ojo">{{ __('traspasos.situacion.falta_aprobacion') }}</p>
        @endif
        @if ($dos)
            <p class="tra-aviso {{ $conflicto === true ? 'tra-aviso--bien' : ($conflicto === false ? 'tra-aviso--mal' : 'tra-aviso--ojo') }}">
                {{ __('traspasos.situacion.conflicto_'.($conflicto === null ? 'falta' : ($conflicto ? 'no' : 'si'))) }}
                @if ($conflicto !== null)
                    <span class="tra-soft">{{ $quote->conflicto['nombre'] ?? '' }}: {{ $quote->conflicto['nota'] ?? '' }}</span>
                @endif
            </p>
        @endif
    @endif

    @if ($ofrecido)
        @php
            $firmas = Signatures::ofQuote($quote);
            $firma_el = TransferAccess::allows(auth()->user(), $quote->team_id, TransferAccess::SIGN);
        @endphp
        <section class="tra-box tra" aria-label="{{ __('traspasos.situacion.pagadores') }}">
            <h3>{{ __('traspasos.situacion.pagadores') }}</h3>
            <ul class="tra-pagadores">
                @foreach ($quote->payers as $pagador)
                    @php $documentos = Documents::available($quote, $pagador); @endphp
                    <li wire:key="pagador-{{ $pagador->id }}">
                        <div class="tra-fila"><span>{{ $nombres[$pagador->clave] }}</span> <strong>{{ Figures::euros($pagador->total_cents) }}</strong></div>
                        <div class="tra-soft">
                            @if ($pagador->total_cents <= 0)
                                {{ __('traspasos.situacion.no_paga') }}
                            @elseif ($pagador->aceptado_at !== null)
                                {{ __('traspasos.situacion.aceptado', ['fecha' => $pagador->aceptado_at->timezone('Europe/Madrid')->format('d/m/Y H:i')]) }}
                                {{ $pagador->aceptacion_nota }}
                            @else
                                {{ __('traspasos.situacion.sin_aceptar') }}
                            @endif
                        </div>
                        <div class="tra-botones">
                            @foreach ($documentos as $tipo)
                                <button type="button" class="tra-btn" wire:click="documento('{{ $tipo }}', {{ $pagador->id }})" wire:loading.attr="disabled" wire:target="documento">{{ __('traspasos_documentos.tipos.'.$tipo) }}</button>
                            @endforeach
                            @if ($documentos !== [])
                                <button type="button" class="tra-btn" wire:click="mountAction('datos', { pagador: {{ $pagador->id }} })">{{ __('traspasos.acciones.datos') }}</button>
                            @endif
                            @if ($estado === 'emitido' && $pagador->aceptado_at === null && $pagador->total_cents > 0)
                                <button type="button" class="tra-btn tra-btn--si" wire:click="mountAction('aceptar', { pagador: {{ $pagador->id }} })">{{ __('traspasos.acciones.aceptar') }}</button>
                            @endif
                        </div>
                        @foreach (Documents::signable($quote, $pagador) as $tipo)
                            @php
                                $firma = $firmas->get($pagador->id.':'.$tipo);
                                $como = $firma === null ? 'pendiente' : Signatures::state($firma);
                            @endphp
                            <div class="tra-botones" style="align-items: center" wire:key="firma-{{ $pagador->id }}-{{ $tipo }}">
                                <span>{{ __('traspasos_documentos.tipos.'.$tipo) }}</span>
                                <span class="tra-tag tra-tag--{{ ['firmado' => 'aceptado', 'rechazado' => 'rechazado', 'caducado' => 'caducado'][$como] ?? '' }}">{{ __('traspasos_firma.estados.'.$como) }}</span>
                                @if ($firma_el && ! in_array($como, ['enviado', 'firmado'], true) && $estado !== 'caducado')
                                    <button type="button" class="tra-btn" wire:click="mountAction('texto', { pagador: {{ $pagador->id }}, tipo: '{{ $tipo }}' })">{{ __('traspasos_firma.acciones.texto') }}</button>
                                    <button type="button" class="tra-btn" wire:click="mountAction('firmar', { pagador: {{ $pagador->id }}, tipo: '{{ $tipo }}' })">{{ __('traspasos_firma.acciones.firmar') }}</button>
                                @endif
                                @if ($firma_el && $como === 'enviado')
                                    <button type="button" class="tra-btn" wire:click="mountAction('enlace', { firma: {{ $firma->id }} })">{{ __('traspasos_firma.acciones.enlace') }}</button>
                                    <button type="button" class="tra-btn" wire:click="mountAction('anularFirma', { firma: {{ $firma->id }} })">{{ __('traspasos_firma.acciones.anularFirma') }}</button>
                                @endif
                                @if ($firma_el && $como !== 'firmado')
                                    <button type="button" class="tra-btn" wire:click="mountAction('papel', { pagador: {{ $pagador->id }}, tipo: '{{ $tipo }}' })">{{ __('traspasos_firma.acciones.papel') }}</button>
                                @endif
                                @foreach (array_intersect(Signatures::FILES, $firma?->request->documents->pluck('kind')->all() ?? []) as $archivo)
                                    <button type="button" class="tra-btn" wire:click="firmado({{ $firma->id }}, '{{ $archivo }}')" wire:loading.attr="disabled" wire:target="firmado">{{ __('traspasos_firma.archivos.'.$archivo) }}</button>
                                @endforeach
                            </div>
                        @endforeach
                    </li>
                @endforeach
            </ul>
            <p class="tra-soft">{{ __('traspasos.situacion.documentos_ayuda') }}</p>
            <p class="tra-soft">{{ __('traspasos_firma.ayudas.pagadores') }}</p>
        </section>
    @elseif (! $quote->editable() && TransferAccess::allows(auth()->user(), $quote->team_id, TransferAccess::SIGN))
        @foreach (Signatures::ofQuote($quote)->filter(fn ($firma) => Signatures::state($firma) === 'enviado') as $firma)
            <div class="tra-aviso tra-aviso--ojo" wire:key="firma-viva-{{ $firma->id }}">
                {{ __('traspasos_firma.ayudas.sigue_viva', ['documento' => __('traspasos_documentos.tipos.'.$firma->tipo)]) }}
                <button type="button" class="tra-btn" wire:click="mountAction('anularFirma', { firma: {{ $firma->id }} })">{{ __('traspasos_firma.acciones.anularFirma') }}</button>
            </div>
        @endforeach
    @endif
</div>
