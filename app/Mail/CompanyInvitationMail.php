<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class CompanyInvitationMail extends CompanyMail
{
    /**
     * @param  array{company_name: string, company_legal_name: string, company_email: ?string, email: string, designation: ?string, invitation_url: string, expires_at: string}  $payload
     */
    public function __construct(public readonly array $payload) {}

    public function envelope(): Envelope
    {
        return $this->envelopeFrom($this->payload, "Invitation to join {$this->payload['company_name']}");
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.company-invitation',
            with: ['payload' => $this->payload],
        );
    }
}
