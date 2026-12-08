<?php

namespace App\Mail;

use App\Models\Rental;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class RentalConfirmationMail extends Mailable
{
    public function __construct(public readonly Rental $rental) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'FleetRent rental confirmation #'.$this->rental->id);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.rental-confirmation');
    }
}
