<?php

namespace App\Support\Database;

use Illuminate\Database\Query\Processors\MariaDbProcessor;

class CompanyMariaDbProcessor extends MariaDbProcessor
{
    use HidesCompanyColumn;
}
