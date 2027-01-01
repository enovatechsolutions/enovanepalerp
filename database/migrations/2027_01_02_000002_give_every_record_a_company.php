<?php

use App\Support\Database\CentralTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Turns a single-company database into one that holds many. MySQL cannot undo changed tables after
 * an error, so every step checks what is already done and the migration can simply run again.
 */
return new class extends Migration
{
    /** Links to another record that had no foreign key until now. */
    private const LINKS_WITHOUT_KEY = [
        'company_settings' => [
            'ar_account_id' => 'accounts',
            'ap_account_id' => 'accounts',
            'output_vat_account_id' => 'accounts',
            'input_vat_account_id' => 'accounts',
            'reverse_charge_vat_account_id' => 'accounts',
            'tds_payable_account_id' => 'accounts',
            'tds_receivable_account_id' => 'accounts',
            'fx_gain_loss_account_id' => 'accounts',
            'retained_earnings_account_id' => 'accounts',
        ],
        'tds_categories' => ['default_account_id' => 'accounts'],
        'quotations' => ['converted_invoice_id' => 'sales_invoices'],
    ];

    public function up(): void
    {
        $tables = $this->companyTables();
        $keys = $this->keysBetween($tables);
        $newKeys = array_merge_recursive($keys, $this->keysForLinks());
        $companyId = $this->companyOfExistingRecords($tables);

        foreach ($tables as $table) {
            $this->addCompanyColumn($table, $companyId, $newKeys);
        }

        $this->clearLinksToMissingRecords();

        foreach ($newKeys as $table => $foreignKeys) {
            $this->addForeignKeysWithCompany($table, $foreignKeys);
        }

        foreach ($tables as $table) {
            $this->dropKeysWithoutCompany($table, $keys[$table] ?? []);
        }

        if ($companyId !== null) {
            $this->linkSharedBills($companyId);
        }

        $this->moveContactDetailsToMemberships($companyId);
    }

    public function down(): void
    {
        throw new RuntimeException('This step cannot be undone. Restore the backup made before the update.');
    }

    /**
     * @return list<string>
     */
    private function companyTables(): array
    {
        $tables = array_column(Schema::getTables(DB::getDatabaseName()), 'name');

        return array_values(array_filter($tables, fn (string $table): bool => ! CentralTables::includes($table)));
    }

    /**
     * Foreign keys from one company table to another that do not name the company yet.
     *
     * @param  list<string>  $tables
     * @return array<string, list<array{name: string, columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string}>>
     */
    private function keysBetween(array $tables): array
    {
        $keys = [];

        foreach ($tables as $table) {
            $keys[$table] = array_values(array_filter(
                Schema::getForeignKeys($table),
                fn (array $key): bool => in_array($key['foreign_table'], $tables, true) && ! in_array('company_id', $key['columns'], true),
            ));
        }

        return array_filter($keys);
    }

    /**
     * @return array<string, list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string}>>
     */
    private function keysForLinks(): array
    {
        return array_map(fn (array $links): array => array_map(
            fn (string $column, string $target): array => ['columns' => [$column], 'foreign_table' => $target, 'foreign_columns' => ['id'], 'on_delete' => 'restrict'],
            array_keys($links),
            $links,
        ), self::LINKS_WITHOUT_KEY);
    }

    /**
     * Without a key, such a link could keep the number of a record that no longer exists.
     */
    private function clearLinksToMissingRecords(): void
    {
        foreach (self::LINKS_WITHOUT_KEY as $table => $links) {
            foreach ($links as $column => $target) {
                DB::connection()->getPdo()->exec(
                    "update `{$table}` set `{$column}` = null where `{$column}` is not null and not exists (select 1 from `{$target}` where `{$target}`.`id` = `{$table}`.`{$column}`)"
                );
            }
        }
    }

    /**
     * Creates the company that all records of a database in use belong to. An empty database gets none.
     *
     * @param  list<string>  $tables
     */
    private function companyOfExistingRecords(array $tables): ?int
    {
        $existing = DB::table('companies')->value('id');

        if ($existing !== null) {
            return $existing;
        }

        $hasRecords = array_filter(['users', ...$tables], fn (string $table): bool => (bool) $this->value("select exists (select 1 from `{$table}`)"));

        if ($hasRecords === []) {
            return null;
        }

        if ((int) $this->value('select count(*) from `company_settings`') > 1) {
            throw new RuntimeException('The table company_settings has more than one row, so it is not clear which company the records belong to. Nothing was changed.');
        }

        return DB::table('companies')->insertGetId([
            'ulid' => strtolower((string) Str::ulid()),
            'name' => $this->value('select `company_name` from `company_settings`') ?: 'My Company',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, list<array{foreign_table: string, foreign_columns: list<string>}>>  $keys
     */
    private function addCompanyColumn(string $table, ?int $companyId, array $keys): void
    {
        $changes = [];

        if (! Schema::hasColumn($table, 'company_id')) {
            $default = $companyId === null ? '' : " default {$companyId}";
            $changes[] = "add column `company_id` bigint unsigned not null{$default} after `id`";
            $changes[] = 'add constraint '.$this->name($table, ['company_id'], 'foreign').' foreign key (`company_id`) references `companies` (`id`) on delete restrict';
        }

        $uniqueKeys = array_column(array_filter(
            Schema::getIndexes($table),
            fn (array $index): bool => $index['unique'] && ! $index['primary'],
        ), 'columns');

        $referenced = array_column(
            array_filter(array_merge(...array_values($keys)), fn (array $key): bool => $key['foreign_table'] === $table),
            'foreign_columns',
        );

        foreach (array_unique([...$uniqueKeys, ...$referenced], SORT_REGULAR) as $columns) {
            $withCompany = ['company_id', ...$columns];

            if ($columns[0] !== 'company_id' && ! in_array($withCompany, $uniqueKeys, true)) {
                $changes[] = 'add unique '.$this->name($table, $withCompany, 'unique').' ('.$this->columns($withCompany).')';
            }
        }

        $this->alter($table, $changes);

        if ($companyId !== null) {
            $this->alter($table, ['alter column `company_id` drop default']);
        }
    }

    /**
     * With the company in the key, the database itself refuses a link to a record of another company.
     * A key that used to clear the link on delete now refuses the delete, because company_id cannot be empty.
     *
     * @param  list<array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string}>  $foreignKeys
     */
    private function addForeignKeysWithCompany(string $table, array $foreignKeys): void
    {
        $existing = array_column(Schema::getForeignKeys($table), 'columns');
        $changes = [];

        foreach ($foreignKeys as $key) {
            $columns = ['company_id', ...$key['columns']];

            if (! in_array($columns, $existing, true)) {
                $onDelete = $key['on_delete'] === 'cascade' ? 'cascade' : 'restrict';
                $changes[] = 'add constraint '.$this->name($table, $columns, 'foreign').' foreign key ('.$this->columns($columns).')'
                    ." references `{$key['foreign_table']}` (".$this->columns(['company_id', ...$key['foreign_columns']]).") on delete {$onDelete}";
            }
        }

        $this->alter($table, $changes);
    }

    /**
     * @param  list<array{name: string}>  $foreignKeys
     */
    private function dropKeysWithoutCompany(string $table, array $foreignKeys): void
    {
        $this->alter($table, array_map(fn (array $key): string => "drop foreign key `{$key['name']}`", $foreignKeys));

        // MySQL gives the index of a foreign key the name of that key and keeps it when the key is dropped.
        $keyNames = array_column(Schema::getForeignKeys($table), 'name');
        $isObsolete = fn (array $index): bool => $index['columns'][0] !== 'company_id'
            && ! $index['primary']
            && ($index['unique'] || (str_ends_with($index['name'], '_foreign') && ! in_array($index['name'], $keyNames, true)));

        $indexes = Schema::getIndexes($table);
        $kept = array_column(array_filter($indexes, fn (array $index): bool => ! $isObsolete($index)), 'columns');
        $changes = array_map(fn (array $index): string => "drop index `{$index['name']}`", array_filter($indexes, $isObsolete));

        // MySQL wants an index for every foreign key. One to a shared table may have used a dropped index.
        foreach (array_column(Schema::getForeignKeys($table), 'columns') as $columns) {
            if (! array_filter($kept, fn (array $index): bool => array_slice($index, 0, count($columns)) === $columns)) {
                $changes[] = 'add index '.$this->name($table, $columns, 'index').' ('.$this->columns($columns).')';
            }
        }

        $this->alter($table, $changes);
    }

    /**
     * Phone, designation and access belong to a person's place in a company, no longer to the login.
     */
    private function moveContactDetailsToMemberships(?int $companyId): void
    {
        if (! Schema::hasColumn('users', 'designation')) {
            return;
        }

        if ($companyId !== null) {
            DB::table('users')->orderBy('id')->each(fn (object $user) => DB::table('company_user')->insertOrIgnore([
                'company_id' => $companyId,
                'user_id' => $user->id,
                'designation' => $user->designation,
                'phone' => $user->phone,
                'is_active' => $user->is_active,
                'created_at' => $user->created_at,
                'updated_at' => now(),
            ]));

            DB::table('users')->update(['is_active' => true, 'email' => DB::raw('lower(trim(email))')]);
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['phone', 'designation']));
    }

    private function linkSharedBills(int $companyId): void
    {
        $links = DB::connection()->getPdo()->query('select sha2(`share_token`, 256) as token_hash, `created_at` from `bill_shares`')->fetchAll(PDO::FETCH_ASSOC);

        foreach ($links as $link) {
            DB::table('bill_share_links')->insertOrIgnore([...$link, 'company_id' => $companyId]);
        }
    }

    /**
     * Reads past the company check, because during this migration no company can be selected yet.
     */
    private function value(string $sql): mixed
    {
        return DB::connection()->getPdo()->query($sql)->fetchColumn();
    }

    /**
     * @param  array<int, string>  $changes
     */
    private function alter(string $table, array $changes): void
    {
        if ($changes !== []) {
            DB::statement("alter table `{$table}` ".implode(', ', $changes));
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function columns(array $columns): string
    {
        return '`'.implode('`, `', $columns).'`';
    }

    /**
     * The name Laravel would give, shortened where MySQL allows only 64 characters.
     *
     * @param  list<string>  $columns
     */
    private function name(string $table, array $columns, string $type): string
    {
        $name = implode('_', [$table, ...$columns, $type]);

        return '`'.(strlen($name) <= 64 ? $name : substr($name, 0, 55).'_'.hash('crc32b', $name)).'`';
    }
};
