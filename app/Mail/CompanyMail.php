<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;

/**
 * An email written for one company. It is sent during the request, because shared hosting runs no
 * queue worker.
 */
abstract class CompanyMail extends Mailable
{
    /**
     * All companies send from the address of the server, which is the only one it may use. The name
     * and the reply address tell the reader which company wrote.
     *
     * @param  array{company_name: string, company_email: ?string}  $sender
     */
    protected function envelopeFrom(array $sender, string $subject): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), $sender['company_name']),
            replyTo: $sender['company_email'] ? [new Address($sender['company_email'], $sender['company_name'])] : [],
            subject: $subject,
        );
    }
}
