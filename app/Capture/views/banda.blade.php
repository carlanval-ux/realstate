@include('captacion::estilos')
<p class="cap-banda cap-banda--{{ $estado }}" role="status"><strong>{{ __('captacion.banda.'.$estado.'.titulo') }}</strong> <span>{{ __('captacion.banda.'.$estado.'.texto', ['motivo' => $motivo]) }}</span></p>
