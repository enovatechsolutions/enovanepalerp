export interface NewStmtLine {
    transaction_date: string;
    reference_no: string;
    description: string;
    debit_amount: string;
    credit_amount: string;
    running_balance: string;
}

/** A number, or nothing. Commas may group it, as in 1,00,000 or 100,000. Zeros may not lead it: "00" is what a split 1,00,000 leaves behind. */
const AMOUNT = /^-?(0|[1-9]\d*|[1-9]\d{0,2}(,\d{2,3})*,\d{3})?(\.\d+)?$/;

function amount(cell: string, column: string, row: number, value = cell): string {
    if (!AMOUNT.test(value)) {
        throw new Error(
            `Row ${row}: cannot read the ${column} "${cell}". Write an amount as 100000.00 or, in quotes, as "1,00,000.00". Delete the row if it is not a transaction.`
        );
    }
    return value === '-' ? '' : value.replaceAll(',', '');
}

/** Behind a balance, a bank writes Cr for money in the account and Dr for an overdrawn account. */
function balance(cell: string, row: number): string {
    const [, value, side] = /^(.*\d)\s*([cd])r\.?$/i.exec(cell) ?? [cell, cell, ''];
    return amount(cell, 'balance', row, side.toLowerCase() === 'd' ? `-${value}` : value);
}

/** The comma or line end before a cell, then the cell. In quotes, a comma and a line break belong to the text, and two quotes stand for one. */
const CELL = /([,\n])(?:[^\S\n]*"((?:[^"]|"")*)"[^\S\n]*(?=[,\n]|$)|([^,\n]*))/g;

/** A cell that begins with a quote and never ends it. */
const OPEN_QUOTE = /^\s*"(?:[^"]|"")*$/;

/** A line that begins with a date and a comma. Inside quotes, it is the next row, and the quote before it has no end. */
const NEXT_ROW = /\n\s*\d{1,4}[-/.]\w{1,3}[-/.]\d{2,4}\b[^,\n]*,/;

function csvRows(text: string, firstRow = 1): string[][] {
    const rows: string[][] = [];
    for (const [, before, quoted = '', plain = ''] of `\n${text}`.matchAll(CELL)) {
        if (before === '\n') rows.push([]);
        if (OPEN_QUOTE.test(plain) || NEXT_ROW.test(quoted)) {
            throw new Error(`Row ${firstRow + rows.length - 1}: a quote is not closed, or has text behind it. Close the quote or delete it.`);
        }
        rows[rows.length - 1].push((plain || quoted.replaceAll('""', '"')).replace(/\s+/g, ' ').trim());
    }
    return rows;
}

/** Reads date, description, reference, debit, credit and balance, in this order. Throws an error for the user when a row is not clear. */
export function readBankStatementCsv(text: string, today: string): NewStmtLine[] {
    const [header, ...rows] = csvRows(text)
        .map((cells, index) => ({
            // A spreadsheet that did not split the columns saves each row as one text in quotes.
            cells: cells.length === 1 ? csvRows(cells[0], index + 1)[0] : cells,
            number: index + 1,
        }))
        .filter((row) => row.cells.some(Boolean));

    if (!header || header.cells.length < 5 || rows.length === 0) {
        throw new Error('CSV must have a header row and at least 1 transaction row (date,description,reference,debit,credit,balance). Delete any rows above the header.');
    }

    const lines: NewStmtLine[] = [];
    for (const { cells, number } of rows) {
        if (cells.length > header.cells.length) {
            throw new Error(
                `Row ${number} has ${cells.length} values, but the header has ${header.cells.length} columns. Put a value with a comma in quotes, for example "1,00,000.00", and remove a spare comma at the end of the row.`
            );
        }
        const stopsAfterItsDebit = /^\d/.test(cells[0]) && Boolean(cells[3]);
        const isNoteOrTotal = cells.length < 5 && !stopsAfterItsDebit;
        if (isNoteOrTotal) continue;

        lines.push({
            transaction_date: cells[0] || today,
            description: cells[1] || `Statement Line ${lines.length + 1}`,
            reference_no: cells[2],
            debit_amount: amount(cells[3], 'debit', number) || '0',
            credit_amount: amount(cells[4] ?? '', 'credit', number) || '0',
            running_balance: balance(cells[5] ?? '', number),
        });
    }
    if (lines.length === 0) throw new Error('No valid transaction rows parsed from CSV.');

    return lines;
}
