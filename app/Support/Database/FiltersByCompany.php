<?php

namespace App\Support\Database;

use App\Support\CompanyContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use LogicException;

/**
 * Limits every compiled query on a company table to the selected company. Models, relations,
 * joins, subqueries and validation rules are all compiled here, so none of them needs a scope.
 */
trait FiltersByCompany
{
    /**
     * Selects, updates, deletes and joins all take their conditions from this method.
     */
    public function compileWheres(Builder $query): string
    {
        $wheres = parent::compileWheres($query);
        $isJoin = $query instanceof JoinClause;
        $filter = $this->companyFilter($isJoin ? $query->table : $query->from);

        if ($filter === null) {
            return $wheres;
        }

        $keyword = $isJoin ? 'on' : 'where';

        return $wheres === ''
            ? "{$keyword} {$filter}"
            : "{$keyword} {$filter} and (".substr($wheres, strlen($keyword) + 1).')';
    }

    /**
     * A group in brackets is part of a query that already has the filter.
     *
     * @param  array{query: Builder}  $where
     */
    protected function whereNested(Builder $query, $where): string
    {
        $offset = $where['query'] instanceof JoinClause ? 3 : 6;

        return '('.substr(parent::compileWheres($where['query']), $offset).')';
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    public function compileInsert(Builder $query, array $values): string
    {
        if (! $this->isCompanyTable($query->from)) {
            return parent::compileInsert($query, $values);
        }

        $rows = is_array(array_first($values)) ? $values : [$values];
        $companyId = new Expression(app(CompanyContext::class)->id());

        foreach ($rows as $index => $row) {
            $this->refuseCompanyColumn($row);
            $rows[$index] = ['company_id' => $companyId, ...$row];
        }

        return parent::compileInsert($query, $rows);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function compileUpdate(Builder $query, array $values): string
    {
        if ($this->isCompanyTable($query->from)) {
            $this->refuseCompanyColumn($values);
        }

        return parent::compileUpdate($query, $values);
    }

    /**
     * The database would update any record with the same id, whichever company it belongs to.
     *
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<int, string>  $uniqueBy
     * @param  array<int|string, mixed>  $update
     */
    public function compileUpsert(Builder $query, array $values, array $uniqueBy, array $update): string
    {
        $this->refuseCompanyTable($query, 'upsert()');

        return parent::compileUpsert($query, $values, $uniqueBy, $update);
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function compileInsertUsing(Builder $query, array $columns, string $sql): string
    {
        $this->refuseCompanyTable($query, 'insertUsing()');

        return parent::compileInsertUsing($query, $columns, $sql);
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function compileInsertOrIgnoreUsing(Builder $query, array $columns, string $sql): string
    {
        $this->refuseCompanyTable($query, 'insertOrIgnoreUsing()');

        return parent::compileInsertOrIgnoreUsing($query, $columns, $sql);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function compileTruncate(Builder $query): array
    {
        $this->refuseCompanyTable($query, 'truncate()');

        return parent::compileTruncate($query);
    }

    private function companyFilter(mixed $from): ?string
    {
        if (! $this->isCompanyTable($from)) {
            return null;
        }

        $name = preg_split('/\s+as\s+/i', trim($from));

        return $this->wrap(end($name).'.company_id').' = '.app(CompanyContext::class)->id();
    }

    /**
     * A table given as raw SQL cannot be recognised here. CompanyStatementCheck stops it.
     */
    private function isCompanyTable(mixed $from): bool
    {
        return is_string($from) && $from !== '' && ! CentralTables::includesSource($from);
    }

    private function refuseCompanyTable(Builder $query, string $method): void
    {
        if ($this->isCompanyTable($query->from)) {
            throw new LogicException("{$method} cannot be used on \"{$query->from}\", because it could reach the records of another company.");
        }
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    private function refuseCompanyColumn(array $values): void
    {
        foreach (array_keys($values) as $column) {
            if (last(explode('.', (string) $column)) === 'company_id') {
                throw new LogicException('The database connection sets company_id. A record cannot be created for or moved to another company.');
            }
        }
    }
}
