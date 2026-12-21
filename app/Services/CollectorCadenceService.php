<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How often ISPConfig's usage collectors run on a server and when their data
 * counts as stale (specs 017 and 043), per server: ISPConfig 3.4 moved the
 * collectors from every 5 or 15 minutes to once a day (disk quota 23:45,
 * mailbox quota 23:50) and once an hour (database sizes at :30)
 * (server/lib/classes/cron.d/100-monitor_hd_quota.inc.php,
 * 100-monitor_email_quota.inc.php, 100-monitor_database_size.inc.php).
 *
 * The version of a server is `server.dbversion`, which ISPConfig's updater of
 * each server writes into the master database (install/lib/update.lib.php):
 * 107 for 3.3.2p1, 108 for 3.3.3, 109 for 3.4.0. Servers update one after the
 * other, so an installation can run both schedules for a while.
 */
class CollectorCadenceService
{
    /**
     * server.dbversion of ISPConfig 3.4.0 (install/sql/incremental/upd_0109.sql).
     */
    public const DBVERSION_3_4 = 109;

    /**
     * @var array<int, int>|null server_id => dbversion
     */
    private ?array $versions = null;

    /**
     * Seconds between two collector runs for the given servers: the longest of
     * them, because a total is only as current as its slowest part. Without
     * servers, the longest of the installation.
     *
     * @param  array<int, int|string>  $serverIds
     */
    public function interval(string $type, array $serverIds = []): int
    {
        return $this->longest('interval', $type, $serverIds);
    }

    /**
     * The age in seconds beyond which the collector data of these servers is
     * treated as unknown (the longest of them, as for interval()).
     *
     * @param  array<int, int|string>  $serverIds
     */
    public function staleAfter(string $type, array $serverIds = []): int
    {
        return $this->longest('stale_after', $type, $serverIds);
    }

    /**
     * @param  array<int, int|string>  $serverIds
     */
    private function longest(string $setting, string $type, array $serverIds): int
    {
        $serverIds = array_values(array_unique(array_map('intval', $serverIds)));

        if ($serverIds === []) {
            $serverIds = array_keys($this->versions());
        }

        if ($serverIds === []) {
            return $this->value($setting, $type, 0);
        }

        return max(array_map(fn (int $serverId): int => $this->value($setting, $type, $serverId), $serverIds));
    }

    private function value(string $setting, string $type, int $serverId): int
    {
        $value = (int) config('api.usage.'.$setting.'.'.$type, 0);

        if (($this->versions()[$serverId] ?? 0) >= self::DBVERSION_3_4) {
            return (int) config('api.usage.ispconfig_3_4.'.$setting.'.'.$type, $value);
        }

        return $value;
    }

    /**
     * @return array<int, int>
     */
    private function versions(): array
    {
        if ($this->versions === null) {
            $this->versions = Schema::hasTable('server')
                ? DB::table('server')->pluck('dbversion', 'server_id')
                    ->mapWithKeys(fn (mixed $version, mixed $serverId): array => [(int) $serverId => (int) $version])
                    ->all()
                : [];
        }

        return $this->versions;
    }
}
