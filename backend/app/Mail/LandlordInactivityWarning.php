<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class LandlordInactivityWarning extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $warningDate,
        public string $deactivationDate,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Action required to keep your RentFlow account active');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.landlord-inactivity-warning');
    }
}
