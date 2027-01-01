<?php

namespace App\Support\Database;

use Illuminate\Database\MariaDbConnection;

class CompanyMariaDbConnection extends MariaDbConnection
{
    protected function getDefaultQueryGrammar(): CompanyMariaDbGrammar
    {
        return new CompanyMariaDbGrammar($this);
    }

    protected function getDefaultPostProcessor(): CompanyMariaDbProcessor
    {
        return new CompanyMariaDbProcessor;
    }
}
