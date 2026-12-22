<?php

namespace App\Services;

use App\Models\WebDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Shared ISPConfig provisioning for ordinary creation and copy targets. */
class DatabaseProvisioningService
{
    public function __construct(protected SitesService $service, protected SitesConfigService $config) {}

    public function create(array $payload): WebDatabase
    {
        $parent = $this->service->parentDomain((int) $payload['parent_domain_id']);
        $serverId = (int) $payload['server_id'];

        $this->assertLinkedUsersMatchSiteGroup($payload, $parent);

        $prefix = $this->config->sitesPrefix('dbname_prefix', $payload);
        $fullName = $prefix.$payload['database_name'];
        $this->assertValidDatabaseName($fullName, $prefix, (string) ($payload['type'] ?? 'mysql'), (string) $payload['database_name']);
        $this->assertUniquePerServer($fullName, $serverId);
        $this->assertPostgresUsersUnused($payload, $serverId);

        $database = new WebDatabase($payload);
        $record = $database->getAttributes();
        $this->service->applyRemoteAccessAutoFix($record, $parent);

        $database->forceFill([
            'database_name' => $fullName,
            'database_name_prefix' => $prefix,
            'remote_access' => $record['remote_access'],
            'remote_ips' => $record['remote_ips'] ?? '',
            // Legacy sites_database_plugin: group AND backup_copies come
            // from the parent web domain.
            'sys_groupid' => (int) $parent->sys_groupid,
            'backup_copies' => (int) $parent->backup_copies,
        ]);

        DB::transaction(function () use ($database, $payload, $serverId): void {
            $database->save();
            $this->service->touchLinkedDatabaseUser((int) $payload['database_user_id'], $serverId);
            $this->service->touchLinkedDatabaseUser((int) ($payload['database_ro_user_id'] ?? 0), $serverId);
        });

        return $database->refresh();
    }

    /**
     * Legacy database_client_differs: the linked users' sys_groupid must
     * match the parent domain's group.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertLinkedUsersMatchSiteGroup(array $payload, object $parent): void
    {
        foreach (['database_user_id', 'database_ro_user_id'] as $field) {
            $userId = (int) ($payload[$field] ?? 0);

            if ($userId <= 0) {
                continue;
            }

            $groupId = DB::table('web_database_user')
                ->where('database_user_id', $userId)
                ->value('sys_groupid');

            if ($groupId !== null && (int) $groupId !== (int) $parent->sys_groupid) {
                throw ValidationException::withMessages([
                    $field => 'The database user belongs to a different client than the site.',
                ]);
            }
        }
    }

    /**
     * The name rules of ISPConfig 3.4 database_edit.php: MySQL grants escape every `_`, and the escaped name has the
     * 64 character limit (PostgreSQL: 63); the panel's own database and the system databases of MySQL and PostgreSQL
     * are refused in any case; a prefix that ends in a digit takes no name that starts with one (tools_sites
     * prefixJoinsDigits), so `c1` + `2wp` cannot take the name `c12wp` of client 12.
     */
    public function assertValidDatabaseName(string $fullName, string $prefix, string $type = 'mysql', ?string $name = null): void
    {
        $length = strlen($fullName) + ($type === 'mysql' ? substr_count($fullName, '_') : 0);
        $limit = $type === 'postgresql' ? 63 : 64;

        if ($length > $limit) {
            throw ValidationException::withMessages([
                'database_name' => "The database name '{$fullName}' (including the prefix '{$prefix}') must not exceed {$limit} characters"
                    .($type === 'mysql' ? ', each _ counting twice.' : '.'),
            ]);
        }

        if ($name !== null && self::prefixJoinsDigits($prefix, $name)) {
            throw ValidationException::withMessages([
                'database_name' => "The database name cannot start with a digit after the prefix '{$prefix}', which ends in one.",
            ]);
        }

        $connection = (string) config('database.default');
        $apiDbName = strtolower((string) config("database.connections.{$connection}.database", ''));
        $reserved = array_filter([$apiDbName, 'mysql', 'information_schema', 'performance_schema', 'sys', 'postgres', 'template0', 'template1']);

        if (in_array(strtolower($fullName), $reserved, true)) {
            throw ValidationException::withMessages([
                'database_name' => 'This database name is not allowed.',
            ]);
        }
    }

    /** ISPConfig 3.4 tools_sites::prefixJoinsDigits: the prefix ends in a digit and the name starts with one. */
    public static function prefixJoinsDigits(string $prefix, string $name): bool
    {
        return preg_match('/[0-9]$/', $prefix) === 1 && preg_match('/^[0-9]/', $name) === 1;
    }

    /**
     * Legacy per-server duplicate check.
     */
    public function assertUniquePerServer(string $fullName, int $serverId, ?int $excludeId = null): void
    {
        $exists = DB::table('web_database')
            ->where('database_name', $fullName)
            ->where('server_id', $serverId)
            ->when($excludeId !== null, fn ($q) => $q->where('database_id', '!=', $excludeId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'database_name' => "The database name '{$fullName}' already exists on this server.",
            ]);
        }
    }

    /**
     * Legacy PostgreSQL constraint: the rw and ro users must not be used
     * by another PostgreSQL database on the same server.
     *
     * @param  array<string, mixed>  $payload
     */
    public function assertPostgresUsersUnused(array $payload, int $serverId, ?int $excludeId = null): void
    {
        if (($payload['type'] ?? 'mysql') !== 'postgresql') {
            return;
        }

        $checks = [
            'database_user_id' => (int) ($payload['database_user_id'] ?? 0),
        ];

        $roUserId = (int) ($payload['database_ro_user_id'] ?? 0);
        if ($roUserId !== 0 && $roUserId !== $checks['database_user_id']) {
            $checks['database_ro_user_id'] = $roUserId;
        }

        foreach ($checks as $field => $userId) {
            if ($userId <= 0) {
                continue;
            }

            $inUse = DB::table('web_database')
                ->where('type', 'postgresql')
                ->where('server_id', $serverId)
                ->where(fn ($q) => $q->where('database_user_id', $userId)->orWhere('database_ro_user_id', $userId))
                ->when($excludeId !== null, fn ($q) => $q->where('database_id', '!=', $excludeId))
                ->exists();

            if ($inUse) {
                throw ValidationException::withMessages([
                    $field => 'This database user is already used by another PostgreSQL database on this server.',
                ]);
            }
        }
    }
}
