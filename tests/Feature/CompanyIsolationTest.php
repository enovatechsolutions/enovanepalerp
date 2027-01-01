<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Client;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\CompanyContext;
use App\Support\Database\CentralTables;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CompanyIsolationTest extends TestCase
{
    use RefreshDatabase;

    private CompanyContext $context;

    private Client $own;

    private Client $foreign;

    private Account $ownAccount;

    private Account $foreignAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = $this->app->make(CompanyContext::class);

        foreach ([[$this->firstCompany, 'own'], [$this->secondCompany, 'foreign']] as [$company, $side]) {
            $this->inCompany($company, function () use ($side): void {
                $this->{"{$side}Account"} = $this->account('1200', "{$side} receivables");
                $this->{$side} = Client::create([
                    'code' => 'CL-0001',
                    'name' => "{$side} client",
                    'ar_account_id' => $this->{"{$side}Account"}->id,
                ]);
            });
        }
    }

    public function test_every_kind_of_read_finds_only_the_records_of_the_selected_company(): void
    {
        $own = [$this->own->id];

        $this->assertSame($own, Client::pluck('id')->all());
        $this->assertSame($own, DB::table('clients')->pluck('id')->all());
        $this->assertSame($own, DB::table('clients as c')->pluck('c.id')->all());
        $this->assertSame(1, Client::count());
        $this->assertSame($this->own->id, (int) Client::max('id'));
        $this->assertNull(Client::find($this->foreign->id));
        $this->assertFalse(Client::whereKey($this->foreign->id)->exists());
        $this->assertSame($own, Client::where('code', 'nothing')->orWhere('code', 'CL-0001')->pluck('id')->all());
        $this->assertSame($own, Client::where(fn ($query) => $query->where('id', '>', 0)->orWhere('id', $this->foreign->id))->pluck('id')->all());
        $this->assertSame([], Client::whereNot(fn ($query) => $query->where('name', 'own client'))->pluck('id')->all());
        $this->assertSame($own, Client::select('id')->where('id', $this->own->id)->union(Client::select('id')->where('id', $this->foreign->id))->get()->pluck('id')->all());
        $this->assertSame([], DB::query()->fromSub(Client::where('name', 'foreign client'), 'found')->pluck('id')->all());
        $this->assertSame([], Client::whereIn('id', DB::table('clients')->select('id')->where('name', 'foreign client'))->pluck('id')->all());

        $this->inCompany($this->secondCompany, fn () => $this->assertSame([$this->foreign->id], Client::pluck('id')->all()));
        $this->assertSame($own, Client::pluck('id')->all());
    }

    public function test_joins_and_relations_do_not_reach_another_company(): void
    {
        // Such a link cannot be stored. It is forced here to show that reading does not depend on that.
        Schema::withoutForeignKeyConstraints(fn () => $this->own->update(['ar_account_id' => $this->foreignAccount->id]));

        $joined = fn (string $method) => Client::query()
            ->{$method}('accounts', 'accounts.id', '=', 'clients.ar_account_id')
            ->get(['clients.id', 'accounts.name as account_name']);

        $this->assertCount(0, $joined('join'));
        $this->assertSame([null], $joined('leftJoin')->pluck('account_name')->all());
        $this->assertFalse(Client::whereHas('arAccount')->exists());
        $this->assertNull(Client::with('arAccount')->first()->arAccount);
        $this->assertNull($this->own->fresh()->arAccount);
    }

    public function test_validation_rules_look_only_into_the_selected_company(): void
    {
        $passes = fn (int $id, string $code): bool => Validator::make(
            ['account_id' => $id, 'code' => $code],
            ['account_id' => 'exists:accounts,id', 'code' => 'unique:accounts,code'],
        )->passes();

        $this->inCompany($this->secondCompany, fn () => $this->account('7777', 'Only in the second'));

        $this->assertTrue($passes($this->ownAccount->id, '7777'));
        $this->assertFalse($passes($this->foreignAccount->id, '7777'));
        $this->assertFalse($passes($this->ownAccount->id, '1200'));
    }

    public function test_writes_reach_only_the_selected_company(): void
    {
        $this->assertSame(0, Client::whereKey($this->foreign->id)->update(['name' => 'changed']));
        $this->assertSame(0, Client::whereKey($this->foreign->id)->delete());
        $this->assertSame(1, Client::query()->update(['notes' => 'mine']));
        $this->foreign->name = 'changed through a loaded model';
        $this->foreign->save();
        $this->foreign->delete();

        $this->inCompany($this->secondCompany, function (): void {
            $this->assertSame(['foreign client'], Client::whereNull('notes')->pluck('name')->all());
        });
    }

    public function test_roles_of_a_person_count_only_in_their_own_company(): void
    {
        $person = $this->createMember($this->firstCompany, 'admin');
        $this->joinCompany($person, $this->secondCompany);
        $viewer = $this->inCompany($this->secondCompany, fn () => Role::create(['slug' => 'viewer', 'name' => 'Viewer']));
        $this->inCompany($this->secondCompany, fn () => $person->roles()->attach($viewer));

        $this->actingAs($person);
        $this->assertSame(['admin'], $person->load('roles')->roles->pluck('slug')->all());
        $this->assertSame(['viewer'], $this->inCompany($this->secondCompany, fn () => $person->loadMissing('roles')->roles->pluck('slug')->all()));
        $this->assertSame(['admin'], $person->loadMissing('roles')->roles->pluck('slug')->all());
        $this->assertFalse($this->inCompany($this->secondCompany, fn () => $person->hasRole('admin')));
    }

    public function test_permissions_read_in_one_company_do_not_count_in_another(): void
    {
        $person = $this->createMember($this->firstCompany, 'bookkeeper');
        $this->joinCompany($person, $this->secondCompany);
        $person->roles()->first()->permissions()->attach(Permission::firstOrCreate(['slug' => 'payroll.view'], ['name' => 'View payroll', 'module' => 'payroll']));

        $this->assertTrue($person->hasPermission('payroll.view'));
        $this->assertFalse($this->inCompany($this->secondCompany, fn () => $person->hasPermission('payroll.view')));
    }

    /**
     * A forgotten selection must stop the request. An empty answer would print a VAT return of zero.
     */
    public function test_nothing_can_be_read_or_written_without_a_selected_company(): void
    {
        $this->context->forget();

        foreach ([
            'read' => fn () => Client::first(),
            'count' => fn () => DB::table('clients')->count(),
            'insert' => fn () => DB::table('clients')->insert(['code' => 'X', 'name' => 'X']),
            'update' => fn () => DB::table('clients')->update(['name' => 'X']),
            'delete' => fn () => DB::table('clients')->delete(),
            'join' => fn () => User::query()->join('role_user', 'role_user.user_id', '=', 'users.id')->get(),
        ] as $case => $query) {
            $this->assertSame('No company is selected.', $this->failureOf($query, LogicException::class), $case);
        }

        $this->assertSame(2, Company::count());
    }

    /**
     * @param  list<mixed>  $bindings
     */
    #[DataProvider('handWrittenStatements')]
    public function test_hand_written_sql_must_name_the_selected_company(string $sql, array $bindings = []): void
    {
        $sql = str_replace([':own', ':other'], [(string) $this->firstCompany->id, (string) $this->secondCompany->id], $sql);

        $this->assertStringContainsString('company', $this->failureOf(fn () => DB::statement($sql, $bindings), LogicException::class));
    }

    /**
     * @return array<string, array{0: string, 1?: list<mixed>}>
     */
    public static function handWrittenStatements(): array
    {
        return [
            'no filter' => ['select * from clients'],
            'capitals and line breaks' => ["SELECT *\nFROM\n\tclients"],
            'quoted' => ['select * from `clients` where `id` = ?', [1]],
            'with a comment' => ['select * from /* x */ clients'],
            'with the filter in a comment' => ['select * from `clients` /* `clients`.`company_id` = :own */'],
            'with the filter in a text' => ["select * from `clients` where name <> '`clients`.`company_id` = :own'"],
            'another company' => ['select * from `clients` where `clients`.`company_id` = :other'],
            'a company whose number starts the same' => ['select * from `clients` where `clients`.`company_id` = :own0'],
            'second table of a list' => ['select * from `users`, `clients`'],
            'second table after an index hint' => ['select `clients`.`name` from `users` use index for order by (`primary`), `clients`'],
            'joined table' => ['select * from `users` join `clients` on `clients`.`id` = `users`.`id`'],
            'subquery on the same table' => ['select * from `clients` where `clients`.`company_id` = :own and id in (select id from `clients`)'],
            'update' => ["update clients set name = 'x'"],
            'delete' => ['delete from clients'],
            'insert' => ["insert into clients (code, name) values ('x', 'x')"],
            'insert for another company' => ["insert into `clients` (`company_id`, code, name) values (:other, 'x', 'x')"],
            'replace' => ["replace into clients (code, name) values ('x', 'x')"],
            'truncate' => ['truncate table clients'],
            'copy' => ['insert into `users` (name) select name from clients'],
            'filter before an or' => ["select * from `clients` where `clients`.`company_id` = :own and city = 'x' or city = 'y'"],
            'filter inside an or in brackets' => ['select * from `clients` where (`clients`.`company_id` = :own or 1 = 1)'],
            'update with an or' => ["update `clients` set name = 'x' where `clients`.`company_id` = :own or 1 = 1"],
            'filter turned around' => ['select * from `clients` where not (`clients`.`company_id` = :own)'],
            'filter in the list of columns' => ['select `clients`.`company_id` = :own from `clients`'],
            'filter of the other table in a left join' => ['select * from `users` left join `clients` on `clients`.`id` = `users`.`id` where `users`.`id` = 1'],
            'right join' => ['select * from `users` right join `clients` on `clients`.`id` = `users`.`id` and `clients`.`company_id` = :own'],
            'after another statement' => ['set foreign_key_checks = 0; delete from clients'],
            'copied into a new table' => ['create table stolen as select * from clients'],
            'read into a variable' => ['set @names = (select group_concat(name) from clients)'],
            'moved without quotes' => ['update `clients` set company_id = :other where `clients`.`company_id` = :own'],
            'read while writing a shared table' => ['insert into `company_user` (`company_id`, `user_id`, `designation`) values (:own, 1, (select name from clients limit 1))'],
            'replace a record of another company' => ["replace into `clients` (`company_id`, `id`, `code`, `name`) values (:own, 1, 'x', 'x')"],
            'function named like a join' => ["select code from `clients` where `clients`.`company_id` = :own and left(code, 1) = 'x' or 1 = 1"],
            'function named like a join, in a join' => ["select * from `users` join `clients` on `clients`.`company_id` = :own and left(code, 1) = 'x' or 1 = 1"],
            'function named like a join, in an update' => ["update `clients` set name = 'x' where `clients`.`company_id` = :own and left(code, 1) = 'x' or 1 = 1"],
            'filter of a table inside the joined brackets' => ['select * from `clients` left join (select id from `clients` where `clients`.`company_id` = :own) as `mine` on `clients`.`company_id` = :own'],
            'filter of a shared table with the same name' => ['select * from `clients` where exists (select 1 from `company_user` as `clients` where `clients`.`company_id` = :own) or 1 = 1'],
            'both filters in the first query of a union' => ['select name from `clients` where `clients`.`company_id` = :own and `clients`.`company_id` = :own union select name from `clients`'],
            'filter only in a subquery' => ['select * from `clients` where not exists (select 1 from `accounts` where `accounts`.`company_id` = :own and `clients`.`company_id` = :own)'],
            'table statement' => ['select 1 from users union table clients'],
            'executable comment' => ['select name from users /*! union select name from clients */'],
            'executable comment of MariaDB' => ['select name from users /*M! union select name from clients */'],
        ];
    }

    public function test_a_query_with_a_hand_written_part_is_stopped_when_that_part_forgets_the_company(): void
    {
        $this->failureOf(fn () => Client::whereRaw('exists (select 1 from accounts where name = ?)', ['foreign receivables'])->get(), LogicException::class);
        $this->failureOf(fn () => DB::table(DB::raw('clients'))->get(), LogicException::class);
        $this->failureOf(fn () => Client::selectRaw('(select count(*) from accounts) as total')->get(), LogicException::class);

        $this->failureOf(fn () => Client::selectRaw("(select count(*) from accounts where `accounts`.`company_id` = {$this->firstCompany->id} and left(code, 1) = 'x' or 1 = 1) as total")->get(), LogicException::class);
        $this->failureOf(fn () => Client::whereRaw('1 = 1) or (1 = 1')->get(), LogicException::class);

        $this->assertSame($this->own->id, Client::whereRaw('name like ?', ['own%'])->value('id'));
        $this->assertSame($this->own->id, Client::whereRaw('name = ? or name = ?', ['own client', 'foreign client'])->value('id'));
    }

    /**
     * The condition of a right join leaves out nothing, so the database would return every company.
     */
    public function test_a_right_join_is_refused(): void
    {
        $join = fn () => DB::table('users')->rightJoin('clients', 'clients.id', '=', 'users.id');

        $this->assertStringContainsString('right join', $this->failureOf(fn () => $join()->get(), LogicException::class));
        $this->assertStringContainsString('right join', $this->failureOf(fn () => $join()->update(['clients.name' => 'x']), LogicException::class));
    }

    public function test_correct_statements_are_not_refused(): void
    {
        $id = $this->firstCompany->id;

        $this->assertCount(1, DB::select("select * from `clients` where `clients`.`company_id` = {$id} and (name = 'own client' or name = 'x') order by id"));
        $this->assertCount(1, DB::select("select * from `clients` as `c` left join `accounts` on `accounts`.`company_id` = {$id} and `accounts`.`id` = `c`.`ar_account_id` where `c`.`company_id` = {$id}"));
        $this->assertCount(1, DB::select("select * from `clients` where left(name, 3) = 'own' and `clients`.`company_id` = {$id} and exists (select 1 from `companies`) order by left(name, 3)"));
        $this->assertCount(1, DB::table('clients')->leftJoin('accounts', fn (JoinClause $join) => $join
            ->join('accounts as parents', 'parents.id', '=', 'accounts.parent_id')
            ->on('accounts.id', '=', 'clients.ar_account_id'))->get(['clients.name', 'parents.code']));
        $this->assertSame(0, DB::table('clients')->whereIn('id', range(1_000_000, 1_060_000))->count());
        $this->assertSame(0, Client::whereIntegerInRaw('id', range(1_000_000, 1_060_000))->count());
        $this->assertLessThan(128, memory_get_peak_usage(true) / 1024 / 1024 - 60, 'A long list must not need more memory than a shared host allows.');
    }

    public function test_every_link_to_another_record_is_protected_by_the_database(): void
    {
        $unprotected = [];

        foreach (array_diff(array_column(Schema::getTables(DB::getDatabaseName()), 'name'), CentralTables::NAMES) as $table) {
            $linked = array_merge(...array_column(Schema::getForeignKeys($table), 'columns'));

            foreach (Schema::getColumnListing($table) as $column) {
                if (str_ends_with($column, '_id') && ! in_array($column, $linked, true)) {
                    $unprotected[] = "{$table}.{$column}";
                }
            }
        }

        // These name a record of several possible kinds, which a foreign key cannot express. The app reads them only through filtered queries.
        $this->assertEqualsCanonicalizing([
            'attachments.attachable_id', 'audit_logs.auditable_id', 'journal_entries.source_id',
            'payment_allocations.allocatable_id', 'tds_entries.party_id', 'tds_entries.source_id',
        ], $unprotected);
    }

    public function test_a_company_selected_by_one_job_is_not_selected_in_the_next(): void
    {
        $this->context->use($this->secondCompany);

        $this->app->forgetScopedInstances();

        $this->failureOf(fn () => Client::first(), LogicException::class);
    }

    public function test_a_record_cannot_be_created_for_or_moved_to_another_company(): void
    {
        $row = ['code' => 'CL-9', 'name' => 'x'];

        foreach ([
            'insert' => fn () => DB::table('clients')->insert([...$row, 'company_id' => $this->secondCompany->id]),
            'model' => fn () => Client::forceCreate([...$row, 'company_id' => $this->secondCompany->id]),
            'update' => fn () => DB::table('clients')->update(['company_id' => $this->secondCompany->id]),
            'qualified update' => fn () => DB::table('clients')->update(['clients.company_id' => $this->secondCompany->id]),
            'upsert' => fn () => DB::table('clients')->upsert([...$row, 'id' => $this->foreign->id], ['id'], ['name']),
            'insert from a query' => fn () => DB::table('clients')->insertUsing(['code', 'name'], DB::table('users')->select('email', 'name')),
            'truncate' => fn () => DB::table('clients')->truncate(),
        ] as $case => $query) {
            $this->assertNotSame('', $this->failureOf($query, LogicException::class), $case);
        }

        DB::table('clients')->insert([[...$row, 'code' => 'CL-10'], [...$row, 'code' => 'CL-11']]);
        $this->assertSame(3, Client::count());
        $this->assertSame(1, $this->inCompany($this->secondCompany, fn () => Client::count()));
    }

    public function test_the_database_itself_refuses_links_between_companies(): void
    {
        $link = fn (int $client, int $account) => DB::connection()->getPdo()->exec("update clients set ar_account_id = {$account} where id = {$client}");

        $this->assertStringContainsString('foreign key constraint fails', $this->failureOf(fn () => $link($this->own->id, $this->foreignAccount->id), \PDOException::class));
        $this->assertStringContainsString('foreign key constraint fails', $this->failureOf(fn () => $this->own->update(['ar_account_id' => $this->foreignAccount->id]), QueryException::class));
    }

    public function test_companies_can_use_the_same_numbers_but_one_company_cannot_use_a_number_twice(): void
    {
        $this->assertSame('CL-0001', $this->own->code);
        $this->assertSame('CL-0001', $this->foreign->code);

        $this->failureOf(fn () => Client::create(['code' => 'CL-0001', 'name' => 'again']), QueryException::class);
    }

    public function test_the_company_number_stays_out_of_models_and_answers(): void
    {
        $this->assertArrayNotHasKey('company_id', Client::first()->toArray());
        $this->assertArrayNotHasKey('company_id', $this->own->fresh()->getAttributes());
        $this->assertObjectNotHasProperty('company_id', DB::table('clients')->first());
        $this->assertSame([$this->firstCompany->id], DB::table('clients')->pluck('company_id')->all());
        $this->assertSame($this->firstCompany->id, DB::table('clients')->value('clients.company_id'));

        $this->joinCompany($this->createMember($this->secondCompany));
        $this->assertSame($this->firstCompany->id, DB::table('company_user as m')->orderByDesc('m.id')->first()->company_id);
    }

    /**
     * Fails when a migration adds a table or key that the database cannot keep inside one company.
     */
    public function test_every_table_keeps_its_records_and_keys_inside_one_company(): void
    {
        $tables = array_diff(array_column(Schema::getTables(DB::getDatabaseName()), 'name'), CentralTables::NAMES);
        $this->assertGreaterThan(50, count($tables));
        $problems = [];

        foreach ($tables as $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'company_id');

            if ($column === null || $column['nullable'] || $column['default'] !== null) {
                $problems[] = "{$table}: needs a required company_id without a default";
            }

            foreach (Schema::getIndexes($table) as $index) {
                if ($index['unique'] && ! $index['primary'] && $index['columns'][0] !== 'company_id') {
                    $problems[] = "{$table}: unique key {$index['name']} must start with company_id";
                }
            }

            $keys = collect(Schema::getForeignKeys($table));

            if (! $keys->contains(fn (array $key): bool => $key['columns'] === ['company_id'] && $key['foreign_table'] === 'companies')) {
                $problems[] = "{$table}: company_id must refer to companies";
            }

            foreach ($keys as $key) {
                if (! in_array($key['foreign_table'], CentralTables::NAMES, true) && $key['columns'][0] !== 'company_id') {
                    $problems[] = "{$table}: foreign key {$key['name']} must include company_id";
                }
            }
        }

        $this->assertSame([], $problems);
    }

    public function test_an_unsupported_database_is_refused(): void
    {
        foreach (['pgsql', 'sqlite', 'sqlsrv'] as $driver) {
            config(["database.connections.other_{$driver}" => ['driver' => $driver, 'database' => ':memory:', 'host' => '127.0.0.1']]);

            $this->assertStringContainsString('MySQL or MariaDB', $this->failureOf(fn () => DB::connection("other_{$driver}"), RuntimeException::class));
        }
    }

    public function test_the_previous_company_comes_back_after_an_error(): void
    {
        $message = $this->failureOf(
            fn () => $this->context->run($this->secondCompany, fn () => throw new RuntimeException('the real error')),
            RuntimeException::class,
        );

        $this->assertSame('the real error', $message);
        $this->assertTrue($this->context->currentOrFail()->is($this->firstCompany));
    }

    private function account(string $code, string $name): Account
    {
        return Account::create(['code' => $code, 'name' => $name, 'type' => 'asset', 'normal_balance' => 'debit']);
    }

    /**
     * @param  class-string<\Throwable>  $expected
     */
    private function failureOf(callable $callback, string $expected): string
    {
        try {
            DB::transaction(fn () => $callback());
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($expected, $exception, $exception->getMessage());

            return $exception->getMessage();
        }

        $this->fail('An error was expected.');
    }
}
