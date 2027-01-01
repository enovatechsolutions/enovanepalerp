<?php

namespace App\Support\Database;

use Illuminate\Database\MySqlConnection;

class CompanyMySqlConnection extends MySqlConnection
{
    protected function getDefaultQueryGrammar(): CompanyMySqlGrammar
    {
        return new CompanyMySqlGrammar($this);
    }

    protected function getDefaultPostProcessor(): CompanyMySqlProcessor
    {
        return new CompanyMySqlProcessor;
    }
}
