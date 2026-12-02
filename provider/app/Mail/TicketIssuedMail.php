<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class TicketIssuedMail extends Mailable
{
    /**
     * @param  array{event_name: string, venue?: ?string, starts_at?: ?string, ticket_code: string}  $data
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
