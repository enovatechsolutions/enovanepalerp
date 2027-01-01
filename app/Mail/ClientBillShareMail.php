<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ClientBillShareMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public readonly array $payload) {}

    public function envelope(): Envelope
    {
        $company = $this->payload['company_name'] ?? 'Company';
        $title = $this->payload['title'] ?? 'Shared Bill';

        return new Envelope(
            subject: "[{$company}] Bill Shared With You: {$title}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.client-bill-share',
            with: ['payload' => $this->payload],
        );
    }
}
