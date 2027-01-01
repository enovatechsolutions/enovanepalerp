<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Comes from the server, because no company exists yet. It is sent during the request, because shared
 * hosting runs no queue worker.
 */
class SignupMail extends Mailable
{
    /**
     * @param  array{signup_url: ?string, login_url: string, valid_hours: int}  $payload  signup_url is null when the email has a login already
     */
    public function __construct(public readonly array $payload) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->payload['signup_url'] === null
                ? 'You already have a login for '.config('app.name')
                : 'Confirm your email for '.config('app.name'),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.signup',
            text: 'emails.signup-text',
            with: ['payload' => $this->payload],
        );
    }
}
