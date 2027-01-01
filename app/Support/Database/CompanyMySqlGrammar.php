<?php

namespace App\Support\Database;

use Illuminate\Database\Query\Grammars\MySqlGrammar;

class CompanyMySqlGrammar extends MySqlGrammar
{
    use FiltersByCompany;
}
