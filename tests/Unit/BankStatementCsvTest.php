<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the reader that the Bank Reconciliation page uses, resources/js/lib/bankStatementCsv.ts, in Node.js.
 */
class BankStatementCsvTest extends TestCase
{
    private const HEADER = 'Date,Description,Reference,Debit,Credit,Balance';

    private string $node;

    protected function setUp(): void
    {
        $this->node = (string) (new ExecutableFinder)->find('node');
        $version = $this->node === '' ? '0' : ltrim((new Process([$this->node, '--version']))->mustRun()->getOutput(), 'v');

        if (version_compare(trim($version), '22.18.0', '<')) {
            $this->markTestSkipped('The CSV reader is TypeScript. Node.js runs it from version 22.18.');
        }
    }

    public function test_a_comma_in_quotes_splits_neither_an_amount_nor_a_description(): void
    {
        $this->assertSame([
            $this->line('2026-12-01', 'Payment received, Example Traders', 'FT-101', '0', '250000.50', '350000.50'),
            $this->line('2026-12-02', 'Rent, December', 'CHQ-77', '100000.00', '0', '250000.50'),
        ], $this->linesOf(
            "2026-12-01,\"Payment received, Example Traders\",FT-101,,\"2,50,000.50\",\"3,50,000.50\"\r",
            '2026-12-02,"Rent, December",CHQ-77,"1,00,000.00",-,"2,50,000.50"',
        ));
    }

    public function test_quotes_and_line_breaks_inside_quotes_belong_to_the_description(): void
    {
        $this->assertSame([
            $this->line('2026-12-01', 'Cheque "A/C payee" returned', '6" pipe', '500', '0', '-1500.25'),
            $this->line('2026-12-02', 'Interest', '', '0.00', '.75', ''),
            $this->line('2026-12-03', '"ABC" Traders', '', '0', '20', ''),
        ], $this->linesOf(
            "2026-12-01,\"Cheque \"\"A/C payee\"\"\r\nreturned\",6\" pipe,500,,-1500.25\r",
            '2026-12-02, "Interest", "", 0.00, .75,',
            '2026-12-03,"ABC" Traders,,,20,',
        ));
    }

    public function test_a_row_that_was_saved_as_one_text_in_quotes_is_read_like_any_other(): void
    {
        $lines = [
            $this->line('2026-12-01', 'Deposit', 'R1', '0', '40.00', '40.00'),
            $this->line('2026-12-02', 'Rent, December', 'R2', '100000.00', '0', '-99960.00'),
        ];
        $rows = ['"2026-12-01,Deposit,R1,,40.00,40.00"', '"2026-12-02,""Rent, December"",R2,""1,00,000.00"",,-99960.00"'];

        $this->assertSame($lines, $this->linesOf(...$rows));
        $this->assertSame(['lines' => $lines], $this->read(implode("\n", ['"'.self::HEADER.'"', ...$rows])));
    }

    public function test_cr_and_dr_behind_a_balance_tell_whether_the_account_is_overdrawn(): void
    {
        $this->assertSame([
            $this->line('2026-12-01', 'Deposit', 'R1', '0', '98000.00', '98000.00'),
            $this->line('2026-12-02', 'Cheque', 'R2', '100000.00', '0', '-2000.00'),
        ], $this->linesOf(
            '2026-12-01,Deposit,R1,,98000.00,"98,000.00 Cr"',
            '2026-12-02,Cheque,R2,100000.00,,2000.00DR.',
        ));
    }

    public function test_a_line_without_date_or_description_gets_today_and_its_number(): void
    {
        $this->assertSame([
            $this->line('2026-12-31', 'Statement Line 1', '', '100', '0', ''),
        ], $this->linesOf(',,,100,,'));
    }

    public function test_a_row_that_stops_after_its_amount_is_kept_and_rows_around_the_transactions_are_not(): void
    {
        $this->assertSame([
            $this->line('2026-12-01', 'Bank fee', 'R1', '100.00', '0', ''),
            $this->line('2026-12-03', 'Deposit', 'R2', '0', '40.00', ''),
        ], $this->linesOf(
            '2026-12-01,Bank fee,R1,100.00',
            '',
            ',,,,,',
            '2026-12-03,Deposit,R2,,40.00',
            ',Total,,100.00',
            'Computer generated statement, no signature needed',
            'For questions call 01-4123456, write to us, visit us, or use the app',
        ));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unreadableRows(): array
    {
        return [
            'an amount with commas but no quotes' => [
                '2026-12-02,Rent,CHQ-77,1,00,000.00,,250000.50',
                'Row 3 has 8 values, but the header has 6 columns.',
            ],
            'the same amount at the end of a row' => ['2026-12-02,Rent,CHQ-77,1,00,000.00', 'Row 3: cannot read the credit "00".'],
            'a comma before the decimals' => ['2026-12-02,Rent,CHQ-77,"1,50",,', 'Row 3: cannot read the debit "1,50".'],
            'a word behind the amount' => ['2026-12-02,Rent,CHQ-77,100.00 Dr,,', 'Row 3: cannot read the debit "100.00 Dr".'],
            'a word instead of the balance' => ['2026-12-02,Rent,CHQ-77,100,,nil', 'Row 3: cannot read the balance "nil".'],
            'a comma too many, as an amount without quotes also leaves one' => [
                '2026-12-02,Deposit,R2,,1,500,',
                'Row 3 has 7 values, but the header has 6 columns.',
            ],
            'a minus sign and Dr' => ['2026-12-02,Rent,CHQ-77,100,,-500.00 Dr', 'Row 3: cannot read the balance "-500.00 Dr".'],
            'an amount below an empty row' => ["\n2026-12-02,Rent,CHQ-77,1OO.00,,", 'Row 4: cannot read the debit "1OO.00".'],
            'a quote that is not closed' => ['2026-12-02,"Rent,CHQ-77,100,,', 'Row 3: a quote is not closed'],
            'a quote that is not closed in a row saved as one text' => ['"2026-12-02,""Rent,CHQ-77,100,,"', 'Row 3: a quote is not closed'],
            'two rows with a quote that is not closed' => [
                "2026-12-02,\"Rent,CHQ-77,100,,\n2026-12-03,\"Deposit,R2,,40.00,",
                'Row 3: a quote is not closed',
            ],
            'a quote that seems to close in the next row' => [
                "2026-12-02,\"Rent,CHQ-77,100,,\n2026-12-03,Pipe 6\",R2,,40.00,",
                'Row 3: a quote is not closed',
            ],
        ];
    }

    #[DataProvider('unreadableRows')]
    public function test_a_row_that_cannot_be_read_for_certain_is_refused(string $row, string $message): void
    {
        $result = $this->read(implode("\n", [self::HEADER, '2026-12-01,Deposit,R1,,100.00,100.00', $row]));

        $this->assertArrayNotHasKey('lines', $result);
        $this->assertStringStartsWith($message, $result['error']);
    }

    public function test_a_file_without_the_expected_columns_or_without_transactions_is_refused(): void
    {
        $needsHeader = 'CSV must have a header row and at least 1 transaction row (date,description,reference,debit,credit,balance). Delete any rows above the header.';

        $this->assertSame(['error' => $needsHeader], $this->read(''));
        $this->assertSame(['error' => $needsHeader], $this->read(self::HEADER."\n"));
        $this->assertSame(['error' => $needsHeader], $this->read("Date;Description;Debit;Credit\n2026-12-01;Fee;100;"));
        $this->assertSame(['error' => $needsHeader], $this->read("Date,Description,Debit,Credit\n2026-12-01,Deposit,,40"));
        $this->assertSame(['error' => $needsHeader], $this->read("Example Bank Ltd\n".self::HEADER."\n2026-12-01,Deposit,R1,,40,40"));
        $this->assertSame(
            ['error' => 'No valid transaction rows parsed from CSV.'],
            $this->read(self::HEADER."\nEnd of statement")
        );
    }

    /**
     * @return array<string, string>
     */
    private function line(string $date, string $description, string $reference, string $debit, string $credit, string $balance): array
    {
        return [
            'transaction_date' => $date,
            'description' => $description,
            'reference_no' => $reference,
            'debit_amount' => $debit,
            'credit_amount' => $credit,
            'running_balance' => $balance,
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function linesOf(string ...$rows): array
    {
        $result = $this->read(implode("\n", [self::HEADER, ...$rows]));

        $this->assertArrayHasKey('lines', $result, $result['error'] ?? '');

        return $result['lines'];
    }

    /**
     * @return array{lines?: list<array<string, string>>, error?: string}
     */
    private function read(string $csv): array
    {
        $script = <<<'JS'
            import { readFileSync } from 'node:fs';
            import { readBankStatementCsv } from './resources/js/lib/bankStatementCsv.ts';

            let result;
            try {
                result = { lines: readBankStatementCsv(readFileSync(0, 'utf8'), '2026-12-31') };
            } catch (error) {
                result = { error: error.message };
            }
            process.stdout.write(JSON.stringify(result));
            JS;

        $process = new Process([$this->node, '--input-type=module', '--eval', $script], dirname(__DIR__, 2), null, $csv);

        return json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
