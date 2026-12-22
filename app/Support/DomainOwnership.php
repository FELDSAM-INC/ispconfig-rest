<?php

namespace App\Support;

use App\Services\SitesConfigService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which names belong to the acting client (ISPConfig 3.4 parity), for the checks that keep a client or reseller from
 * claiming the domain of another customer:
 *
 *  - ownsNameOrParent(): mail transports (validate_mail_transport.inc.php validate_own_domain);
 *  - zoneOfOtherOwner(): DNS zones (validate_dns.inc.php zone_of_other_owner);
 *  - websiteOfOtherOwner(), isServerHostname(): websites (validate_domain.inc.php _below_other_owner,
 *    _is_server_hostname).
 *
 * Admin scopes are never restricted. ISPConfig compares names with SQL string functions; the queries here compare
 * whole names and LIKE patterns, which give the same result on MySQL and on the SQLite of the tests.
 */
class DomainOwnership
{
    public const ZONE_OF_OTHER_OWNER = 'This zone name is reserved for the server or belongs to another customer (a zone with this name, above or below it exists).';

    public const WEBSITE_OF_OTHER_OWNER = 'This name belongs to a website of another customer or is below it.';

    public const SERVER_HOSTNAME = 'Only the administrator can use the host name of a server for a website.';

    /** ISPConfig 3.4 validate_domain::_regex_validate: labels of word characters and hyphens, no empty label. */
    public const WEBSITE_NAME = '/^(?=.{1,255}$)(\*\.)?([\w\-]+\.)+[a-zA-Z0-9\-]{2,63}$/D';

    public const NAME_OF_OTHER_OWNER = 'This domain, a name above it or below it is used by another customer.';

    /** Website types whose name a client owns (validate_own_domain). */
    public const WEBSITE_TYPES = ['vhost', 'alias', 'subdomain', 'vhostsubdomain', 'vhostalias'];

    public function __construct(protected SitesConfigService $config) {}

    /**
     * The name and every parent name: a.b.example.com, b.example.com, example.com, com.
     *
     * @return array<int, string>
     */
    public static function withParents(string $name): array
    {
        $labels = explode('.', strtolower(trim($name, '.')));
        $names = [];

        while ($labels !== [] && $labels !== ['']) {
            $names[] = implode('.', $labels);
            array_shift($labels);
        }

        return $names;
    }

    /** sys_ini [domains] use_domain_module: the domain module decides which names a client may use. */
    public function usesDomainModule(): bool
    {
        return ($this->config->globalConfig('domains')['use_domain_module'] ?? 'n') === 'y';
    }

    /**
     * The name or a parent name is a mail domain, website or DNS zone of the scope's groups (with the domain module
     * also one of its client domains). A wildcard (*.) in a website name is ignored.
     */
    public function ownsNameOrParent(AuthScope $scope, string $name): bool
    {
        if ($scope->isAdmin) {
            return true;
        }

        $names = self::withParents($name);

        if ($names === [] || $scope->groupIds === []) {
            return false;
        }

        $queries = [
            DB::table('mail_domain')->whereIn('domain', $names),
            DB::table('web_domain')->whereIn('type', self::WEBSITE_TYPES)
                ->where(fn (Builder $query) => $query->whereIn('domain', $names)->orWhereIn('domain', $this->wildcards($names))),
            DB::table('dns_soa')->whereIn('origin', $this->origins($names)),
        ];

        if ($this->usesDomainModule()) {
            $queries[] = DB::table('domain')->whereIn('domain', $names);
        }

        foreach ($queries as $query) {
            if ($query->whereIn('sys_groupid', $scope->groupIds)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * A client or reseller may not use the zones the distributions define for the server itself (localhost,
     * loopback, 0, 255), without the domain module in-addr.arpa, ip6.arpa and one label below them, and the name of
     * a primary or secondary zone of another owner, a name below it or above it (ISPConfig skips this last check with
     * the domain module, whose form offers only the user's own domains; the API takes any name).
     */
    public function zoneOfOtherOwner(AuthScope $scope, string $origin): bool
    {
        if ($scope->isAdmin) {
            return false;
        }

        $name = strtolower(trim($origin, '.'));

        if (preg_match('/^(localhost(\.localdomain)?|(.+\.)?(0|127|255)\.in-addr\.arpa|1(\.0){31}\.ip6\.arpa)$/D', $name) === 1) {
            return true;
        }

        // ISPConfig leaves the rest to the domain module, whose form offers only the user's domains; the API takes any
        // name, so the zones of other owners stay refused with the domain module too.
        if (! $this->usesDomainModule() && preg_match('/^([^.]+\.)?(in-addr|ip6)\.arpa$/D', $name) === 1) {
            return true;
        }

        foreach (['dns_soa', 'dns_slave'] as $table) {
            $other = $this->notInGroups(DB::table($table), $scope)
                ->where(fn (Builder $query) => $query
                    ->whereIn('origin', $this->origins(self::withParents($name)))
                    ->orWhereRaw("LOWER(origin) LIKE ? ESCAPE '!'", ['%.'.$this->likeEscape($name).'.']))
                ->exists();

            if ($other) {
                return true;
            }
        }

        return false;
    }

    /**
     * A client or reseller may not use the name of a website or child domain of another owner, or a name below it
     * (a leading *. is ignored on both sides). ISPConfig skips this with the domain module, whose form offers only
     * the user's own domains; the API takes any name, so it checks with the domain module too.
     */
    public function websiteOfOtherOwner(AuthScope $scope, string $domain): bool
    {
        if ($scope->isAdmin) {
            return false;
        }

        $names = self::withParents(preg_replace('/^\*\./', '', $domain) ?? $domain);

        return $names !== [] && $this->notInGroups(DB::table('web_domain'), $scope)
            ->where(fn (Builder $query) => $query->whereIn('domain', $names)->orWhereIn('domain', $this->wildcards($names)))
            ->exists();
    }

    /** Only the admin may use the host name of a server: the certificate of that name is the server's own. */
    public function isServerHostname(AuthScope $scope, string $domain): bool
    {
        if ($scope->isAdmin) {
            return false;
        }

        $name = strtolower(preg_replace('/^\*\./', '', $domain) ?? $domain);

        foreach (DB::table('server')->get(['server_id', 'server_name']) as $server) {
            $hostname = strtolower((string) ($this->config->serverConfig((int) $server->server_id, 'server')['hostname'] ?? ''));

            if ($name === strtolower((string) $server->server_name) || ($hostname !== '' && $name === $hostname)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The checks ISPConfig 3.4 makes on a new or changed website, alias or subdomain name: the name format and the
     * domain blacklist for every key, and for a client or reseller not the name of another owner's website or below
     * it, not a server's host name. A record keeps the name it has. Throws a 422 on $field.
     */
    public function assertWebsiteName(AuthScope $scope, string $domain, ?string $stored = null, string $field = 'domain'): void
    {
        if ($stored !== null && strtolower($stored) === strtolower($domain)) {
            return;
        }

        if (preg_match(self::WEBSITE_NAME, $domain) !== 1) {
            throw ValidationException::withMessages([$field => 'The domain must be a valid domain name.']);
        }

        $entry = app(DomainBlacklist::class)->entryFor($domain);

        if ($entry !== null) {
            throw ValidationException::withMessages([$field => DomainBlacklist::message($domain, $entry)]);
        }

        if ($this->websiteOfOtherOwner($scope, $domain)) {
            throw ValidationException::withMessages([$field => self::WEBSITE_OF_OTHER_OWNER]);
        }

        if ($this->isServerHostname($scope, $domain)) {
            throw ValidationException::withMessages([$field => self::SERVER_HOSTNAME]);
        }
    }

    /**
     * ISPConfig 3.4 domain_edit.php nameOfOtherOwner and shared_reverse_zone: below the admin, a domain of the domain
     * module may not be the name of a client domain, mail domain, website, primary or secondary zone of another
     * owner, a name below it or above it, nor in-addr.arpa, ip6.arpa and one label below them. Without $above, names
     * above it (a subdomain of this name used by another owner) are allowed.
     */
    public function nameOfOtherOwner(AuthScope $scope, string $domain, bool $above = true): bool
    {
        if ($scope->isAdmin) {
            return false;
        }

        $name = strtolower(trim($domain, '.'));

        if ($name === '' || preg_match('/^([^.]+\.)?(in-addr|ip6)\.arpa$/D', $name) === 1) {
            return true;
        }

        $names = self::withParents($name);
        $above = $above ? '%.'.$this->likeEscape($name) : "\0";
        $checks = [
            'domain' => fn (Builder $query) => $query->whereIn('domain', $names)->orWhereRaw("LOWER(domain) LIKE ? ESCAPE '!'", [$above]),
            'mail_domain' => fn (Builder $query) => $query->whereIn('domain', $names)->orWhereRaw("LOWER(domain) LIKE ? ESCAPE '!'", [$above]),
            'web_domain' => fn (Builder $query) => $query->whereIn('domain', $names)->orWhereIn('domain', $this->wildcards($names))
                ->orWhereRaw("LOWER(domain) LIKE ? ESCAPE '!'", [$above]),
            'dns_soa' => fn (Builder $query) => $query->whereIn('origin', $this->origins($names))->orWhereRaw("LOWER(origin) LIKE ? ESCAPE '!'", [$above.'.']),
            'dns_slave' => fn (Builder $query) => $query->whereIn('origin', $this->origins($names))->orWhereRaw("LOWER(origin) LIKE ? ESCAPE '!'", [$above.'.']),
        ];

        foreach ($checks as $table => $match) {
            if ($this->notInGroups(DB::table($table), $scope)->where($match)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Rows of other owners: ISPConfig's sys_groupid NOT IN (groups of the user). */
    protected function notInGroups(Builder $query, AuthScope $scope): Builder
    {
        return $scope->groupIds === [] ? $query : $query->whereNotIn('sys_groupid', $scope->groupIds);
    }

    /**
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    protected function wildcards(array $names): array
    {
        return array_map(fn (string $name): string => '*.'.$name, $names);
    }

    /**
     * Zone origins are stored with a trailing dot.
     *
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    protected function origins(array $names): array
    {
        return array_merge(array_map(fn (string $name): string => $name.'.', $names), $names);
    }

    protected function likeEscape(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
