<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Support\CompanyContext;

/**
 * How the selected company signs its emails and the pages it shows to people outside.
 */
class CompanySender
{
    public function __construct(private readonly CompanyContext $context) {}

    /**
     * @return array{company_name: string, company_legal_name: string, company_email: ?string}
     */
    public function details(): array
    {
        $settings = CompanySetting::current();
        $name = $settings?->company_name ?: $this->context->currentOrFail()->name;

        return [
            'company_name' => $name,
            'company_legal_name' => $settings?->legal_name ?: $name,
            'company_email' => $settings?->email ?: null,
        ];
    }
}
