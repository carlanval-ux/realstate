@php
    use App\Capture\Models\Event;
    $c = fn (string $key): string => __('captacion.campos.'.$key);
    $euros = fn ($n): string => $n === null ? '—' : number_format((float) $n, 0, ',', '.').' €';
    $lead = $on->lead;
    $refusal = $on->refusal();
    $day = fn ($at): string => $at === null ? '—' : $at->copy()->timezone('Europe/Madrid')->format('d/m/Y H:i');
@endphp
@include('captacion::estilos')
<div class="cap">
    <div class="cap-two cap-two--wide">
        <div class="cap-pila">
            @if (filled($on->ghl_resumen))
                @php($next = $appointments->firstWhere('estado', 'confirmada'))
                <section class="cap-box">
                    <h3>{{ __('captacion.ficha.resumen') }}</h3>
                    @if ($next)<p><strong>{{ $day($next->empieza_en) }} · {{ __('captacion.modalidades.'.$next->modalidad) }}</strong></p>@endif
                    <p>{{ $on->person() ?: __('captacion.ficha.sin_nombre') }}@if ($lead?->url) · <a href="{{ $lead->url }}" target="_blank" rel="noopener noreferrer">{{ __('captacion.ficha.ver_anuncio') }}</a>@endif</p>
                    <p style="white-space: pre-line">{{ $on->sheet() }}</p>
                    <p style="white-space: pre-line">{{ $on->ghl_resumen }}</p>
                    <p class="cap-soft">{{ __('captacion.ficha.resumen_ayuda') }}</p>
                </section>
            @endif
            <section class="cap-box">
                <h3>{{ __('captacion.ficha.conversacion') }}</h3>
                @if ($messages->isEmpty())
                    <p class="cap-soft">{{ __('captacion.ficha.sin_mensajes') }}</p>
                @else
                    <ul class="cap-list cap-scroll--alto" tabindex="0" aria-label="{{ __('captacion.ficha.conversacion') }}">
                        @foreach ($messages as $message)
                            <li>
                                @if (filled($message->cuerpo))<div class="cap-msg @if ($message->direccion === 'out') cap-msg--out @endif">{{ $message->cuerpo }}</div>@endif
                                <small>{{ __('captacion.envios.'.$message->estado) }} · {{ __('captacion.etapas.'.$message->etapa) }}@if ($message->text) v{{ $message->text->version }}@endif · {{ $day($message->enviado_en ?? $message->enviar_en) }}@if ($message->motivo) · {{ Event::why($message->motivo) }}@endif</small>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
            @if ($appointments->isNotEmpty())
                <section class="cap-box">
                    <h3>{{ __('captacion.embudo.citas') }}</h3>
                    @include('captacion::citas')
                </section>
            @endif
            <details class="cap-box">
                <summary style="cursor: pointer; font-weight: 600">{{ __('captacion.resumen.actividad') }} ({{ $events->count() }})</summary>
                <div class="cap-scroll--alto" style="margin-top: .6rem" tabindex="0" role="region" aria-label="{{ __('captacion.resumen.actividad') }}">@include('captacion::actividad')</div>
            </details>
        </div>
        <div class="cap-pila">
            <section class="cap-box">
                <h3>{{ __('captacion.ficha.anuncio') }}</h3>
                @if ($lead === null && $on->phone() === null)
                    <p class="cap-soft">{{ __('captacion.ficha.sin_datos') }}</p>
                @else
                    <dl class="cap-dl">
                        <div><dt>{{ $c('nombre') }}</dt><dd>{{ $on->person() ?: '—' }}</dd></div>
                        <div><dt>{{ $c('telefono') }}</dt><dd>@if ($on->phone())<a href="tel:{{ $on->phone() }}">{{ $on->phone() }}</a>@else — @endif</dd></div>
                        <div><dt>{{ $c('email') }}</dt><dd>{{ $on->email() ?? '—' }}</dd></div>
                        <div><dt>{{ $c('municipio') }}</dt><dd>{{ $on->town() ?? '—' }}</dd></div>
                        @if ($lead !== null)
                            <div><dt>{{ __('captacion.ficha.precio') }}</dt><dd>{{ $euros($lead->precio) }}@if ($lead->precio_antes) <small>({{ __('captacion.ficha.antes') }} {{ $euros($lead->precio_antes) }})</small>@endif</dd></div>
                            <div><dt>{{ __('captacion.ficha.medidas') }}</dt><dd>{{ implode(' · ', array_filter([$lead->superficie ? number_format($lead->superficie, 0, ',', '.').' m²' : null, $lead->dormitorios ? trans_choice('captacion.ficha.dormitorios', $lead->dormitorios, ['n' => $lead->dormitorios]) : null])) ?: '—' }}</dd></div>
                            <div><dt>{{ __('captacion.ficha.visto') }}</dt><dd>{{ $lead->visto_en?->format('d/m/Y') ?? '—' }}</dd></div>
                            <div><dt>{{ __('captacion.ficha.fuente') }}</dt><dd>@if ($lead->url)<a href="{{ $lead->url }}" target="_blank" rel="noopener noreferrer">{{ \App\Casafari\Models\Lead::portalName($lead->portal) ?? __('captacion.ficha.ver_anuncio') }}</a>@else — @endif</dd></div>
                        @endif
                    </dl>
                @endif
            </section>
            <section class="cap-box">
                <h3>{{ __('captacion.ficha.oportunidad') }}</h3>
                <dl class="cap-dl">
                    <div><dt>{{ $c('estado') }}</dt><dd><strong>{{ __('captacion.estados.'.$on->estado) }}</strong> @if ($on->prueba)<span class="cap-tag">{{ __('captacion.embudo.de_prueba') }}</span>@endif<br><small>{{ Event::why($on->motivo) }} · {{ $day($on->estado_en) }}</small></dd></div>
                    <div><dt>{{ $c('perfil') }}</dt><dd>{{ $on->perfil ? __('captacion.perfiles.'.$on->perfil) : '—' }}@if (count($on->perfiles ?? []) > 1)<br><small>{{ __('captacion.ficha.tambien') }} {{ collect($on->perfiles)->reject(fn ($p) => $p === $on->perfil)->map(fn ($p) => __('captacion.perfiles.'.$p))->implode(', ') }}</small>@endif</dd></div>
                    @if ($on->analisis['interes'] ?? null)<div><dt>{{ $c('interes') }}</dt><dd>{{ __('captacion.intereses.'.$on->analisis['interes']) }}</dd></div>@endif
                    <div><dt>{{ $c('responsable') }}</dt><dd>{{ $on->responsable?->name ?? '—' }}</dd></div>
                    <div><dt>{{ $c('servicio') }}</dt><dd>{{ $on->servicio?->nombre ?? '—' }}</dd></div>
                    <div><dt>{{ $c('campana') }}</dt><dd>{{ $on->campaign?->nombre ?? '—' }}</dd></div>
                    <div><dt>{{ __('captacion.ficha.origen') }}</dt><dd>{{ __('captacion.ficha.origenes.'.$on->origen) }}</dd></div>
                    @if ($on->analisis['objecion'] ?? null)<div><dt>{{ $c('objecion_llamada') }}</dt><dd>{{ __('captacion.objeciones.'.$on->analisis['objecion']) }}</dd></div>@endif
                    @if (filled($on->motivacion))<div><dt>{{ $c('motivacion') }}</dt><dd>{{ $on->motivacion }}</dd></div>@endif
                    @if ($sent = \App\Capture\Proposals::status($on))<div><dt>{{ __('captacion.propuesta.nombre') }}</dt><dd><a href="{{ \App\Capture\Proposals::link($on) }}" target="_blank" rel="noopener noreferrer">{{ $sent }}</a></dd></div>@endif
                    @if ($draft = \App\Capture\Drafts::status($on))<div><dt>{{ __('captacion.borrador.nombre') }}</dt><dd><a href="{{ \App\Capture\Drafts::link($on) }}" target="_blank" rel="noopener noreferrer">{{ $draft }}</a></dd></div>@endif
                    @if ($on->seguir_en)<div><dt>{{ $c('seguir_en') }}</dt><dd>{{ $on->seguir_en->copy()->timezone('Europe/Madrid')->format('d/m/Y') }}</dd></div>@endif
                    @if ($on->honorarios !== null)<div><dt>{{ $c('honorarios') }}</dt><dd>{{ $euros($on->honorarios) }}</dd></div>@endif
                    @if ($on->analisis['demandas'] ?? null)<div><dt>{{ __('captacion.ficha.demandas') }}</dt><dd>{{ implode(', ', $on->analisis['demandas']) }}</dd></div>@endif
                </dl>
                @if (filled($on->nota))<p style="white-space: pre-wrap; margin: .75rem 0 0"><strong>{{ $c('nota') }}:</strong> {{ $on->nota }}</p>@endif
            </section>
            @if ($on->encargo_estado === null && ($form = \App\Owners\OwnerIntake::query()->find($on->intake_id)) && \Illuminate\Support\Facades\Lang::has('captacion.formulario.estados.'.$form->state(), 'es'))
                <section class="cap-box">
                    <h3>{{ __('captacion.formulario.nombre_ficha') }}</h3>
                    <p><strong>{{ __('captacion.formulario.estados.'.$form->state()) }}</strong> <small>· {{ $day($form->used_at ?? $form->created_at) }}</small></p>
                    @if ($form->state() === 'activo' && filled($on->encargo['enlace'] ?? null))
                        <p><a href="{{ $on->encargo['enlace'] }}" target="_blank" rel="noopener noreferrer">{{ __('captacion.encargo.ver_formulario') }}</a> · <a href="{{ $on->encargo['enlace'].'?equipo='.$form->teamToken((int) auth()->id()) }}" target="_blank" rel="noopener noreferrer">{{ __('captacion.encargo.rellenar_formulario') }}</a></p>
                    @elseif ($form->state() === 'usado')
                        @if (filled($form->outcome_detail))<p role="note" style="white-space: pre-wrap">{{ $form->outcome_detail }}</p>@endif
                        @if ($on->party_id !== null)<p><a href="{{ \App\Filament\Owners\OwnerResource::getUrl('view', ['record' => $on->party_id]) }}">{{ __('captacion.formulario.abrir_ficha') }}</a></p>@endif
                    @endif
                </section>
            @endif
            @if ($on->encargo_estado !== null)
                @php($agreed = (array) $on->encargo)
                @php($left = \App\Capture\Mandates::waiting($on))
                <section class="cap-box">
                    <h3>{{ __('captacion.estados.encargo') }}</h3>
                    <p><strong>{{ __('captacion.encargo.estados.'.$on->encargo_estado) }}</strong> <small>· {{ $day($on->encargo_en) }}</small></p>
                    <dl class="cap-dl">
                        @if (isset($agreed['servicio']))
                            <div><dt>{{ __('captacion.encargo.modalidad') }}</dt><dd>{{ $agreed['servicio'] }}@if ($agreed['exclusiva']) · {{ __('captacion.servicios.exclusiva') }}@endif</dd></div>
                            <div><dt>{{ __('captacion.encargo.comision') }}</dt><dd>{{ rtrim(rtrim(number_format($agreed['comision'], 2, ',', ''), '0'), ',') }} %</dd></div>
                            <div><dt>{{ __('captacion.encargo.meses') }}</dt><dd>{{ $agreed['meses'] === 0 ? trans_choice('captacion.propuesta.meses', 0) : $agreed['meses'] }}</dd></div>
                            <div><dt>{{ __('captacion.encargo.precio') }}</dt><dd>{{ $euros($agreed['precio']) }}</dd></div>
                        @endif
                        @if ($left)<div><dt>{{ __('captacion.encargo.falta_firma') }}</dt><dd>{{ $left->name }}</dd></div>@endif
                    </dl>
                    @if ($on->encargo_estado === 'pendiente_datos' && filled($agreed['enlace'] ?? null))
                        <p><a href="{{ $agreed['enlace'] }}" target="_blank" rel="noopener noreferrer">{{ __('captacion.encargo.ver_formulario') }}</a>
                            @if ($form = \App\Owners\OwnerIntake::query()->find($on->intake_id))· <a href="{{ $agreed['enlace'].'?equipo='.$form->teamToken((int) auth()->id()) }}" target="_blank" rel="noopener noreferrer">{{ __('captacion.encargo.rellenar_formulario') }}</a>@endif</p>
                        <p><small>{{ __('captacion.encargo.rellenar_ayuda') }}</small></p>
                    @endif
                    @if (in_array($on->encargo_estado, ['datos_recibidos', 'preparado'], true) && filled($why = \App\Owners\OwnerIntake::query()->find($on->intake_id)?->outcome_detail))
                        <p role="note" style="white-space: pre-wrap">{{ $why }}</p>
                        @if ($on->party_id !== null)<p><a href="{{ \App\Filament\Owners\OwnerResource::getUrl('edit', ['record' => $on->party_id]) }}">{{ __('captacion.encargo.corregir_ficha') }}</a></p>@endif
                    @endif
                </section>
            @endif
            <section class="cap-box">
                <h3>{{ __('captacion.ficha.permiso') }}</h3>
                <p><span class="cap-dot cap-dot--{{ $refusal === null ? 'si' : 'mal' }}">{{ $refusal === null ? __('captacion.ficha.se_puede') : Event::why($refusal) }}</span></p>
                @if ($on->permiso_en !== null)
                    <dl class="cap-dl">
                        <div><dt>{{ __('captacion.permiso.origen') }}</dt><dd>{{ __('captacion.motivos.permiso_'.$on->permiso_origen) }}</dd></div>
                        <div><dt>{{ __('captacion.permiso.apuntado') }}</dt><dd>{{ $on->permisoPor?->name ?? __('captacion.campos.automatico') }} · {{ $day($on->permiso_en) }}</dd></div>
                        <div><dt>{{ __('captacion.permiso.caduca') }}</dt><dd>{{ $on->permiso_caduca?->format('d/m/Y') ?? __('captacion.permiso.sin_caducidad') }}</dd></div>
                        <div><dt>{{ $on->permiso_origen === $on::CRITERION ? __('captacion.configuracion.criterio_contacto') : __('captacion.permiso.prueba') }}</dt><dd>{{ $on->permiso_prueba }}</dd></div>
                    </dl>
                @else
                    <p class="cap-soft">{{ __('captacion.permiso.ayuda') }}</p>
                @endif
            </section>
        </div>
    </div>
</div>
