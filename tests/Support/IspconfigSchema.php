<?php

namespace Tests\Support;

/**
 * The ISPConfig release whose database schema the test tables follow, from the
 * environment variable ISPCONFIG_SCHEMA (phpunit.xml: 3.4.0; CI runs 3.3.2p1 as
 * well, because production installations update at their own pace).
 *
 * Schema differences covered (install/sql/incremental/upd_0109.sql of 3.4.0):
 * client.limit_aps and client_template.limit_aps are dropped, and
 * sys_remoteaction gets sys_userid.
 */
final class IspconfigSchema
{
    public static function version(): string
    {
        $version = getenv('ISPCONFIG_SCHEMA');

        return is_string($version) && $version !== '' ? $version : '3.4.0';
    }

    public static function is34(): bool
    {
        return version_compare(self::version(), '3.4', '>=');
    }
}
