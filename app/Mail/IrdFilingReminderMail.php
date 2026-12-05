<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class IrdFilingReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(public readonly array $summary) {}

    public function envelope(): Envelope
    {
        $company = $this->summary['company_name'] ?? 'Company';
        $dueBs = $this->summary['due_date_bs'] ?? '';
        $periodLabel = $this->summary['due_period_label'] ?? '';
        $daysLeft = $this->summary['days_remaining'] ?? '';

        return new Envelope(
            subject: "[IRD Filing Reminder] {$company} — {$periodLabel} VAT & e-TDS due {$dueBs} ({$daysLeft}d left)",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ird-filing-reminder',
            with: ['summary' => $this->summary],
        );
    }
}
