import { SessionCompany } from '../types';

function fileNamePart(text: string): string {
    return text
        .toLowerCase()
        .replace(/[^\p{L}\p{M}\p{N}]+/gu, '-')
        .slice(0, 40)
        .replace(/^-|-$/g, '');
}

/** Tells the files of two companies apart: the PAN, or the name and the end of the company id when there is no PAN. */
export function companyFileTag(company: SessionCompany | null): string {
    if (!company) return '';

    return (
        fileNamePart(company.pan_number ?? '') ||
        [fileNamePart(company.company_name), company.id.slice(-6).toLowerCase()].filter(Boolean).join('-')
    );
}

export function downloadCsv(
    filename: string,
    headers: string[],
    rows: (string | number | boolean | null | undefined)[][]
): void {
    const escape = (val: string | number | boolean | null | undefined): string => {
        if (val === null || val === undefined) return '';
        const str = String(val);
        if (str.includes(',') || str.includes('"') || str.includes('\n')) {
            return `"${str.replaceAll('"', '""')}"`;
        }
        return str;
    };

    const csvContent = [headers.map(escape).join(','), ...rows.map((r) => r.map(escape).join(','))].join('\n');
    const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.click();
    URL.revokeObjectURL(url);
}

export function amountToNprWords(amountStr: string | number): string {
    const num = Number(amountStr);
    if (Number.isNaN(num)) return '';
    const rupees = Math.floor(Math.abs(num));
    const paisa = Math.round((Math.abs(num) - rupees) * 100);

    const ones = [
        '',
        'One',
        'Two',
        'Three',
        'Four',
        'Five',
        'Six',
        'Seven',
        'Eight',
        'Nine',
        'Ten',
        'Eleven',
        'Twelve',
        'Thirteen',
        'Fourteen',
        'Fifteen',
        'Sixteen',
        'Seventeen',
        'Eighteen',
        'Nineteen',
    ];
    const tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    const belowHundred = (n: number): string => {
        if (n < 20) return ones[n];
        return tens[Math.floor(n / 10)] + (n % 10 ? ' ' + ones[n % 10] : '');
    };

    const convert = (n: number): string => {
        if (n === 0) return 'Zero';
        const parts: string[] = [];
        const crore = Math.floor(n / 10000000);
        const lakh = Math.floor((n % 10000000) / 100000);
        const thousand = Math.floor((n % 100000) / 1000);
        const hundred = Math.floor((n % 1000) / 100);
        const rest = n % 100;

        if (crore) parts.push(`${convert(crore)} Crore`);
        if (lakh) parts.push(`${belowHundred(lakh)} Lakh`);
        if (thousand) parts.push(`${belowHundred(thousand)} Thousand`);
        if (hundred) parts.push(`${ones[hundred]} Hundred`);
        if (rest) parts.push(belowHundred(rest));
        return parts.join(' ');
    };

    const base = `Nepalese Rupees ${convert(rupees)}`;
    return paisa > 0 ? `${base} and ${belowHundred(paisa)} Paisa Only` : `${base} Only`;
}
