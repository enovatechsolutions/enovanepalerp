<?php

namespace App\Support\Database;

use Illuminate\Database\Query\Processors\MySqlProcessor;

class CompanyMySqlProcessor extends MySqlProcessor
{
    use HidesCompanyColumn;
}
