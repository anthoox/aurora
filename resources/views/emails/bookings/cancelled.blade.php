@component('mail::message')
# Reserva cancelada

La reserva **{{ $booking['reference'] }}** ha sido cancelada.

- Servicio: {{ $booking['snapshot']['service'] }}
- Fecha: {{ $booking['snapshot']['date'] }}
- Horario: {{ $booking['snapshot']['time'] }} (Europe/Madrid)

Si añadiste este evento a un calendario personal, elimínalo manualmente.

Gracias,<br>
{{ config('app.name') }}
@endcomponent
