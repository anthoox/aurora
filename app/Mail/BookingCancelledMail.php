<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class BookingCancelledMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly array $bookingData) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reserva cancelada');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.bookings.cancelled', with: ['booking' => $this->bookingData]);
    }
}
