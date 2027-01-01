import { adToBs } from './bikramSambat';

/**
 * ITA Sec 21(2): largest single cash payment that stays deductible on the given AD date.
 * The Finance Act 2083 lowered it from FY 2083/84 (1 Shrawan 2083).
 */
export function cashPaymentLimit(adDate: string): number {
    const bs = adToBs(adDate);
    if (!bs) return 25000;
    const fiscalStartYear = bs.month >= 4 ? bs.year : bs.year - 1;
    return fiscalStartYear >= 2083 ? 25000 : 50000;
}
