import { PlanPayment, PlanPeriod } from '../types';
import { adToBs } from './bikramSambat';

export const PERIOD_LABELS: Record<PlanPeriod, string> = { monthly: '1 month', yearly: '1 year' };

export const PAYMENT_STATUS: Record<PlanPayment['status'], { label: string; pill: string }> = {
    waiting: { label: 'Being checked', pill: 'pill--warn' },
    approved: { label: 'Approved', pill: 'pill--good' },
    refused: { label: 'Not accepted', pill: 'pill--bad' },
};

/** A day in both calendars, for example "2027-03-03 (19 Falgun 2083)". */
export function bothCalendars(adDate: string): string {
    const bs = adToBs(adDate);

    return bs ? `${adDate} (${bs.day} ${bs.month_name} ${bs.year})` : adDate;
}

/** "today", "tomorrow" or "in 5 days". */
export function whenItEnds(daysLeft: number): string {
    if (daysLeft === 0) return 'today';
    return daysLeft === 1 ? 'tomorrow' : `in ${daysLeft} days`;
}
