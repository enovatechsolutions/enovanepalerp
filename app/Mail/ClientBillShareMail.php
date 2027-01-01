<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ClientBillShareMail extends CompanyMail
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public readonly array $payload) {}

    public function envelope(): Envelope
    {
        return $this->envelopeFrom($this->payload, "[{$this->payload['company_name']}] Bill Shared With You: {$this->payload['title']}");
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.client-bill-share',
            with: ['payload' => $this->payload],
        );
    }
}
