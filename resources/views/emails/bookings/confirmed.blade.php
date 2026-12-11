@component('mail::message')
# Reserva confirmada

Tu reserva de **{{ $booking['service'] }}** ha sido confirmada.

- **Fecha:** {{ $booking['date'] }}
- **Horario:** {{ $booking['time'] }} (Europe/Madrid)
- **Referencia:** {{ $booking['reference'] }}

@if ($booking['google_calendar_url'])
@component('mail::button', ['url' => $booking['google_calendar_url']])
A&#241;adir a Google Calendar
@endcomponent
@endif

Los cambios posteriores no se sincronizan automaticamente.

Gracias,<br>
{{ config('app.name') }}
@endcomponent
