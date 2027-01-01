<?php

namespace App\Support\Database;

use App\Support\CompanyContext;
use LogicException;

/**
 * Reads every finished SQL statement before it runs and stops it when a company table is used
 * without the filter for the selected company. Compiled queries always have that filter; this
 * catches hand-written SQL that forgets it.
 */
final class CompanyStatementCheck
{
    /** Statements that change the structure or the session. They hold no records to protect. */
    private const WITHOUT_RECORDS = ['create', 'alter', 'drop', 'rename', 'set', 'show', 'start', 'begin', 'commit', 'rollback', 'savepoint', 'release', 'use', 'describe', 'desc', 'analyze', 'optimize'];

    private const WITH_RECORDS = ['select', 'insert', 'update', 'delete', 'replace', 'truncate', 'explain', '('];

    /** Words that can stand between the verb and the name of the table. */
    private const MODIFIERS = ['ignore', 'low_priority', 'high_priority', 'delayed', 'quick', 'into', 'from', 'lateral'];

    /** Words that end a list of tables. */
    private const AFTER_TABLES = ['select', 'where', 'group', 'having', 'order', 'limit', 'set', 'union', 'values', 'for', 'window'];

    /** Words that can follow a table name and are not its alias. */
    private const NOT_AN_ALIAS = [...self::AFTER_TABLES, 'on', 'using', 'join', 'inner', 'left', 'right', 'cross', 'straight_join', 'natural', 'use', 'force', 'ignore', 'value', 'partition', 'lock', 'from'];

    /** Words that end the conditions of a "where" or an "on". */
    private const AFTER_CONDITIONS = ['group', 'having', 'order', 'limit', 'union', 'for', 'lock', 'window', 'set', 'where', 'join', 'inner', 'left', 'cross', 'straight_join'];

    /** A condition beside one of these can be true without the filter. */
    private const LOOSER_THAN_AND = ['or', 'xor', '|', 'case', 'when', 'then', 'else', ':'];

    public function __construct(private readonly CompanyContext $context) {}

    public function __invoke(string $sql): void
    {
        $tokens = $this->tokens($sql);
        $verb = $tokens[0] ?? '';

        if (in_array(';', array_slice($tokens, 0, -1), true)) {
            throw new LogicException('Several statements in one call cannot be checked for their company. Run them one by one.');
        }

        // "create table ... select" and "set @x = (select ...)" do read records.
        if (in_array($verb, self::WITHOUT_RECORDS, true) && ! in_array('select', $tokens, true)) {
            return;
        }

        if (! in_array($verb, [...self::WITHOUT_RECORDS, ...self::WITH_RECORDS], true)) {
            throw new LogicException("A statement that starts with \"{$verb}\" cannot be checked for its company.");
        }

        $uses = $this->companyTables($tokens);

        if ($uses === []) {
            return;
        }

        $companyId = $this->context->id();

        if ($verb === 'truncate' || $verb === 'replace' && $uses[0]['position'] < 4) {
            throw $this->refusal($uses[0]['table'], $sql);
        }

        // The target is the first table of an insert. When that is a shared table, every company table is only read.
        if ($verb === 'insert' && $this->isInsertTarget($tokens, $uses[0]['position'])) {
            $this->checkInsert($tokens, array_shift($uses), $companyId, $sql);
        }

        if ($this->hasRightJoin($tokens)) {
            throw new LogicException('A right join returns the records of every company. Use a left join from the other table.');
        }

        $filters = $this->filters($tokens, $companyId);

        if ($verb === 'update' && count(array_filter($tokens, fn (string $token): bool => trim($token, '`') === 'company_id')) !== count($filters)) {
            throw $this->refusal('company_id', $sql);
        }

        foreach (array_count_values(array_column($uses, 'name')) as $name => $count) {
            if ($count > count(array_keys($filters, $name, true))) {
                throw $this->refusal(strtok($name, '@'), $sql);
            }
        }
    }

    /**
     * Words in lower case, names in backticks, and signs. Texts become one sign and comments vanish,
     * so nothing inside them can pass for a filter. A long list of values is cut to its ends first: it
     * has nothing to check and would need more memory than a shared host allows.
     *
     * @return list<string>
     */
    private function tokens(string $sql): array
    {
        $sql = preg_replace('/((?:\?|\d++), )(?:(?:\?|\d++), ){50,}+/', '$1', $sql);

        $found = $sql === null ? false : preg_match_all(
            <<<'REGEX'
            ~(?<skip>\s++|/\*(?!!).*?\*/|--(?=[\x00-\x20\x7F]|\z)[^\n]*+|\#[^\n]*+)
            |(?<text>'(?:[^'\\]++|\\.|'')*+'|"(?:[^"\\]++|\\.|"")*+")
            |`(?<name>[^`]++)`
            |(?<number>\d++(?:\.\d++)?+)(?![\w$])
            |(?<word>[\w$@]++)
            |(?<sign>.)~xsu
            REGEX,
            $sql,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );

        if ($found === false || preg_match('~/\*M?!~i', $sql) === 1) {
            throw new LogicException('This statement cannot be checked for its company.');
        }

        $tokens = [];

        foreach ($matches as $match) {
            if ($match['skip'] === null) {
                $tokens[] = match (true) {
                    $match['text'] !== null => "''",
                    $match['name'] !== null => '`'.strtolower($match['name']).'`',
                    $match['word'] !== null => strtolower($match['word']),
                    default => $match[0],
                };
            }
        }

        return $tokens;
    }

    /**
     * Every use of a company table, with the name its columns have in the statement and the query that
     * name is valid in.
     *
     * @param  list<string>  $tokens
     * @return list<array{table: string, name: string, position: int}>
     */
    private function companyTables(array $tokens): array
    {
        $uses = [];
        $inTables = [false];
        $expectsTable = false;

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $depth = count($inTables) - 1;

            if ($token === '(') {
                $inTables[] = $expectsTable;
            } elseif ($token === ')') {
                $depth > 0 && array_pop($inTables);
                $expectsTable = false;
            } elseif ($token === ',') {
                $expectsTable = $inTables[$depth];
            } elseif ($this->introducesTable($tokens, $i)) {
                $expectsTable = true;
                $inTables[$depth] = in_array($token, ['from', 'join', 'straight_join', 'update'], true);
            } elseif (in_array($token, self::AFTER_TABLES, true) && ! $this->isIndexHint($tokens, $i)) {
                $inTables[$depth] = $expectsTable = false;
            } elseif ($expectsTable && ! in_array($token, self::MODIFIERS, true) && $this->isName($token)) {
                $expectsTable = false;
                $position = $i;
                $path = [trim($token, '`')];

                while (($tokens[$i + 1] ?? '') === '.' && $this->isName($tokens[$i + 2] ?? '')) {
                    $path[] = trim($tokens[$i += 2], '`');
                }

                $table = end($path);
                $next = ($tokens[$i + 1] ?? '') === 'as' ? $i + 2 : $i + 1;
                $alias = $this->isName($tokens[$next] ?? '') && ! in_array($tokens[$next], self::NOT_AN_ALIAS, true) ? trim($tokens[$next], '`') : null;

                if (! CentralTables::includes($table) && ! in_array($path[0], ['information_schema', 'performance_schema'], true)) {
                    $uses[] = ['table' => $table, 'name' => ($alias ?? $table).'@'.$this->level($tokens, $position), 'position' => $position];
                }
            }
        }

        return $uses;
    }

    /**
     * "use index for order by (...)" stands between two tables of a list and does not end it.
     *
     * @param  list<string>  $tokens
     */
    private function isIndexHint(array $tokens, int $i): bool
    {
        $for = $tokens[$i] === 'for' ? $i : $i - 1;

        return ($tokens[$for] ?? '') === 'for' && in_array($tokens[$for - 1] ?? '', ['index', 'key'], true);
    }

    /**
     * @param  list<string>  $tokens
     */
    private function introducesTable(array $tokens, int $i): bool
    {
        return match ($tokens[$i]) {
            'from', 'join', 'straight_join', 'into', 'table' => true,
            'update' => ! in_array($tokens[$i - 1] ?? '', ['for', 'key'], true),
            'insert', 'replace', 'truncate' => $i === 0,
            default => false,
        };
    }

    /**
     * The names, each with its query, whose records are limited to the selected company: "name.company_id = number" stands on
     * its own in a "where", or in the "on" of that table, and nothing beside it is joined with "or".
     *
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private function filters(array $tokens, int $companyId): array
    {
        $names = [];

        foreach (array_keys($tokens, '`company_id`', true) as $i) {
            if (($tokens[$i - 1] ?? '') !== '.' || ($tokens[$i + 1] ?? '') !== '=' || ($tokens[$i + 2] ?? '') !== (string) $companyId) {
                continue;
            }

            $start = $i - 2;

            while (($tokens[$start - 1] ?? '') === '.') {
                $start -= 2;
            }

            $name = trim($tokens[$i - 2], '`');
            $clause = $this->clauseOf($tokens, $start, $i + 3);

            if ($clause !== null && ($tokens[$clause] === 'where' || $this->joins($tokens, $clause, $name))) {
                $names[] = $name.'@'.$this->level($tokens, $i);
            }
        }

        return $names;
    }

    /**
     * The position of the "where" or "on" whose conditions all apply together with this one.
     *
     * @param  list<string>  $tokens
     */
    private function clauseOf(array $tokens, int $start, int $end): ?int
    {
        if (! in_array($tokens[$start - 1] ?? '', ['where', 'on', 'and'], true) || ! in_array($tokens[$end] ?? '', ['', 'and', ')', ';', ...self::AFTER_CONDITIONS], true)) {
            return null;
        }

        for ($i = $start - 1, $depth = 0; $i >= 0; $i--) {
            $depth += match ($tokens[$i]) {
                ')' => 1, '(' => -1, default => 0
            };

            if ($depth < 0 || $depth === 0 && in_array($tokens[$i], self::LOOSER_THAN_AND, true)) {
                return null;
            }

            if ($depth === 0 && in_array($tokens[$i], ['where', 'on'], true)) {
                break;
            }
        }

        for ($j = $end, $depth = 0, $count = count($tokens); $j < $count; $j++) {
            $depth += match ($tokens[$j]) {
                '(' => 1, ')' => -1, default => 0
            };

            if ($depth < 0 || $depth === 0 && in_array($tokens[$j], self::AFTER_CONDITIONS, true) && ($tokens[$j + 1] ?? '') !== '(') {
                break;
            }

            if ($depth === 0 && in_array($tokens[$j], self::LOOSER_THAN_AND, true)) {
                return null;
            }
        }

        return $i >= 0 ? $i : null;
    }

    /**
     * Whether the "on" at this position belongs to the join of that table. For another table of an outer
     * join the condition would not leave out any of its records.
     *
     * @param  list<string>  $tokens
     */
    private function joins(array $tokens, int $on, string $name): bool
    {
        for ($i = $on - 1, $depth = 0; $i >= 0; $i--) {
            $depth += match ($tokens[$i]) {
                ')' => 1, '(' => -1, default => 0
            };

            if (trim($tokens[$i], '`') === $name && $this->level($tokens, $i) === $this->level($tokens, $on)) {
                return true;
            }

            if ($depth <= 0 && in_array($tokens[$i], ['join', 'straight_join', 'from', '('], true)) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function hasRightJoin(array $tokens): bool
    {
        foreach (array_keys($tokens, 'right', true) as $i) {
            if (in_array($tokens[$i + 1] ?? '', ['join', 'outer'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $tokens
     */
    private function isInsertTarget(array $tokens, int $position): bool
    {
        for ($i = 1; $i < $position; $i++) {
            if (! in_array($tokens[$i], self::MODIFIERS, true) && $tokens[$i] !== '.' && $tokens[$i + 1] !== '.') {
                return false;
            }
        }

        return true;
    }

    /**
     * Each new record must start with the number of the selected company.
     *
     * @param  list<string>  $tokens
     * @param  array{table: string, name: string, position: int}  $target
     */
    private function checkInsert(array $tokens, array $target, int $companyId, string $sql): void
    {
        $columns = array_search('(', $tokens, true);
        $values = array_search('values', $tokens, true);

        if ($values === false || ($tokens[$columns + 1] ?? '') !== '`company_id`' || in_array('duplicate', $tokens, true)) {
            throw $this->refusal($target['table'], $sql);
        }

        for ($i = $values + 1, $depth = 0, $count = count($tokens); $i < $count; $i++) {
            if ($tokens[$i] === '(' && $depth++ === 0 && (($tokens[$i + 1] ?? '') !== (string) $companyId || ! in_array($tokens[$i + 2] ?? '', [',', ')'], true))) {
                throw $this->refusal($target['table'], $sql);
            }

            if ($tokens[$i] === ')') {
                $depth--;
            }
        }
    }

    /**
     * The position of the "select" that this token belongs to, or -1 in an update or delete. A condition
     * limits only the records of its own query, not those around it or after a "union".
     *
     * @param  list<string>  $tokens
     */
    private function level(array $tokens, int $position): int
    {
        for ($i = $position, $depth = 0; $i >= 0; $i--) {
            if ($depth === 0 && $tokens[$i] === 'select') {
                return $i;
            }

            $depth = match ($tokens[$i]) {
                ')' => $depth + 1, '(' => max(0, $depth - 1), default => $depth
            };
        }

        return -1;
    }

    private function isName(string $token): bool
    {
        return preg_match('/^(?:`.+`|[\w$]*[a-z_$][\w$]*)$/Du', $token) === 1;
    }

    private function refusal(string $name, string $sql): LogicException
    {
        return new LogicException("The statement uses \"{$name}\" without the filter for the selected company: ".mb_strimwidth($sql, 0, 300, '…'));
    }
}
