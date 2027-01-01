<?php

namespace App\Support;

final class SalaryTaxSplit
{
    /**
     * Split the withheld tax and the pay it was charged on between the 1% social security tax
     * (11211) and remuneration tax (11112), which are deposited under separate revenue heads.
     *
     * @param  array<string, mixed>  $snapshot  tax calculation stored with the payment
     * @return array{sst_tax_npr: string, sst_payment_npr: string, remuneration_tax_npr: string, remuneration_payment_npr: string}
     */
    public static function byRevenueHead(string $taxNpr, string $grossNpr, array $snapshot): array
    {
        $tax = Money::round($taxNpr, 2);
        $gross = Money::round($grossNpr, 2);
        $otherIncome = (string) ($snapshot['other_employer_income_npr'] ?? '0');
        $sstSlab = collect($snapshot['slab_breakdown'] ?? [])
            ->first(fn (array $slab) => $slab['is_sst_slab'] ?? Money::eq((string) $slab['rate_percent'], '1'));

        $sstIncome = '0.00';
        if ($sstSlab) {
            $sstIncome = Money::gt($sstSlab['taxable_slice_npr'], $otherIncome)
                ? Money::sub($sstSlab['taxable_slice_npr'], $otherIncome, 2)
                : '0.00';
        }

        $sstTax = $snapshot['monthly_sst_npr'] ?? null;
        if ($sstTax === null) {
            // Payroll calculated before the monthly split was stored: use the 1% slab's part of the year's tax
            $annualTax = Money::sub($snapshot['combined_annual_tax_npr'] ?? '0', $snapshot['other_employer_baseline_tax_npr'] ?? '0', 2);
            $sstTax = Money::gt($annualTax, '0')
                ? Money::round(Money::div(Money::mul($tax, Money::percent($sstIncome, '1', 2), 4), $annualTax, 4), 2)
                : '0.00';
        }

        $remunerationTax = Money::sub($tax, $sstTax, 2);
        $taxableIncome = Money::sub($snapshot['combined_taxable_income_npr'] ?? '0', $otherIncome, 2);
        $sstPayment = match (true) {
            Money::isZero($sstTax) => '0.00',
            Money::isZero($remunerationTax) || Money::lte($taxableIncome, '0') => $gross,
            default => Money::round(Money::div(Money::mul($gross, $sstIncome, 4), $taxableIncome, 4), 2),
        };

        return [
            'sst_tax_npr' => Money::round($sstTax, 2),
            'sst_payment_npr' => $sstPayment,
            'remuneration_tax_npr' => $remunerationTax,
            'remuneration_payment_npr' => Money::sub($gross, $sstPayment, 2),
        ];
    }
}
