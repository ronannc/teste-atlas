<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TicketIssuedMail extends Mailable
{
    /**
     * @param  array{event_name: string, venue?: ?string, starts_at?: ?string, tickets: list<array{code: string, label?: ?string, sector_name?: ?string}>}  $data
     */
    public function __construct(public array $data) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Seu ingresso para {$this->data['event_name']}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.ticket-issued');
    }
}
