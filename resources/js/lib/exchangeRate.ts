import { useState } from 'react';
import { ExchangeRate } from '../types';

/** The newest stored rate to NPR on or before the date, or nothing when none is stored. The server sends the newest first. */
export function storedRate(rates: ExchangeRate[], currency: string, date: string): string {
    if (currency === 'NPR') return '1';
    const stored = rates.find(
        (r) => r.from_currency === currency && r.to_currency === 'NPR' && r.effective_date <= date
    );
    return stored ? String(Number(stored.rate)) : '';
}

/** The rate for the server. Nothing when the field is empty: the server then looks for a stored rate itself, or refuses. */
export function rateToSend(rate: string): number | null {
    return rate === '' ? null : Number(rate);
}

/**
 * The value of a rate field and its setter. A typed rate belongs to the currency it was typed for.
 * Set it to null when another document begins, so that the stored rate counts again.
 */
export function useExchangeRate(
    rates: ExchangeRate[],
    currency: string,
    date: string
): [string, (rate: string | null) => void] {
    const [typed, setTyped] = useState<{ currency: string; rate: string } | null>(null);

    return [
        typed?.currency === currency ? typed.rate : storedRate(rates, currency, date),
        (rate) => setTyped(rate === null ? null : { currency, rate }),
    ];
}
