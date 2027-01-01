<?php

namespace App\Support\Database;

use Illuminate\Database\Query\Builder;

/**
 * Leaves company_id out of every result that did not ask for it by name, so it reaches no model,
 * answer or audit record.
 */
trait HidesCompanyColumn
{
    /**
     * @param  array<int, object>  $results
     * @return array<int, object>
     */
    public function processSelect(Builder $query, $results): array
    {
        $results = parent::processSelect($query, $results);

        if (! is_string($query->from) || CentralTables::includesSource($query->from)) {
            return $results;
        }

        foreach ($query->columns ?? [] as $column) {
            if (is_string($column) && last(explode('.', $column)) === 'company_id') {
                return $results;
            }
        }

        foreach ($results as $row) {
            if (is_object($row)) {
                unset($row->company_id);
            }
        }

        return $results;
    }
}
