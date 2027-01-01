<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DatabaseConnectionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Posting and payment services lock a row and then read balances. MySQL's default level would
     * answer those reads from a snapshot taken before the lock was granted.
     */
    public function test_reads_after_a_row_lock_see_the_latest_committed_figures(): void
    {
        $this->requireMySql();

        $this->assertSame('READ-COMMITTED', DB::scalar('select @@session.transaction_isolation'));
    }

    /**
     * Shared hosts run MySQL in their own time zone. One with daylight saving rejects valid Nepali
     * times that fall in its skipped hour.
     */
    public function test_stored_times_do_not_depend_on_the_time_zone_of_the_database_server(): void
    {
        $this->requireMySql();

        $this->assertSame('+00:00', DB::scalar('select @@session.time_zone'));
    }

    #[DataProvider('employeeSearches')]
    public function test_employee_search_ignores_letter_case(string $term, int $matches): void
    {
        $this->seed(DatabaseSeeder::class);
        $accountant = User::where('email', 'accounts@example.test')->firstOrFail();

        $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/employees', [
            'full_name' => 'Sunita Maharjan',
            'gender' => 'female',
            'marital_status' => 'single',
            'pan_number' => '601234567',
            'ssf_registration_status' => 'not_registered',
        ])->assertCreated();

        $this->actingAs($accountant, 'sanctum')
            ->getJson('/api/v1/employees?search='.urlencode($term))
            ->assertOk()
            ->assertJsonCount($matches, 'data');
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function employeeSearches(): array
    {
        return [
            'lower case name' => ['sunita mah', 1],
            'upper case name' => ['MAHARJAN', 1],
            'PAN' => ['6012345', 1],
            'no such employee' => ['zzzz', 0],
        ];
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Applies to MySQL only.');
        }
    }
}
