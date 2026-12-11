@component('mail::message')
# Reserva reprogramada

Tu reserva **{{ $booking['reference'] }}** ha sido modificada.

**Datos anteriores**

- Servicio: {{ $booking['before']['service'] }}
- Fecha: {{ $booking['before']['date'] }}
- Horario: {{ $booking['before']['time'] }} (Europe/Madrid)

**Datos actualizados**

- Servicio: {{ $booking['after']['service'] }}
- Fecha: {{ $booking['after']['date'] }}
- Horario: {{ $booking['after']['time'] }} (Europe/Madrid)

@if ($booking['google_calendar_url'])
@component('mail::button', ['url' => $booking['google_calendar_url']])
A&#241;adir el nuevo horario a Google Calendar
@endcomponent
@endif

El evento añadido anteriormente a tu calendario personal no se actualiza automáticamente.

Gracias,<br>
{{ config('app.name') }}
@endcomponent
