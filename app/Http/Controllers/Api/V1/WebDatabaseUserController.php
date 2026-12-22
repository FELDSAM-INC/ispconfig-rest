<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ProblemConflictException;
use App\Extensions\Hooks;
use App\Http\Concerns\HandlesListQuery;
use App\Http\Concerns\ResolvesClientOwnership;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreWebDatabaseUserRequest;
use App\Http\Requests\UpdateWebDatabaseUserRequest;
use App\Models\WebDatabaseUser;
use App\Services\DatabaseProvisioningService;
use App\Services\SitesConfigService;
use App\Services\WebDatabaseUserUsageService;
use App\Support\IspContext;
use App\Support\LegacyCrypt;
use App\Support\ProblemType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Database Users (contract: api/modules/sites/database-users.yaml;
 * legacy: database_user_edit.php). Usernames are stored prefixed
 * (dbuser_prefix, prefixed name capped at 32 chars); server_id is forced
 * to 0 ("we need this on all servers"); the plaintext password populates
 * the MySQL PASSWORD()-style, SHA2 and PostgreSQL hash columns.
 */
class WebDatabaseUserController extends Controller
{
    use HandlesListQuery;
    use ResolvesClientOwnership;

    public function __construct(
        protected SitesConfigService $config,
        protected IspContext $context,
        protected WebDatabaseUserUsageService $usage,
    ) {}

    /**
     * GET /sites/database-users — `search` matches the stored (full)
     * username.
     */
    public function index(Request $request): JsonResponse
    {
        $query = WebDatabaseUser::query();

        if (is_string($search = $request->query('search')) && $search !== '') {
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $search);
            $query->where('database_user', 'like', '%'.$escaped.'%');
        }

        $result = $this->listQuery(
            $query,
            $request,
            sortable: ['database_user_id', 'database_user', 'server_id'],
            defaultSort: 'database_user',
            filters: [
                'client_id' => 'owning_client',
            ],
            extra: ['search'],
        );

        // Spec 039: one grouped query for the whole page, never one per row.
        $items = $result['data'] instanceof Collection ? $result['data']->all() : $result['data'];
        $counts = $this->usage->countsFor(array_map(
            static fn ($user): int => $user instanceof WebDatabaseUser ? (int) $user->getKey() : 0,
            $items
        ));

        foreach ($items as $user) {
            if ($user instanceof WebDatabaseUser) {
                $user->databasesInUse = $counts[(int) $user->getKey()] ?? 0;
            }
        }

        return response()->json($result);
    }

    /**
     * GET /sites/database-users/{id}.
     */
    public function show(WebDatabaseUser $webDatabaseUser): JsonResponse
    {
        $webDatabaseUser->databasesInUse = $this->usage->countFor((int) $webDatabaseUser->getKey());

        return response()->json($webDatabaseUser);
    }

    /**
     * POST /sites/database-users — 201; datalog `i` with the prefixed
     * username, server_id 0 and the three hash columns populated.
     */
    public function store(StoreWebDatabaseUserRequest $request): JsonResponse
    {
        $payload = $request->payload();

        // Prefix placeholders resolve against the record's own group: the
        // client this user is being created FOR (legacy: the form's
        // selected client_group_id) when one is given, otherwise the
        // acting context — this resource has no parent_domain_id to carry
        // that group the way the other sites/* controllers do.
        $sysGroupId = $request->filled('client_id')
            ? $this->resolveOwningClientGroup($request->integer('client_id'))
            : $this->context->sysGroupId();

        $prefix = $this->config->sitesPrefix('dbuser_prefix', [
            'sys_groupid' => $sysGroupId,
        ]);
        $fullUsername = $prefix.$payload['database_user'];
        $this->assertPrefixedLength($fullUsername, $prefix);
        $this->assertNotBlacklisted($fullUsername);
        $this->assertPrefixKeepsDigits($prefix, $payload['database_user']);

        $user = new WebDatabaseUser;
        $user->forceFill([
            'database_user' => $fullUsername,
            'database_user_prefix' => $prefix,
            ...$this->passwordHashes($payload['database_password']),
        ]);

        if ($request->filled('client_id')) {
            $user->setAttribute('sys_groupid', $sysGroupId);
        }

        DB::transaction(function () use ($user): void {
            $user->save();
        });

        return response()->json($user->refresh(), 201);
    }

    /**
     * PUT /sites/database-users/{id} — 200; the stored username keeps its
     * original prefix; a changed password re-populates all hash columns.
     */
    public function update(UpdateWebDatabaseUserRequest $request, WebDatabaseUser $webDatabaseUser): JsonResponse
    {
        app(Hooks::class)->runGuards($webDatabaseUser, 'update');
        $payload = $request->payload();
        $attributes = $webDatabaseUser->getAttributes();

        if (array_key_exists('database_user', $payload)) {
            $prefix = (string) ($attributes['database_user_prefix'] ?? '');
            $fullUsername = $prefix.$payload['database_user'];
            $this->assertPrefixedLength($fullUsername, $prefix);
            $this->assertNotBlacklisted($fullUsername);
            if ($fullUsername !== (string) ($attributes['database_user'] ?? '')) {
                $this->assertPrefixKeepsDigits($prefix, $payload['database_user']);
            }

            $webDatabaseUser->forceFill(['database_user' => $fullUsername]);
        }

        if (! empty($payload['database_password'])) {
            $webDatabaseUser->forceFill($this->passwordHashes($payload['database_password']));
        }

        DB::transaction(function () use ($webDatabaseUser): void {
            app(Hooks::class)->runGuards($webDatabaseUser, 'update');
            $webDatabaseUser->save();
        });

        return response()->json($webDatabaseUser->refresh());
    }

    /**
     * DELETE /sites/database-users/{id} — 204; datalog `d`.
     */
    public function destroy(WebDatabaseUser $webDatabaseUser): Response
    {
        // Spec 039 / legacy database_user_del.php::onBeforeDelete(): a user a
        // database still references cannot be deleted — deleting it would
        // leave that database without credentials. This protects data, not
        // permissions, so administrator keys are refused as well.
        if ($this->usage->countFor((int) $webDatabaseUser->getKey()) > 0) {
            throw new ProblemConflictException(
                'The user cannot be deleted. It is still being used by a database.',
                ProblemType::RESOURCE_IN_USE
            );
        }

        DB::transaction(function () use ($webDatabaseUser): void {
            $webDatabaseUser->delete();
        });

        return response()->noContent();
    }

    /**
     * The legacy hash trio derived from one plaintext (tform encryption
     * MYSQL / MYSQLSHA2 / POSTGRESHA256).
     *
     * @return array<string, string>
     */
    protected function passwordHashes(string $plaintext): array
    {
        return [
            'database_password' => LegacyCrypt::mysqlPassword($plaintext),
            'database_password_sha2' => LegacyCrypt::mysqlSha2Password($plaintext),
            'database_password_postgres' => LegacyCrypt::postgresScramSha256($plaintext),
        ];
    }

    /**
     * Legacy database_user_error_len: the PREFIXED name is capped at 32
     * characters (MySQL user limit).
     */
    protected function assertPrefixedLength(string $fullUsername, string $prefix): void
    {
        if (strlen($fullUsername) > 32) {
            throw ValidationException::withMessages([
                'database_user' => "The database username '{$fullUsername}' (including the prefix '{$prefix}') must not exceed 32 characters.",
            ]);
        }
    }

    /**
     * ISPConfig 3.4 database_user_edit.php: a prefix that ends in a digit takes no name that starts with one, so
     * `c1` + `2admin` cannot take the user name `c12admin` of client 12.
     */
    protected function assertPrefixKeepsDigits(string $prefix, string $name): void
    {
        if (DatabaseProvisioningService::prefixJoinsDigits($prefix, $name)) {
            throw ValidationException::withMessages([
                'database_user' => "The database username cannot start with a digit after the prefix '{$prefix}', which ends in one.",
            ]);
        }
    }

    /**
     * Legacy blacklist: the control panel's own DB user, mysql, root.
     */
    protected function assertNotBlacklisted(string $fullUsername): void
    {
        $connection = (string) config('database.default');
        $apiDbUser = (string) config("database.connections.{$connection}.username", '');

        $blacklist = array_filter([$apiDbUser, 'mysql', 'root']);

        if (in_array($fullUsername, $blacklist, true)) {
            throw ValidationException::withMessages([
                'database_user' => 'This database username is not allowed.',
            ]);
        }
    }
}
