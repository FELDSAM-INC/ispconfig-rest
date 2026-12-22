<?php

namespace App\Services;

use App\Extensions\Hooks;
use App\Http\Concerns\ResolvesClientOwnership;
use App\Models\WebDomain;
use App\Support\DomainOwnership;
use App\Support\IspContext;
use App\Support\LegacyCrypt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Web-domain provisioning, mirroring
 * source_code/interface/web/sites/web_vhost_domain_edit.php and
 * web_vhost_domain_del.php:
 *
 *  - derived fields on create (document_root from the server web config
 *    `website_path` template with [website_id]/[client_id]/id-hash
 *    placeholders, system_user=web{id}, system_group=client{client_id},
 *    allow_override / php_open_basedir / php_fpm_chroot / log_retention
 *    from server config, added_date/added_by) — computed BEFORE the
 *    datalog insert so daemons receive the complete record (spec FR-008);
 *  - the Let's Encrypt two-step create (datalog `i` with ssl=n, then a
 *    datalog `u` enabling ssl/ssl_letsencrypt — legacy
 *    _letsencrypt_on_insert);
 *  - config-dependent validations (SNI duplicate-cert check, nginx
 *    rewrite-rules whitelist, PHP-FPM pool inequality, server_php_id
 *    reset);
 *  - the delete cascade (children, ftp/shell/cron/webdav users, backups,
 *    folders + folder users deleted; databases DETACHED via
 *    parent_domain_id -> 0);
 *  - the /ssl subresource writes (ssl_action save/del, forced renew).
 *
 * All writes flow through DatalogService (constitution Principle II); the
 * create path inserts first and datalogs the completed record once,
 * exactly like legacy's LE insert path.
 */
class WebDomainService
{
    use ResolvesClientOwnership;

    public function __construct(
        protected DatalogService $datalog,
        protected SitesConfigService $config,
        protected IspContext $context,
        protected ClientLimitService $limits,
        protected WebPermissionService $permissions,
        protected Hooks $hooks,
    ) {}

    /**
     * Create a web domain with legacy-parity derived fields; returns the
     * fresh model. Must run inside a DB transaction.
     *
     * @param  array<string, mixed>  $payload  validated request payload
     * @param  int|null  $clientId  optional owning client (admin
     *                              "Client" select); resolved to
     *                              its sys_group and authorized
     *                              before the raw insert
     * @param  array<string, mixed>  $fields  extension fields (spec 058)
     */
    public function create(array $payload, ?int $clientId = null, array $fields = []): WebDomain
    {
        $domain = new WebDomain;
        $userProvidedAllowOverride = array_key_exists('allow_override', $payload);
        $userProvidedLogRetention = array_key_exists('log_retention', $payload);
        $userProvidedChroot = array_key_exists('php_fpm_chroot', $payload);
        $userProvidedBasedir = array_key_exists('php_open_basedir', $payload);

        if (isset($payload['stats_password']) && $payload['stats_password'] !== '') {
            $payload['stats_password'] = LegacyCrypt::hash($payload['stats_password']);
        }

        $domain->fill($payload);
        $record = $domain->getAttributes();

        $isChildVhost = in_array($record['type'], ['vhostsubdomain', 'vhostalias'], true);
        $parent = $isChildVhost ? $this->vhostRow((int) $record['parent_domain_id']) : null;

        if ($isChildVhost) {
            // Parent-derived fixed values (legacy: server, group and quota
            // always come from the parent for vhost children).
            $record['server_id'] = (int) $parent->server_id;
            $record['sys_groupid'] = (int) $parent->sys_groupid;
            $record['hd_quota'] = 0;
        }

        $serverId = (int) ($record['server_id'] ?? 0);

        // A vhost with an empty ip_address renders a broken <VirtualHost :80>
        // block and apache refuses to reload (verified live: ISPConfig writes
        // the vhost, the restart fails and the daemon auto-reverts). The
        // ISPConfig UI preselects the wildcard — mirror that: '*' for
        // vhosts, parent's address for vhost children.
        if (empty($record['ip_address'])) {
            $record['ip_address'] = $isChildVhost ? ($parent->ip_address ?: '*') : '*';
        }

        app(DomainOwnership::class)->assertWebsiteName($this->context->authScope(), (string) $record['domain']);
        $this->assertUniqueVhost($serverId, $record['ip_address'] ?? null, (string) $record['domain']);
        $this->runConfigDependentChecks($record, null);
        $record['server_php_id'] = $this->resolveServerPhpId($record);

        // System fields (BaseModel defaults are bypassed by the raw insert).
        $record['sys_userid'] = $record['sys_userid'] ?? $this->context->sysUserId();
        $record['sys_groupid'] = $record['sys_groupid'] ?? $this->context->sysGroupId();
        $record['sys_perm_user'] = $record['sys_perm_user'] ?? 'riud';
        $record['sys_perm_group'] = $record['sys_perm_group'] ?? 'riud';
        $record['sys_perm_other'] = $record['sys_perm_other'] ?? '';

        // Owning-client override (ISPConfig "Client" select). The raw insert
        // bypasses BaseModel::applySysFieldDefaults, so the same admin-any /
        // non-admin-in-scope-else-403 guard is enforced here explicitly, before
        // the limit check (which resolves the owning client from sys_groupid)
        // and the insert. A child vhost's group is later re-forced from its
        // parent, so this override only takes effect for top-level vhosts.
        if ($clientId !== null && ! $isChildVhost) {
            $record['sys_groupid'] = $this->resolveOwningClientGroup($clientId);
        }

        // The requested addresses, not the '*' default above.
        $this->assertWebsiteOptions(array_merge($record, [
            'ip_address' => $payload['ip_address'] ?? '',
            'ipv6_address' => $payload['ipv6_address'] ?? '',
            'parent_ip_address' => $parent->ip_address ?? null,
            'parent_ipv6_address' => $parent->ipv6_address ?? null,
        ]), null);

        // Spec 020: values a client or reseller save always stores (legacy
        // onSubmit plan flags, default PHP mode/version). Admin scopes: none.
        $record = array_merge($record, $this->permissions->forcedAttributes($this->context->authScope(), $record, [
            'is_create' => true,
            'type' => (string) $record['type'],
            'server_id' => $serverId,
            'owner_client_id' => (int) DB::table('sys_group')->where('groupid', (int) $record['sys_groupid'])->value('client_id'),
            'php_sent' => array_key_exists('php', $payload),
        ]));

        // Legacy Let's Encrypt two-step create: insert with both flags 'n'.
        $letsencryptOnInsert = ($record['ssl'] ?? 'n') === 'y' && ($record['ssl_letsencrypt'] ?? 'n') === 'y';
        if ($letsencryptOnInsert) {
            $record['ssl'] = 'n';
            $record['ssl_letsencrypt'] = 'n';
        }

        $webConfig = $this->config->serverConfig($serverId, 'web');
        $serverConfig = $this->config->serverConfig($serverId, 'server');

        // Pre-insert server defaults (legacy onAfterInsert values that do
        // not need the new id).
        $record['added_date'] = date('Y-m-d');
        $record['added_by'] = $this->context->username();
        if (! $userProvidedLogRetention) {
            $record['log_retention'] = ((int) ($serverConfig['log_retention'] ?? 0)) > 0
                ? (int) $serverConfig['log_retention']
                : 10;
        }
        if (! $userProvidedChroot && ! empty($webConfig['php_fpm_default_chroot'])) {
            $record['php_fpm_chroot'] = $webConfig['php_fpm_default_chroot'];
        }

        $domain->setRawAttributes($record);
        $this->hooks->runSaving($domain, $fields, 'create');
        $record = $domain->getAttributes();
        $this->runConfigDependentChecks($record, null);
        $this->assertOwningGroup((int) $record['sys_groupid']);

        // Client resource-limit enforcement (spec 012). WebDomainService
        // inserts web_domain via a raw query rather than BaseModel::save(), so
        // the count (limit_web_domain / _subdomain / _aliasdomain by type) and
        // quota-sum (limit_web_quota / _traffic_quota) chokepoint is invoked
        // explicitly here, before the insert — a denial throws 403 and writes
        // no datalog row. Admin scopes short-circuit inside the service.
        $domain->setAttribute('type', $record['type']);
        $domain->setAttribute('sys_groupid', $record['sys_groupid']);
        $domain->setAttribute('hd_quota', $record['hd_quota'] ?? -1);
        $domain->setAttribute('traffic_quota', $record['traffic_quota'] ?? -1);
        $this->limits->checkCreate($domain);
        $this->limits->checkQuotaSum($domain);

        // Locked-client guard (spec 019 FR-013) — also bypassed by the raw
        // insert, so invoked explicitly like the limit checks.
        app(LockedClientGuard::class)->check($domain, true);

        $id = (int) DB::table('web_domain')->insertGetId($record, 'domain_id');
        $domain->setAttribute('domain_id', $id);
        $this->hooks->runSaved($domain, $fields, 'create');

        // Derived provisioning fields (legacy onAfterInsert).
        if ($isChildVhost) {
            $documentRoot = (string) $parent->document_root;
            $webFolder = (string) ($record['web_folder'] ?? '');
            $basedir = (string) ($webConfig['php_open_basedir'] ?? '');
            $basedir = str_replace('[website_path]/web', $documentRoot.'/'.$webFolder, $basedir);
            $basedir = str_replace('[website_domain]/web', $record['domain'].'/'.$webFolder, $basedir);
            $basedir = str_replace('[website_path]', $documentRoot, $basedir);
            $basedir = str_replace('[website_domain]', (string) $record['domain'], $basedir);

            $derived = [
                'sys_groupid' => (int) $parent->sys_groupid,
                'system_user' => $parent->system_user,
                'system_group' => $parent->system_group,
                'document_root' => $documentRoot,
                'allow_override' => $parent->allow_override,
                'php_open_basedir' => $userProvidedBasedir ? $record['php_open_basedir'] : $basedir,
            ];
        } else {
            $clientId = (int) DB::table('sys_group')
                ->where('groupid', (int) $record['sys_groupid'])
                ->value('client_id');

            $documentRoot = $this->documentRoot($webConfig, $id, $clientId);

            $basedir = (string) ($webConfig['php_open_basedir'] ?? '');
            $basedir = str_replace('[website_path]', $documentRoot, $basedir);
            $basedir = str_replace('[website_domain]', (string) $record['domain'], $basedir);

            $derived = [
                'system_user' => 'web'.$id,
                'system_group' => 'client'.$clientId,
                'document_root' => $documentRoot,
                'php_open_basedir' => $userProvidedBasedir ? $record['php_open_basedir'] : $basedir,
            ];

            if (! $userProvidedAllowOverride && ($webConfig['htaccess_allow_override'] ?? '') !== '') {
                $derived['allow_override'] = $webConfig['htaccess_allow_override'];
            }
        }

        DB::table('web_domain')->where('domain_id', $id)->update($derived);

        // Datalog the COMPLETE record once (legacy datalogs the final row in
        // the LE path; spec FR-008 requires the derived values in the
        // payload for every create).
        $row = (array) DB::table('web_domain')->where('domain_id', $id)->first();
        $this->datalog->log('web_domain', 'domain_id', $id, 'i', [], $row);

        // Second step of the LE two-step create: a datalog update enabling
        // ssl + ssl_letsencrypt (legacy onAfterInsert).
        if ($letsencryptOnInsert) {
            DB::table('web_domain')->where('domain_id', $id)->update([
                'ssl' => 'y',
                'ssl_letsencrypt' => 'y',
            ]);
            $newRow = (array) DB::table('web_domain')->where('domain_id', $id)->first();
            $this->datalog->log('web_domain', 'domain_id', $id, 'u', $row, $newRow);
        }

        return WebDomain::query()->findOrFail($id);
    }

    /**
     * Update a web domain; immutable/preserved fields per legacy
     * onBeforeUpdate. Must run inside a DB transaction.
     *
     * @param  array<string, mixed>  $payload  validated request payload
     * @param  array<string, mixed>  $fields  extension fields (spec 058)
     */
    public function update(WebDomain $domain, array $payload, array $fields = []): WebDomain
    {
        // Preserved server-side (contract: system_user/system_group are not
        // writable; web_folder cannot be changed after creation — legacy
        // onSubmit restores it from the DB).
        unset($payload['web_folder']);

        if (isset($payload['stats_password']) && $payload['stats_password'] !== '') {
            $payload['stats_password'] = LegacyCrypt::hash($payload['stats_password']);
        }

        $domain->fill($payload);
        $record = $domain->getAttributes();

        if ($domain->isDirty('domain')) {
            app(DomainOwnership::class)->assertWebsiteName($this->context->authScope(), (string) $record['domain'], (string) $domain->getRawOriginal('domain'));

            // The child domains renamed with the website are names of their own: the same checks as a direct write.
            foreach ($this->childRenames((int) $domain->getKey(), (string) $domain->getRawOriginal('domain'), (string) $record['domain']) as $child) {
                app(DomainOwnership::class)->assertWebsiteName($this->context->authScope(), $child['to']);
                $this->assertUniqueVhost((int) $child['server_id'], $child['ip_address'], $child['to'], (int) $child['domain_id']);
            }
        }

        // Unique key check when domain/ip changed (contract: 409).
        if ($domain->isDirty('domain') || $domain->isDirty('ip_address')) {
            $this->assertUniqueVhost(
                (int) $record['server_id'],
                $record['ip_address'] ?? null,
                (string) $record['domain'],
                (int) $domain->getKey()
            );
        }

        if (in_array($record['type'] ?? 'vhost', ['vhostsubdomain', 'vhostalias'], true)) {
            $domain->setAttribute('hd_quota', 0);
        }

        $this->assertWebsiteOptions($domain->getAttributes(), $domain->getRawOriginal());
        $this->runConfigDependentChecks($domain->getAttributes(), (int) $domain->getKey());
        $domain->setAttribute('server_php_id', $this->resolveServerPhpId($domain->getAttributes()));

        // Spec 020: forced values of client and reseller saves.
        $attributes = $domain->getAttributes();
        $forced = $this->permissions->forcedAttributes($this->context->authScope(), $attributes, [
            'is_create' => false,
            'type' => (string) ($attributes['type'] ?? 'vhost'),
            'server_id' => (int) ($attributes['server_id'] ?? 0),
            'owner_client_id' => (int) DB::table('sys_group')->where('groupid', (int) ($attributes['sys_groupid'] ?? 0))->value('client_id'),
            'php_changed' => $domain->isDirty('php'),
            'current' => $domain->getRawOriginal(),
        ]);

        if ($forced !== []) {
            $domain->setRawAttributes(array_merge($attributes, $forced));
        }

        // Extensions adjust the final record (spec 058); the checks run again on what they set.
        $this->hooks->runSaving($domain, $fields, 'update');
        $ownerChanged = $domain->isDirty('sys_groupid');
        if ($ownerChanged) {
            $this->assertOwningGroup((int) $domain->getAttribute('sys_groupid'));
            $this->assertNoSharedDatabaseUsers((int) $domain->getKey());
            // The previous owner's user no longer matches (ISPConfig: the acting user).
            $domain->setAttribute('sys_userid', $this->context->authScope()->sysUserId);
        }
        $this->runConfigDependentChecks($domain->getAttributes(), (int) $domain->getKey());
        $domain->setAttribute('server_php_id', $this->resolveServerPhpId($domain->getAttributes()));
        $old = $domain->getRawOriginal();
        $this->applyUpdateDerivations($domain, $old, $ownerChanged);
        $domain->save();
        $this->updateDependentRecords($domain, $old);
        if ($ownerChanged) {
            $this->moveRecordsToOwner($domain, $old);
        }
        $this->hooks->runSaved($domain, $fields, 'update');

        return $domain->refresh();
    }

    /**
     * The values a website update derives before it is saved, so its datalog entry carries them (ISPConfig 3.4
     * sites_web_vhost_domain_plugin on_after_update):
     *
     *  - a website moved to another client gets the client's group, the document root of the server's
     *    `website_path` for the client, and its open_basedir paths below the old document root move along; the server
     *    then moves the files. Before, the files stayed in the previous client's group, readable for its websites;
     *  - a renamed website renames its SSL domain and the name in its open_basedir;
     *  - an empty AllowOverride gets the server's default, an empty open_basedir the server's template.
     *
     * @param  array<string, mixed>  $old  the stored row
     */
    private function applyUpdateDerivations(WebDomain $domain, array $old, bool $ownerChanged): void
    {
        if (! $domain->isDirty()) {
            return; // an update without changes writes nothing (legacy datalog suppression)
        }

        $attributes = $domain->getAttributes();
        $id = (int) $domain->getKey();
        $webConfig = $this->config->serverConfig((int) ($attributes['server_id'] ?? 0), 'web');
        $name = (string) ($attributes['domain'] ?? '');
        $oldName = (string) ($old['domain'] ?? '');
        $basedir = (string) ($attributes['php_open_basedir'] ?? '');

        if ($ownerChanged && ($attributes['type'] ?? 'vhost') === 'vhost') {
            $clientId = (int) DB::table('sys_group')->where('groupid', (int) $attributes['sys_groupid'])->value('client_id');
            $root = $this->documentRoot($webConfig, $id, $clientId);
            $domain->setAttribute('system_user', 'web'.$id);
            $domain->setAttribute('system_group', 'client'.$clientId);
            $domain->setAttribute('document_root', $root);
            if ($basedir !== '') {
                $basedir = $this->moveDocumentRootList($basedir, (string) ($old['document_root'] ?? ''), $root);
            }
        }

        if ($name !== '' && $oldName !== '' && $name !== $oldName) {
            $sslDomain = (string) ($attributes['ssl_domain'] ?? '');
            if ($sslDomain !== '') {
                $domain->setAttribute('ssl_domain', str_replace($oldName, $name, $sslDomain));
            }
            $basedir = str_replace($oldName, $name, $basedir);
        }

        if ($basedir === '') {
            $basedir = str_replace('[website_path]', (string) $domain->getAttribute('document_root'), (string) ($webConfig['php_open_basedir'] ?? ''));
            $basedir = str_replace('[website_domain]', $name, $basedir);
        }
        $domain->setAttribute('php_open_basedir', $basedir);

        if ((string) ($attributes['allow_override'] ?? '') === '' && ($webConfig['htaccess_allow_override'] ?? '') !== '') {
            $domain->setAttribute('allow_override', $webConfig['htaccess_allow_override']);
        }
    }

    /**
     * The records that follow a website update (ISPConfig 3.4 sites_web_vhost_domain_plugin and
     * web_vhost_domain_edit.php onAfterDatalogSave), datalogged after the website:
     *
     *  - a renamed website renames its subdomains, vhost subdomains and vhost aliases below the old name, and the
     *    traffic statistics move to the new names;
     *  - a changed backup interval or number of copies goes to the website's databases;
     *  - a changed address goes to its vhost subdomains and vhost aliases;
     *  - a changed PHP version writes the active shell users and the active cron jobs with placeholders again, so
     *    the server gives them the new PHP (#7123).
     *
     * @param  array<string, mixed>  $old  the row before the update
     */
    private function updateDependentRecords(WebDomain $domain, array $old): void
    {
        $id = (int) $domain->getKey();
        $new = $domain->getAttributes();
        $name = (string) ($new['domain'] ?? '');
        $oldName = (string) ($old['domain'] ?? '');

        if ($name !== '' && $oldName !== '' && $name !== $oldName) {
            $this->renameWebTraffic($oldName, $name, $id);
            foreach ($this->childRenames($id, $oldName, $name) as $child) {
                $this->datalog->updateRecord('web_domain', 'domain_id', $child['domain_id'], ['domain' => $child['to']]);
                $this->renameWebTraffic($child['from'], $child['to'], $child['domain_id']);
            }
        }

        $this->propagateBackupSettings($id, $old, $new);

        if ((string) ($new['ip_address'] ?? '') !== (string) ($old['ip_address'] ?? '')
            || (string) ($new['ipv6_address'] ?? '') !== (string) ($old['ipv6_address'] ?? '')) {
            $children = DB::table('web_domain')->whereIn('type', ['vhostsubdomain', 'vhostalias'])->where('parent_domain_id', $id)->pluck('domain_id');
            foreach ($children as $childId) {
                $this->datalog->updateRecord('web_domain', 'domain_id', (int) $childId, [
                    'ip_address' => $new['ip_address'] ?? null, 'ipv6_address' => $new['ipv6_address'] ?? null,
                ]);
            }
        }

        if ((int) ($new['server_php_id'] ?? 0) !== (int) ($old['server_php_id'] ?? 0)) {
            $crons = DB::table('cron')->where('parent_domain_id', $id)->where('active', 'y')->get(['id', 'command']);
            foreach ($crons as $cron) {
                if (preg_match('/([\{][a-zA-Z_\-0-9]+[\}]|[\[][a-zA-Z_\-0-9]+[\]])/', (string) $cron->command) === 1) {
                    $this->datalog->updateRecord('cron', 'id', (int) $cron->id, [], true);
                }
            }
            foreach (DB::table('shell_user')->where('parent_domain_id', $id)->where('active', 'y')->pluck('shell_user_id') as $shellId) {
                $this->datalog->updateRecord('shell_user', 'shell_user_id', (int) $shellId, [], true);
            }
        }
    }

    /**
     * A changed backup interval or number of copies of a website goes to its databases (ISPConfig 3.4
     * sites_web_vhost_domain_plugin), also from the backup settings endpoint.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function propagateBackupSettings(int $id, array $old, array $new): void
    {
        $backup = [];
        foreach (['backup_interval', 'backup_copies'] as $field) {
            if (array_key_exists($field, $new) && (string) $new[$field] !== (string) ($old[$field] ?? '')) {
                $backup[$field] = $field === 'backup_copies' ? (int) $new[$field] : $new[$field];
            }
        }
        if ($backup !== []) {
            foreach (DB::table('web_database')->where('parent_domain_id', $id)->pluck('database_id') as $databaseId) {
                $this->datalog->updateRecord('web_database', 'database_id', (int) $databaseId, $backup);
            }
        }
    }

    /**
     * The subdomains, vhost subdomains and vhost aliases of a website below its old name, with their new names.
     *
     * @return list<array{domain_id: int, server_id: int, ip_address: ?string, from: string, to: string}>
     */
    private function childRenames(int $id, string $old, string $new): array
    {
        if ($old === '' || $new === '' || $old === $new) {
            return [];
        }

        return DB::table('web_domain')->whereIn('type', ['subdomain', 'vhostsubdomain', 'vhostalias'])
            ->where('parent_domain_id', $id)->where('domain', 'like', '%.'.$old)->get(['domain_id', 'server_id', 'ip_address', 'domain'])
            ->map(fn (object $child): array => [
                'domain_id' => (int) $child->domain_id, 'server_id' => (int) $child->server_id,
                'ip_address' => $child->ip_address === null ? null : (string) $child->ip_address,
                'from' => (string) $child->domain, 'to' => substr((string) $child->domain, 0, -strlen($old)).$new,
            ])->values()->all();
    }

    /**
     * The traffic statistics of a renamed website go to its new name (ISPConfig 3.4 tools_sites::rename_web_traffic).
     * The statistics are kept by host name only: those of a name another website (on another server or address)
     * still has stay, and those of a name nobody has any more are not left for its next holder.
     */
    private function renameWebTraffic(string $old, string $new, int $id): void
    {
        if ($old === '' || $new === '' || $old === $new || ! Schema::hasTable('web_traffic')) {
            return;
        }

        $held = fn (string $name): bool => DB::table('web_domain')->where('domain', $name)->where('domain_id', '!=', $id)->exists();
        if ($held($old)) {
            return; // the other website keeps them
        }
        if ($held($new)) {
            DB::table('web_traffic')->where('hostname', $old)->delete(); // not merged into the other website's

            return;
        }
        DB::table('web_traffic')->where('hostname', $new)->delete();
        DB::table('web_traffic')->where('hostname', $old)->update(['hostname' => $new]);
    }

    /**
     * The document root of a website from the server's `website_path` (ISPConfig sites_web_vhost_domain_plugin).
     *
     * @param  array<string, mixed>  $webConfig
     */
    private function documentRoot(array $webConfig, int $websiteId, int $clientId): string
    {
        $root = (string) ($webConfig['website_path'] ?? '');
        $root = str_replace('[website_id]', (string) $websiteId, $root);
        foreach ([1, 2, 3, 4] as $level) {
            $root = str_replace("[website_idhash_{$level}]", $this->idHash($websiteId, $level), $root);
        }
        $root = str_replace('[client_id]', (string) $clientId, $root);
        foreach ([1, 2, 3, 4] as $level) {
            $root = str_replace("[client_idhash_{$level}]", $this->idHash($clientId, $level), $root);
        }

        return $root;
    }

    /** A path below the old document root moved below the new one, null when it is not below it (ISPConfig 3.4). */
    private function moveDocumentRoot(string $path, string $oldRoot, string $newRoot): ?string
    {
        if ($oldRoot === '' || str_contains('/'.$path.'/', '/../')) {
            return null;
        }

        return $path === $oldRoot || str_starts_with($path, $oldRoot.'/') ? $newRoot.substr($path, strlen($oldRoot)) : null;
    }

    /** Every path of a colon separated list that is below the old document root, moved below the new one. */
    private function moveDocumentRootList(string $paths, string $oldRoot, string $newRoot): string
    {
        return implode(':', array_map(fn (string $path): string => $this->moveDocumentRoot($path, $oldRoot, $newRoot) ?? $path, explode(':', $paths)));
    }

    /**
     * A website moved to another client takes its records along (ISPConfig 3.4
     * sites_web_vhost_domain_plugin::sites_web_vhost_domain_client_change): FTP,
     * WebDAV and shell users, cron jobs, protected folders and their users,
     * child domains, databases and their users get the website's owner, so the
     * previous owner keeps no access to them; the records of its vhost
     * subdomains and vhost aliases too. FTP and shell users get the website's
     * user, group and moved folder, cron jobs the cron type of the new owner,
     * and the vhost subdomains and aliases the website's document root, users
     * and open_basedir.
     *
     * @param  array<string, mixed>  $old  the website before the move
     */
    private function moveRecordsToOwner(WebDomain $domain, array $old): void
    {
        $owner = ['sys_userid' => (int) $domain->getAttribute('sys_userid'), 'sys_groupid' => (int) $domain->getAttribute('sys_groupid')];
        $sites = $this->siteFamily((int) $domain->getKey());
        $site = $domain->getAttributes();
        $root = (string) ($site['document_root'] ?? '');
        $oldRoot = (string) ($old['document_root'] ?? '');
        $webConfig = $this->config->serverConfig((int) ($site['server_id'] ?? 0), 'web');
        $limit = DB::table('sys_group')->join('client', 'client.client_id', '=', 'sys_group.client_id')
            ->where('sys_group.groupid', $owner['sys_groupid'])->value('client.limit_cron_type');
        $cronType = $limit === null || $limit === 'full' ? 'full' : 'chrooted';

        foreach (DB::table('ftp_user')->whereIn('parent_domain_id', $sites)->get(['ftp_user_id', 'dir']) as $row) {
            $this->datalog->updateRecord('ftp_user', 'ftp_user_id', (int) $row->ftp_user_id, $owner + [
                'uid' => $site['system_user'], 'gid' => $site['system_group'], 'dir' => $this->moveDocumentRoot((string) $row->dir, $oldRoot, $root) ?? $root,
            ]);
        }
        foreach (DB::table('shell_user')->whereIn('parent_domain_id', $sites)->get(['shell_user_id', 'dir']) as $row) {
            $this->datalog->updateRecord('shell_user', 'shell_user_id', (int) $row->shell_user_id, $owner + [
                'puser' => $site['system_user'], 'pgroup' => $site['system_group'], 'dir' => $this->moveDocumentRoot((string) $row->dir, $oldRoot, $root) ?? $root,
            ]);
        }
        foreach (DB::table('cron')->whereIn('parent_domain_id', $sites)->get(['id', 'type']) as $row) {
            $this->datalog->updateRecord('cron', 'id', (int) $row->id, $owner + ($row->type !== 'url' ? ['type' => $cronType] : []));
        }
        foreach (DB::table('web_domain')->whereIn('parent_domain_id', $sites)->where('domain_id', '!=', (int) $domain->getKey())->get(['domain_id', 'domain', 'type', 'web_folder']) as $row) {
            $columns = $owner;
            if (in_array($row->type, ['vhostsubdomain', 'vhostalias'], true)) {
                $basedir = str_replace('[website_path]/web', $root.'/'.$row->web_folder, (string) ($webConfig['php_open_basedir'] ?? ''));
                $basedir = str_replace('[website_domain]/web', $row->domain.'/'.$row->web_folder, $basedir);
                $basedir = str_replace('[website_path]', $root, $basedir);
                $columns += [
                    'document_root' => $root, 'php_open_basedir' => str_replace('[website_domain]', (string) $row->domain, $basedir),
                    'system_user' => $site['system_user'], 'system_group' => $site['system_group'],
                ];
            }
            $this->datalog->updateRecord('web_domain', 'domain_id', (int) $row->domain_id, $columns);
        }

        $children = ['webdav_user' => 'webdav_user_id', 'web_folder' => 'web_folder_id', 'web_database' => 'database_id'];
        foreach ($children as $table => $key) {
            foreach (DB::table($table)->whereIn('parent_domain_id', $sites)->pluck($key) as $childId) {
                $this->datalog->updateRecord($table, $key, (int) $childId, $owner);
            }
        }

        $folders = DB::table('web_folder')->whereIn('parent_domain_id', $sites)->pluck('web_folder_id');
        foreach (DB::table('web_folder_user')->whereIn('web_folder_id', $folders)->pluck('web_folder_user_id') as $userId) {
            $this->datalog->updateRecord('web_folder_user', 'web_folder_user_id', (int) $userId, $owner);
        }

        $databases = DB::table('web_database')->whereIn('parent_domain_id', $sites)->get(['database_user_id', 'database_ro_user_id']);
        $users = $databases->pluck('database_user_id')->merge($databases->pluck('database_ro_user_id'))
            ->map(fn ($userId): int => (int) $userId)->filter(fn (int $userId): bool => $userId > 0)->unique();
        foreach ($users as $userId) {
            $this->datalog->updateRecord('web_database_user', 'database_user_id', $userId, $owner);
        }
    }

    /**
     * The website and its vhost children.
     *
     * @return array<int, int>
     */
    private function siteFamily(int $id): array
    {
        return DB::table('web_domain')->where('parent_domain_id', $id)->pluck('domain_id')
            ->map(fn ($childId): int => (int) $childId)->prepend($id)->unique()->values()->all();
    }

    /**
     * A database user that also serves a database staying with the previous owner cannot move: the new owner would
     * control the other database's credential, and left behind it would give the previous owner the moved database.
     */
    private function assertNoSharedDatabaseUsers(int $id): void
    {
        $sites = $this->siteFamily($id);
        $databases = DB::table('web_database')->whereIn('parent_domain_id', $sites)->get(['database_user_id', 'database_ro_user_id']);
        $users = $databases->pluck('database_user_id')->merge($databases->pluck('database_ro_user_id'))
            ->map(fn ($userId): int => (int) $userId)->filter(fn (int $userId): bool => $userId > 0)->unique()->values()->all();

        $shared = $users !== [] && DB::table('web_database')
            ->whereNotIn('parent_domain_id', $sites)
            ->where(fn ($query) => $query->whereIn('database_user_id', $users)->orWhereIn('database_ro_user_id', $users))
            ->exists();

        if ($shared) {
            throw ValidationException::withMessages(['sys_groupid' => 'A database user of this website also serves a database of another website. Give the databases of this website their own users before moving it to another client.']);
        }
    }

    private function assertOwningGroup(int $groupId): void
    {
        $scope = $this->context->authScope();
        if (! $scope->isAdmin && ! in_array($groupId, $scope->groupIds, true)) {
            throw new AuthorizationException('You may not assign this resource to that client.');
        }
    }

    /**
     * Legacy delete cascade (web_vhost_domain_del.php::onBeforeDelete),
     * everything datalogged. For type=vhost: child domains, FTP users,
     * shell users, cron jobs, WebDAV users and backups are deleted and
     * databases are DETACHED (parent_domain_id -> 0). Protected folders
     * (+ their users) are deleted for every vhost type. Must run inside a
     * DB transaction.
     */
    public function deleteWithCascade(WebDomain $domain): void
    {
        $id = (int) $domain->getKey();

        if (($domain->getAttributes()['type'] ?? '') === 'vhost') {
            $children = DB::table('web_domain')
                ->where('parent_domain_id', $id)
                ->where('type', '!=', 'vhost')
                ->pluck('domain_id');
            foreach ($children as $childId) {
                $this->deleteFoldersAndTraffic((int) $childId);
                $this->datalog->deleteRecord('web_domain', 'domain_id', $childId);
                $this->hooks->runDeleted(WebDomain::class, (int) $childId);
            }

            foreach (DB::table('ftp_user')->where('parent_domain_id', $id)->pluck('ftp_user_id') as $ftpId) {
                $this->datalog->deleteRecord('ftp_user', 'ftp_user_id', $ftpId);
            }

            foreach (DB::table('shell_user')->where('parent_domain_id', $id)->pluck('shell_user_id') as $shellId) {
                $this->datalog->deleteRecord('shell_user', 'shell_user_id', $shellId);
            }

            foreach (DB::table('cron')->where('parent_domain_id', $id)->pluck('id') as $cronId) {
                $this->datalog->deleteRecord('cron', 'id', $cronId);
            }

            foreach (DB::table('webdav_user')->where('parent_domain_id', $id)->pluck('webdav_user_id') as $davId) {
                $this->datalog->deleteRecord('webdav_user', 'webdav_user_id', $davId);
            }

            foreach (DB::table('web_backup')->where('parent_domain_id', $id)->pluck('backup_id') as $backupId) {
                $this->datalog->deleteRecord('web_backup', 'backup_id', $backupId);
            }

            // Databases are detached, never deleted.
            foreach (DB::table('web_database')->where('parent_domain_id', $id)->pluck('database_id') as $dbId) {
                $this->datalog->updateRecord('web_database', 'database_id', $dbId, ['parent_domain_id' => 0]);
            }
        }

        $this->deleteFoldersAndTraffic($id);

        $domain->delete();
        $this->hooks->runDeleted(WebDomain::class, $id);
    }

    /**
     * The protected folders of a website or child domain with their users, and its traffic statistics, before the
     * record itself is deleted (ISPConfig 3.4 tools_sites::delete_web_domain_children). The statistics would otherwise
     * count for the next website of the same name.
     */
    public function deleteFoldersAndTraffic(int $id): void
    {
        $folders = DB::table('web_folder')->where('parent_domain_id', $id)->pluck('web_folder_id');
        foreach ($folders as $folderId) {
            foreach (DB::table('web_folder_user')->where('web_folder_id', $folderId)->pluck('web_folder_user_id') as $folderUserId) {
                $this->datalog->deleteRecord('web_folder_user', 'web_folder_user_id', $folderUserId);
            }
            $this->datalog->deleteRecord('web_folder', 'web_folder_id', $folderId);
        }

        // The statistics are kept by host name only: they stay while another website has the name.
        $name = (string) DB::table('web_domain')->where('domain_id', $id)->value('domain');
        if ($name !== '' && Schema::hasTable('web_traffic')
            && ! DB::table('web_domain')->where('domain', $name)->where('domain_id', '!=', $id)->exists()) {
            DB::table('web_traffic')->where('hostname', $name)->delete();
        }
    }

    /**
     * Store uploaded certificate material with ssl_action='save' (legacy
     * SSL tab save action; the server plugin installs the cert).
     *
     * @return array{ssl_cert: string, ssl_key: string, ssl_bundle: string, ssl_letsencrypt: bool}
     */
    public function saveSsl(WebDomain $domain, string $cert, string $key, ?string $bundle): array
    {
        $domain->forceFill([
            'ssl_cert' => $cert,
            'ssl_key' => $key,
            'ssl_bundle' => $bundle ?? '',
            'ssl_action' => 'save',
        ])->save();

        $attributes = $domain->getAttributes();

        return [
            'ssl_cert' => (string) $attributes['ssl_cert'],
            'ssl_key' => (string) $attributes['ssl_key'],
            'ssl_bundle' => (string) $attributes['ssl_bundle'],
            'ssl_letsencrypt' => ($attributes['ssl_letsencrypt'] ?? 'n') === 'y',
        ];
    }

    /**
     * Remove the certificate with ssl_action='del' (the server plugin
     * removes the installed cert asynchronously).
     */
    public function deleteSsl(WebDomain $domain): void
    {
        $domain->forceFill([
            'ssl_cert' => '',
            'ssl_key' => '',
            'ssl_bundle' => '',
            'ssl_action' => 'del',
        ])->save();
    }

    /**
     * Let's Encrypt renewal trigger: a forced no-change datalog update
     * (the resync mechanism) making the LE plugin re-evaluate the domain.
     */
    public function renewLetsEncrypt(WebDomain $domain): void
    {
        $domain->forceDatalog()->save();
    }

    /**
     * The options of a website are those ISPConfig 3.4 offers (custom_datasource web_domain_ips and
     * web_domain_directive_snippets, web_vhost_domain_edit.php ssl_domain_list); a stored value stays valid.
     *
     *  - IP addresses: IPv4 `*` when the server allows the wildcard, otherwise a virtual host address of the
     *    website's server, below the administrator one shared by all clients or assigned to the website's or the
     *    key's client; a vhost subdomain or alias also has its website's address. Before, any text reached the
     *    VirtualHost line of the web server.
     *  - Directive snippet: an active snippet for the server's web server that customers may see. Before, a key
     *    could choose a snippet the administrator kept for itself.
     *  - SSL domain (below the administrator): a name of the website, `www.` or `*.` before it, or a name of its
     *    child domains.
     *
     * @param  array<string, mixed>  $record  the website as it will be stored (create: the requested addresses)
     * @param  array<string, mixed>|null  $stored  the stored row on update
     */
    protected function assertWebsiteOptions(array $record, ?array $stored): void
    {
        $scope = $this->context->authScope();
        $serverId = (int) ($record['server_id'] ?? 0);
        $webConfig = $this->config->serverConfig($serverId, 'web');
        $unchanged = fn (string $field, string $value): bool => $stored !== null && $value === (string) ($stored[$field] ?? '');
        $errors = [];

        foreach (['ip_address' => 'IPv4', 'ipv6_address' => 'IPv6'] as $field => $type) {
            $value = trim((string) ($record[$field] ?? ''));
            if ($value === '' || $unchanged($field, $value)
                || ($value === '*' && $type === 'IPv4' && strtolower((string) ($webConfig['enable_ip_wildcard'] ?? 'y')) === 'y')) {
                continue;
            }

            $parent = $record['parent_'.$field] ?? (in_array($record['type'] ?? '', ['vhostsubdomain', 'vhostalias'], true)
                ? DB::table('web_domain')->where('domain_id', (int) ($record['parent_domain_id'] ?? 0))->value($field) : null);
            $addresses = DB::table('server_ip')->where('server_id', $serverId)->where('ip_type', $type)->where('virtualhost', 'y')->where('ip_address', $value);
            if (! $scope->isAdmin) {
                $owner = (int) DB::table('sys_group')->where('groupid', (int) ($record['sys_groupid'] ?? 0))->value('client_id');
                $addresses->whereIn('client_id', array_values(array_unique([0, $scope->clientId, $owner])));
            }

            if ($value !== (string) $parent && ! $addresses->exists()) {
                $errors[$field] = "The address {$value} is not an address of the website's server that this account may use.";
            }
        }

        $snippet = (int) ($record['directive_snippets_id'] ?? 0);
        if ($snippet !== 0 && ! $unchanged('directive_snippets_id', (string) $snippet)
            && ! DB::table('directive_snippets')->where('directive_snippets_id', $snippet)->where('customer_viewable', 'y')
                ->where('active', 'y')->where('type', (string) ($webConfig['server_type'] ?? 'apache'))->exists()) {
            $errors['directive_snippets_id'] = 'The directive snippet is not available for this website.';
        }

        $sslDomain = (string) ($record['ssl_domain'] ?? '');
        if (! $scope->isAdmin && $sslDomain !== '' && ! $unchanged('ssl_domain', $sslDomain)
            && ! in_array($sslDomain, $this->sslDomainNames($record, $stored), true)) {
            $errors['ssl_domain'] = 'The SSL domain must be a name of the website.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(array_map(fn (string $message): array => [$message], $errors));
        }
    }

    /**
     * The names a website's certificate can be issued for (ISPConfig ssl_domain_list): the website and its alias
     * domains with `www.` and `*.` before them, its subdomains as they are.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>|null  $stored
     * @return list<string>
     */
    protected function sslDomainNames(array $record, ?array $stored): array
    {
        $rows = [(object) ['domain' => (string) ($record['domain'] ?? ''), 'type' => (string) ($record['type'] ?? 'vhost')]];
        if ($stored !== null && isset($stored['domain_id'])) {
            $rows = array_merge($rows, DB::table('web_domain')->where('parent_domain_id', (int) $stored['domain_id'])->get(['domain', 'type'])->all());
        }

        $names = [];
        foreach ($rows as $row) {
            $names = in_array($row->type, ['subdomain', 'vhostsubdomain'], true)
                ? [...$names, (string) $row->domain]
                : [...$names, (string) $row->domain, 'www.'.$row->domain, '*.'.$row->domain];
        }

        return $names;
    }

    /**
     * Reject a create/update that collides with the web_domain unique key
     * (server_id, ip_address, domain) — contract 409.
     */
    protected function assertUniqueVhost(int $serverId, ?string $ipAddress, string $domain, ?int $excludeId = null): void
    {
        $query = DB::table('web_domain')
            ->where('server_id', $serverId)
            ->where('domain', $domain);

        $ipAddress === null || $ipAddress === ''
            ? $query->where(fn ($q) => $q->whereNull('ip_address')->orWhere('ip_address', ''))
            : $query->where('ip_address', $ipAddress);

        if ($excludeId !== null) {
            $query->where('domain_id', '!=', $excludeId);
        }

        if ($query->exists()) {
            throw new ConflictHttpException(
                "The domain '{$domain}' already exists on this server/IP combination."
            );
        }
    }

    /**
     * Server-config-dependent legacy validations shared by create and
     * update (web_vhost_domain_edit.php::onSubmit):
     *
     *  - SNI duplicate-cert check when the server web config has SNI
     *    disabled;
     *  - nginx rewrite_rules line whitelist (nginx servers only);
     *  - PHP-FPM dynamic pool inequality.
     *
     * @param  array<string, mixed>  $record  merged raw attributes
     */
    protected function runConfigDependentChecks(array $record, ?int $excludeId): void
    {
        $serverId = (int) ($record['server_id'] ?? 0);
        $webConfig = $this->config->serverConfig($serverId, 'web');

        // SNI: only one ssl=y domain per IP when SNI is disabled.
        if (($record['ssl'] ?? 'n') === 'y' && ($webConfig['enable_sni'] ?? '') !== 'y') {
            $existing = DB::table('web_domain')
                ->where('ssl', 'y')
                ->where('ip_address', $record['ip_address'] ?? null)
                ->when($excludeId !== null, fn ($q) => $q->where('domain_id', '!=', $excludeId))
                ->count();

            if ($existing > 0) {
                throw ValidationException::withMessages([
                    'ssl' => 'SNI is disabled on this server: only one SSL-enabled domain is allowed per IP address.',
                ]);
            }
        }

        // nginx rewrite rules whitelist.
        if (($webConfig['server_type'] ?? '') === 'nginx'
            && isset($record['rewrite_rules']) && trim((string) $record['rewrite_rules']) !== ''
            && ! WebDomain::validateRewriteRules((string) $record['rewrite_rules'])) {
            throw ValidationException::withMessages([
                'rewrite_rules' => 'Invalid rewrite rules.',
            ]);
        }

        // PHP-FPM dynamic pool inequality: max_children >= max_spare >=
        // start >= min_spare > 0.
        if (($record['pm'] ?? '') === 'dynamic') {
            $maxChildren = (int) ($record['pm_max_children'] ?? 0);
            $maxSpare = (int) ($record['pm_max_spare_servers'] ?? 0);
            $start = (int) ($record['pm_start_servers'] ?? 0);
            $minSpare = (int) ($record['pm_min_spare_servers'] ?? 0);

            if (! ($maxChildren >= $maxSpare && $maxSpare >= $start && $start >= $minSpare && $minSpare > 0)) {
                throw ValidationException::withMessages([
                    'pm_max_children' => 'PHP-FPM dynamic pool sizes must satisfy pm_max_children >= pm_max_spare_servers >= pm_start_servers >= pm_min_spare_servers > 0.',
                ]);
            }
        }

    }

    /**
     * Custom PHP versions (server_php_id) only exist for php-fpm /
     * fast-cgi — every other mode resets the value to 0 (legacy
     * onSubmit:1284-1304).
     *
     * @param  array<string, mixed>  $record  merged raw attributes
     */
    protected function resolveServerPhpId(array $record): int
    {
        if (! empty($record['server_php_id'])
            && ! in_array($record['php'] ?? '', ['php-fpm', 'fast-cgi'], true)) {
            return 0;
        }

        return (int) ($record['server_php_id'] ?? 0);
    }

    /**
     * Fetch a vhost row for parent derivation.
     */
    protected function vhostRow(int $domainId): object
    {
        $row = DB::table('web_domain')->where('domain_id', $domainId)->first();

        if ($row === null) {
            throw ValidationException::withMessages([
                'parent_domain_id' => 'The parent web domain does not exist.',
            ]);
        }

        return $row;
    }

    /**
     * Port of web_vhost_domain_edit.php::id_hash — decimal digits of the
     * id joined with '/' for the [*_idhash_N] docroot placeholders.
     */
    protected function idHash(int $id, int $levels): string
    {
        $hash = ''.$id % 10;
        $id = intdiv($id, 10);
        $levels--;

        while ($levels > 0) {
            $hash .= '/'.$id % 10;
            $id = intdiv($id, 10);
            $levels--;
        }

        return $hash;
    }
}
