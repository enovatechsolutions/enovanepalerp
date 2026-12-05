<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>IRD Filing Reminder</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f6f4f1; color: #1c1517; padding: 24px; margin: 0;">
    <div style="max-width: 640px; margin: 0 auto; background: #ffffff; border: 1px solid #e5dedd; border-radius: 12px; overflow: hidden;">
        <div style="background: #d4502a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em; opacity: 0.9;">
                Nepal IRD Statutory Filing Reminder
            </div>
            <h1 style="margin: 6px 0 0; font-size: 20px; font-weight: 700;">
                {{ $summary['company_legal_name'] }} (PAN: {{ $summary['pan_number'] ?? 'N/A' }})
            </h1>
        </div>

        <div style="padding: 24px; font-size: 14px; line-height: 1.55;">
            <p style="margin-top: 0;">
                Today is <strong>{{ $summary['today_bs'] }} BS</strong> ({{ $summary['today_ad'] }} AD).
                Your monthly IRD filings for <strong>{{ $summary['due_period_label'] }} ({{ $summary['due_period_code'] }})</strong>
                are due by <strong>{{ $summary['due_date_bs'] }} BS</strong> ({{ $summary['due_date_ad'] }} AD) —
                <strong>{{ $summary['days_remaining'] }} day(s) remaining</strong>.
            </p>

            @if(!empty($summary['vat_summary']))
                <div style="background: #f9f6f5; border: 1px solid #e5dedd; border-radius: 10px; padding: 14px 16px; margin: 16px 0;">
                    <div style="font-weight: 700; font-size: 14px; margin-bottom: 8px;">
                        1. Monthly VAT Return (Schedule-10) — Status: {{ strtoupper($summary['vat_summary']['status']) }} / {{ strtoupper($summary['vat_summary']['settlement_status']) }}
                    </div>
                    <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                        <tr>
                            <td style="padding: 4px 0; color: #685b5f;">Total Output VAT (Sales + Reverse Charge)</td>
                            <td style="padding: 4px 0; text-align: right; font-family: monospace;">NPR {{ $summary['vat_summary']['total_output_vat_npr'] }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 4px 0; color: #685b5f;">Claimable Input VAT (Schedule 8)</td>
                            <td style="padding: 4px 0; text-align: right; font-family: monospace;">NPR {{ $summary['vat_summary']['claimable_input_vat_npr'] }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 4px 0; font-weight: 700;">Net VAT Payable</td>
                            <td style="padding: 4px 0; text-align: right; font-family: monospace; font-weight: 700;">NPR {{ $summary['vat_summary']['vat_payable_npr'] }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 4px 0; color: #685b5f;">Excess Input Credit C/F</td>
                            <td style="padding: 4px 0; text-align: right; font-family: monospace;">NPR {{ $summary['vat_summary']['excess_credit_npr'] }}</td>
                        </tr>
                    </table>
                </div>
            @endif

            @if(!empty($summary['pending_remittances']))
                <div style="background: #fff9f2; border: 1px solid #f0d7b5; border-radius: 10px; padding: 14px 16px; margin: 16px 0;">
                    <div style="font-weight: 700; font-size: 14px; margin-bottom: 8px; color: #875100;">
                        2. Pending e-TDS &amp; Statutory Remittances ({{ $summary['due_period_code'] }})
                    </div>
                    <table style="width: 100%; border-collapse: collapse; font-size: 13px;">
                        @foreach($summary['pending_remittances'] as $rem)
                            <tr>
                                <td style="padding: 4px 0;">{{ $rem['head'] }}</td>
                                <td style="padding: 4px 0; text-align: right; font-family: monospace; font-weight: 700;">NPR {{ $rem['pending_npr'] }}</td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            @endif

            @if(!empty($summary['other_due_filings']))
                <div style="background: #f2f6fc; border: 1px solid #cfe0f5; border-radius: 10px; padding: 14px 16px; margin: 16px 0;">
                    <div style="font-weight: 700; font-size: 14px; margin-bottom: 8px; color: #1f5bbd;">
                        3. Other Upcoming Tax Filings
                    </div>
                    <ul style="margin: 0; padding-left: 18px; font-size: 13px;">
                        @foreach($summary['other_due_filings'] as $other)
                            <li style="margin-bottom: 4px;">{{ $other }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <p style="margin: 20px 0 8px;">
                <a href="{{ $summary['portal_sheet_url'] }}" style="display: inline-block; background: #d4502a; color: #ffffff; text-decoration: none; padding: 10px 18px; border-radius: 8px; font-weight: 600;">
                    Open IRD Portal Filing Sheet in ERP
                </a>
            </p>
            <p style="font-size: 12px; color: #685b5f; margin-bottom: 0;">
                Reminder triggered automatically on BS day {{ $summary['today_bs_day'] }} (configured schedule: {{ implode(', ', $summary['configured_bs_days']) }} of due month).
            </p>
        </div>
    </div>
</body>
</html>
