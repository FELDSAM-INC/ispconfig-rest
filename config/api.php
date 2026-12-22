<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API version reported by the root endpoint
    |--------------------------------------------------------------------------
    */

    'version' => env('API_VERSION', '1.0'),

    /*
    |--------------------------------------------------------------------------
    | Development API key
    |--------------------------------------------------------------------------
    | Accepted only in local/development/testing environments; authenticates
    | as the ISPConfig admin (sys_userid 1). Leave unset in production.
    */

    'dev_key' => env('API_DEV_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Usage statistics (spec 017)
    |--------------------------------------------------------------------------
    | Collector data older than these ages (seconds) is treated as unknown
    | (FR-011, owner decision 2026-09-14): disk and database sizes are
    | collected every 5 minutes, mailbox storage every 15 minutes. Servers on
    | ISPConfig 3.4 use `ispconfig_3_4` below.
    */

    'usage' => [
        'stale_after' => [
            'harddisk_quota' => 1800,
            'database_size' => 1800,
            'email_quota' => 3600,
        ],

        /*
        |----------------------------------------------------------------------
        | Collector cadence (spec 043)
        |----------------------------------------------------------------------
        | How often ISPConfig's collectors run, in seconds: every 5 minutes for
        | disk quota and database sizes, every 15 for mailbox quota. The values
        | are the cron schedules compiled into ISPConfig
        | (server/lib/classes/cron.d/100-monitor_hd_quota.inc.php:34,
        | 100-monitor_database_size.inc.php:36, 100-monitor_email_quota.inc.php:34)
        | and are reported as `freshness.<metric>.interval_seconds`. A remote
        | server's crontab cannot be read, and monitor_data keeps only the newest
        | row per server and type, so the cadence cannot be observed - an
        | installation that changed it corrects these values here.
        */

        'interval' => [
            'harddisk_quota' => 300,
            'database_size' => 300,
            'email_quota' => 900,
        ],

        /*
        |----------------------------------------------------------------------
        | ISPConfig 3.4 collectors
        |----------------------------------------------------------------------
        | ISPConfig 3.4 collects disk quota once a day at 23:45, mailbox quota
        | at 23:50 and database sizes every hour at :30 (same cron classes).
        | These values apply to servers whose `server.dbversion` is 109 or
        | higher (App\Services\CollectorCadenceService); a daily value stays
        | trusted for 26 hours, an hourly one for 2 hours.
        */

        'ispconfig_3_4' => [
            'interval' => [
                'harddisk_quota' => 86400,
                'database_size' => 3600,
                'email_quota' => 86400,
            ],
            'stale_after' => [
                'harddisk_quota' => 93600,
                'database_size' => 7200,
                'email_quota' => 93600,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Extensions
    |--------------------------------------------------------------------------
    |
    | Directory of installed extensions (spec 058): one subdirectory with an
    | extension.json each, e.g. extensions/hosting.
    |
    */

    'extensions_path' => env('API_EXTENSIONS_PATH', base_path('extensions')),

    /*
    |--------------------------------------------------------------------------
    | Domain blacklist
    |--------------------------------------------------------------------------
    |
    | ISPConfig's list of domain names nobody may use (3.4
    | security/domain.blacklist; a .custom file next to it wins). When the API
    | cannot read it (3.4 keeps the folder 0750 root:ispconfig) or it does not
    | exist (3.3), the list ISPConfig 3.4 ships applies
    | (App\Support\DomainBlacklist::DEFAULT_ENTRIES). Point this to a copy the
    | API can read to use an own list.
    |
    */

    'domain_blacklist' => env('API_DOMAIN_BLACKLIST', '/usr/local/ispconfig/security/domain.blacklist'),

    /*
    |--------------------------------------------------------------------------
    | Directive blacklists
    |--------------------------------------------------------------------------
    |
    | The folder of ISPConfig's apache_directives.blacklist and
    | nginx_directives.blacklist (a .custom file next to them wins): directives
    | no key below the administrator may set. When the API cannot read them,
    | the patterns ISPConfig 3.4 ships apply
    | (App\Support\DirectiveBlacklist::DEFAULT_PATTERNS).
    |
    */

    'directive_blacklist_dir' => env('API_DIRECTIVE_BLACKLIST_DIR', '/usr/local/ispconfig/security'),

];
