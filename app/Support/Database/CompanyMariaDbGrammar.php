<?php

namespace App\Support\Database;

use Illuminate\Database\Query\Grammars\MariaDbGrammar;

class CompanyMariaDbGrammar extends MariaDbGrammar
{
    use FiltersByCompany;
}
