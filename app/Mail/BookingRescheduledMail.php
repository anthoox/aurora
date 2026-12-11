<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class BookingRescheduledMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly array $bookingData) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Cambio en tu reserva');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.bookings.rescheduled', with: ['booking' => $this->bookingData]);
    }
}
