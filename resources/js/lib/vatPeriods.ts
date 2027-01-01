import { FiscalYear } from '../types';
import { adToBs } from './bikramSambat';

export interface VatPeriodOption {
    code: string;
    label: string;
}

/** The BS month of today, for example "2083-09". */
export function currentVatPeriod(today = new Date().toISOString().slice(0, 10)): string {
    const bs = adToBs(today);

    return bs ? `${bs.year}-${String(bs.month).padStart(2, '0')}` : '';
}

export function vatPeriodOptions(fiscalYears: FiscalYear[]): VatPeriodOption[] {
    return fiscalYears.flatMap((year) =>
        (year.periods ?? []).map((period) => ({
            code: period.period_code,
            label: `${period.period_code} (${period.month_name} ${period.bs_year})`,
        }))
    );
}

/** Keeps the chosen period when the company has it. A company without it gets its latest period instead. */
export function availableVatPeriod(wanted: string, options: VatPeriodOption[]): string {
    if (options.length === 0 || options.some((option) => option.code === wanted)) return wanted;

    return options.map((option) => option.code).sort()[options.length - 1];
}
