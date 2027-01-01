<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class IrdFilingReminderMail extends CompanyMail
{
    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(public readonly array $summary) {}

    public function envelope(): Envelope
    {
        ['company_name' => $company, 'due_date_bs' => $dueBs, 'due_period_label' => $periodLabel, 'days_remaining' => $daysLeft] = $this->summary;

        return $this->envelopeFrom($this->summary, "[IRD Filing Reminder] {$company} — {$periodLabel} VAT & e-TDS due {$dueBs} ({$daysLeft}d left)");
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ird-filing-reminder',
            with: ['summary' => $this->summary],
        );
    }
}
