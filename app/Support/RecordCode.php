<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Numbers such as VN-0008 that a record gets when nobody types a code.
 */
final class RecordCode
{
    /**
     * The number after the highest one the selected company uses with this prefix. Codes typed in
     * another form, such as VN-RENT or VN-2083-7, do not count.
     *
     * @param  class-string<Model>  $model
     */
    public static function next(string $model, string $column, string $prefix): string
    {
        $digitsStart = strlen($prefix) + 1;

        $highest = (int) $model::query()
            ->whereRaw("{$column} regexp ?", ["^{$prefix}[0-9]{1,15}\$"])
            ->max(DB::raw("cast(substring({$column}, {$digitsStart}) as unsigned)"));

        return sprintf('%s%04d', $prefix, $highest + 1);
    }
}
