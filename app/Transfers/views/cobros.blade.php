@use('App\Filament\Transfers\Figures')
@use('App\Transfers\Charges')
{{-- What is to be billed for a transfer and what has come in (App\Transfers\Charges::summary), with what may be done now. Its buttons only say which: the amounts are worked out again. --}}
@php
    $cuenta = fn (string $concepto, string $rol): string => __('traspasos_cobros.conceptos.'.$concepto).' · '.__('traspasos_participantes.roles.'.$rol);
    $varias = count($cuentas['lineas']) > 1;
    // With two engagements of the same thing for the same payer, which one it is.
    $titulo = fn (array $linea): string => $cuenta($linea['concepto'], $linea['rol']).(collect($cuentas['lineas'])->where('concepto', $linea['concepto'])->where('rol', $linea['rol'])->count() > 1 ? ' · '.$linea['referencia'] : '');
@endphp
<div class="tra">
    @include('traspasos::estilos')
    <p class="tra-soft">{{ __('traspasos_cobros.avisos.solo_registro') }}</p>
    @foreach ($cuentas['avisos'] as $aviso)
        <p class="tra-aviso tra-aviso--ojo">{{ $aviso }}</p>
    @endforeach
    @unless ($albaranes)
        <p class="tra-aviso">{{ __('traspasos_cobros.avisos.albaran_administracion') }}</p>
    @endunless

    @if ($cuentas['lineas'] === [])
        <p class="tra-aviso">{{ __('traspasos_cobros.avisos.sin_presupuesto') }}</p>
    @endif

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); gap: .75rem">
        @foreach ([...$cuentas['lineas'], ...($varias ? ['total' => $cuentas['total']] : [])] as $clave => $linea)
            <section class="tra-box tra" style="align-content: start" aria-labelledby="cobros-{{ $loop->index }}" wire:key="cobros-{{ $clave }}">
                <h3 id="cobros-{{ $loop->index }}">{{ $clave === 'total' ? __('traspasos_cobros.resumen.total') : $titulo($linea) }}</h3>
                <dl class="tra-lineas">
                    @foreach (Charges::SUMS as $suma)
                        <div @class(['tra-suma' => in_array($suma, ['pendiente', 'devolver'], true)])>
                            <dt>{{ __('traspasos_cobros.resumen.'.$suma) }}</dt>
                            <dd>{{ Figures::euros($linea[$suma]) }}</dd>
                        </div>
                        @if ($suma === 'cobrado' && ($linea['arras'] ?? 0) !== 0)
                            <div class="tra-sub tra-soft"><dt>{{ __('traspasos_cobros.resumen.arras') }}</dt><dd>{{ Figures::euros($linea['arras']) }}</dd></div>
                        @endif
                    @endforeach
                </dl>
                @if ($clave !== 'total')
                    @if ($linea['en_arras'] !== null)
                        <p class="tra-soft">{{ __('traspasos_cobros.motivos.en_arras') }}</p>
                    @endif
                    <div class="tra-botones">
                        @if ($linea['cobrable'] > 0 && $linea['en_arras'] !== 'pendiente_cobrado_el')
                            <button type="button" class="tra-btn" aria-label="{{ __('traspasos_cobros.acciones.cobrar') }}: {{ $titulo($linea) }}" wire:click="mountAction('cobrar', { cuenta: '{{ $clave }}' })">{{ __('traspasos_cobros.acciones.cobrar') }}</button>
                        @endif
                        @if ($linea['devolvible'] > 0 && $linea['en_arras'] !== 'devuelto_el')
                            <button type="button" class="tra-btn" aria-label="{{ __('traspasos_cobros.acciones.devolver') }}: {{ $titulo($linea) }}" wire:click="mountAction('devolver', { cuenta: '{{ $clave }}' })">{{ __('traspasos_cobros.acciones.devolver') }}</button>
                        @endif
                    </div>
                @endif
            </section>
        @endforeach
    </div>
    @if ($cuentas['lineas'] !== [])
        <p class="tra-soft">{{ __('traspasos_cobros.ayudas.resumen') }}</p>
    @endif

    @if ($cuentas['pasos'] !== [])
        <section class="tra-box tra" aria-labelledby="cobros-pasos">
            <h3 id="cobros-pasos">{{ __('traspasos_cobros.resumen.pasos') }}</h3>
            <ul class="tra-pagadores">
                @foreach ($cuentas['pasos'] as $paso)
                    <li wire:key="paso-{{ $paso['marca'] }}">
                        <div class="tra-fila">
                            <span>{{ $paso['concepto'] === 'fijo' && $paso['orden'] === 1 ? __('traspasos_cobros.conceptos.fijo') : Str::ucfirst($paso['hito']) }}</span>
                            <strong>{{ Figures::euros($paso['base'] + $paso['iva']) }}</strong>
                        </div>
                        <div class="tra-soft">{{ $cuenta($paso['concepto'] === 'fijo' ? 'servicio' : $paso['concepto'], $paso['rol']) }} · {{ $paso['referencia'] }}</div>
                        @if ($paso['base'] < 0)
                            <div class="tra-aviso tra-aviso--ojo">{{ __('traspasos_cobros.avisos.abono') }}</div>
                        @endif
                        <div class="tra-botones">
                            <button type="button" class="tra-btn tra-btn--si" aria-label="{{ __('traspasos_cobros.acciones.alcanzar') }}: {{ $paso['hito'] }}, {{ $cuenta($paso['concepto'], $paso['rol']) }}" wire:click="mountAction('alcanzar', { paso: '{{ $paso['marca'] }}' })">{{ __('traspasos_cobros.acciones.alcanzar') }}</button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($apuntes->isNotEmpty())
        <section class="tra-box tra" aria-labelledby="cobros-apuntes">
            <h3 id="cobros-apuntes">{{ __('traspasos_cobros.resumen.apuntes') }}</h3>
            <ul class="tra-pagadores">
                @foreach ($apuntes as $apunte)
                    <li wire:key="apunte-{{ $apunte->id }}">
                        <div class="tra-fila">
                            <span>
                                {{ __('traspasos_cobros.apuntes.'.($apunte->cents < 0 ? 'devolucion' : 'cobro')) }} · {{ $cuenta($apunte->concepto, $apunte->rol) }}
                                @if ($apunte->anulado_at !== null)
                                    <span class="tra-tag">{{ __('traspasos_cobros.albaranes.anulado') }}</span>
                                @endif
                            </span>
                            <strong>{{ Figures::euros($apunte->cents) }}</strong>
                        </div>
                        <div class="tra-soft">{{ implode(' · ', array_filter([$apunte->fecha->format('d/m/Y'), $apunte->quote?->referencia, $apunte->nota, $apunte->anulado_motivo])) }}</div>
                        @if ($apunte->anulado_at === null)
                            <div class="tra-botones">
                                <button type="button" class="tra-btn" aria-label="{{ __('traspasos_cobros.acciones.anularApunte') }}: {{ $apunte->fecha->format('d/m/Y') }}, {{ Figures::euros($apunte->cents) }}" wire:click="mountAction('anularApunte', { apunte: {{ $apunte->id }} })">{{ __('traspasos_cobros.acciones.anularApunte') }}</button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
