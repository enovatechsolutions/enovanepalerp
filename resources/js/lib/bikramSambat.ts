export const BS_MONTH_DAYS: Record<number, number[]> = {
    2075: [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
    2076: [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
    2077: [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31],
    2078: [31, 31, 31, 32, 31, 31, 30, 29, 30, 29, 30, 30],
    2079: [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
    2080: [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
    2081: [31, 31, 32, 32, 31, 30, 30, 30, 29, 30, 30, 30],
    2082: [30, 32, 31, 32, 31, 30, 30, 30, 29, 30, 30, 30],
    2083: [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30],
    2084: [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30],
    2085: [31, 32, 31, 32, 30, 31, 30, 30, 29, 30, 30, 30],
    2086: [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
    2087: [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
    2088: [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31],
    2089: [31, 31, 31, 32, 31, 31, 30, 29, 30, 29, 30, 30],
    2090: [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
};

export const BS_YEARS = Object.keys(BS_MONTH_DAYS).map(Number).sort((a, b) => a - b);

export const BS_MONTH_NAMES = [
    'Baishakh',
    'Jestha',
    'Ashadh',
    'Shrawan',
    'Bhadra',
    'Ashwin',
    'Kartik',
    'Mangsir',
    'Poush',
    'Magh',
    'Falgun',
    'Chaitra',
] as const;

const ANCHOR_BS_YEAR = 2080;
const ANCHOR_UTC_MS = Date.UTC(2023, 3, 14); // 2023-04-14 === 2080-01-01 BS
const MS_PER_DAY = 86400000;

export interface BsDateInfo {
    year: number;
    month: number;
    day: number;
    month_name: string;
    formatted: string;
    label: string;
}

export function daysInBsMonth(year: number, month: number): number | null {
    const months = BS_MONTH_DAYS[year];
    if (!months || month < 1 || month > 12) return null;
    return months[month - 1];
}

export function daysInBsYear(year: number): number | null {
    const months = BS_MONTH_DAYS[year];
    if (!months) return null;
    return months.reduce((sum, d) => sum + d, 0);
}

export function formatBsDate(year: number, month: number, day: number): string {
    return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

export function parseBsDate(bsDate: string): { year: number; month: number; day: number } | null {
    const trimmed = bsDate.trim();
    const match = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(trimmed);
    if (!match) return null;

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    const maxDay = daysInBsMonth(year, month);
    if (maxDay === null || day < 1 || day > maxDay) return null;

    return { year, month, day };
}

export function adToBs(adDate: string): BsDateInfo | null {
    const parts = adDate.slice(0, 10).split('-').map(Number);
    if (parts.length !== 3 || parts.some(Number.isNaN)) return null;

    const targetMs = Date.UTC(parts[0], parts[1] - 1, parts[2]);
    const check = new Date(targetMs);
    if (
        check.getUTCFullYear() !== parts[0] ||
        check.getUTCMonth() !== parts[1] - 1 ||
        check.getUTCDate() !== parts[2]
    ) {
        return null;
    }

    let remaining = Math.round((targetMs - ANCHOR_UTC_MS) / MS_PER_DAY);

    let year = ANCHOR_BS_YEAR;
    let month = 1;
    let day = 1;

    if (remaining >= 0) {
        while (remaining > 0) {
            const months = BS_MONTH_DAYS[year];
            if (!months) return null;
            const daysInMonth = months[month - 1];
            if (remaining >= daysInMonth) {
                remaining -= daysInMonth;
                month += 1;
                if (month > 12) {
                    month = 1;
                    year += 1;
                }
            } else {
                day += remaining;
                remaining = 0;
            }
        }
    } else {
        let back = Math.abs(remaining);
        while (back > 0) {
            if (day > 1) {
                const step = Math.min(back, day - 1);
                day -= step;
                back -= step;
                continue;
            }
            month -= 1;
            if (month < 1) {
                year -= 1;
                month = 12;
            }
            const months = BS_MONTH_DAYS[year];
            if (!months) return null;
            const prevDays = months[month - 1];
            if (back >= prevDays) {
                back -= prevDays;
                day = 1;
            } else {
                day = prevDays - back + 1;
                back = 0;
            }
        }
    }

    if (!BS_MONTH_DAYS[year]) return null;

    return {
        year,
        month,
        day,
        month_name: BS_MONTH_NAMES[month - 1],
        formatted: formatBsDate(year, month, day),
        label: `${BS_MONTH_NAMES[month - 1]} ${day}, ${year} BS`,
    };
}

export function bsToAd(year: number, month: number, day: number): string | null {
    const maxDay = daysInBsMonth(year, month);
    if (maxDay === null || day < 1 || day > maxDay) return null;

    let offsetDays = 0;
    if (year >= ANCHOR_BS_YEAR) {
        for (let y = ANCHOR_BS_YEAR; y < year; y += 1) {
            const yearDays = daysInBsYear(y);
            if (yearDays === null) return null;
            offsetDays += yearDays;
        }
        for (let m = 1; m < month; m += 1) {
            const mDays = daysInBsMonth(year, m);
            if (mDays === null) return null;
            offsetDays += mDays;
        }
        offsetDays += day - 1;
    } else {
        for (let y = ANCHOR_BS_YEAR - 1; y > year; y -= 1) {
            const yearDays = daysInBsYear(y);
            if (yearDays === null) return null;
            offsetDays -= yearDays;
        }
        for (let m = 12; m > month; m -= 1) {
            const mDays = daysInBsMonth(year, m);
            if (mDays === null) return null;
            offsetDays -= mDays;
        }
        offsetDays -= maxDay - day + 1;
    }

    const d = new Date(ANCHOR_UTC_MS + offsetDays * MS_PER_DAY);
    const yyyy = d.getUTCFullYear();
    const mm = String(d.getUTCMonth() + 1).padStart(2, '0');
    const dd = String(d.getUTCDate()).padStart(2, '0');
    return `${yyyy}-${mm}-${dd}`;
}

export function bsMonthCalendar(
    year: number,
    month: number
): { firstWeekday: number; daysInMonth: number; startAdDate: string } | null {
    const days = daysInBsMonth(year, month);
    const startAdDate = bsToAd(year, month, 1);
    if (days === null || !startAdDate) return null;

    const [y, m, d] = startAdDate.split('-').map(Number);
    const firstWeekday = new Date(Date.UTC(y, m - 1, d)).getUTCDay();
    return { firstWeekday, daysInMonth: days, startAdDate };
}
