<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class BookingConfirmedMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly array $bookingData) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirmación de tu reserva');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.bookings.confirmed', with: ['booking' => $this->bookingData]);
    }
}
