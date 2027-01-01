<?php

namespace App\Support\Database;

/**
 * The only tables that all companies share. Every other table belongs to companies: each record
 * carries a company_id and the connection adds that to every query.
 */
final class CentralTables
{
    public const NAMES = [
        'users',
        'password_reset_tokens',
        'personal_access_tokens',
        'sessions',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
        'permissions',
        'companies',
        'company_user',
        'company_invitations',
        'bill_share_links',
        'company_plans',
        'plan_payments',
        'cloud_settings',
    ];

    public static function includes(string $table): bool
    {
        return in_array(strtolower($table), self::NAMES, true);
    }

    /**
     * The same for a table as a query names it, such as "enova.users as u".
     */
    public static function includesSource(string $from): bool
    {
        $name = preg_split('/\s+as\s+/i', trim($from))[0];

        return self::includes(last(explode('.', $name)));
    }
}
