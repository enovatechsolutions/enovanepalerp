<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ClientBillOtpMail extends CompanyMail
{
    /**
     * @param  array{company_name: string, company_legal_name: string, company_email: ?string, title: string, otp_code: string}  $payload
     */
    public function __construct(public readonly array $payload) {}

    public function envelope(): Envelope
    {
        return $this->envelopeFrom($this->payload, "[{$this->payload['company_name']}] Verification Code for {$this->payload['title']}");
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.client-bill-otp',
            with: ['payload' => $this->payload],
        );
    }
}
