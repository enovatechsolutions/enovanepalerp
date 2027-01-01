<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Comes from the server, and is answered by its operator.
 */
class CloudPlanMail extends Mailable
{
    /**
     * @param  array{subject: string, paragraphs: non-empty-list<string>, button: string, url: string, contact_email: ?string}  $payload
     */
    public function __construct(public readonly array $payload) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            replyTo: $this->payload['contact_email'] ? [new Address($this->payload['contact_email'])] : [],
            subject: $this->payload['subject'],
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.cloud-plan',
            text: 'emails.cloud-plan-text',
            with: ['payload' => $this->payload],
        );
    }
}
