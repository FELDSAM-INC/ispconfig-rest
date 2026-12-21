<?php

namespace App\Support;

use App\Services\SitesConfigService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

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
     * loopback, 0, 255) and, without the domain module, in-addr.arpa, ip6.arpa and one label below them, or the
     * name of a primary or secondary zone of another owner, a name below it or above it.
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

        if ($this->usesDomainModule()) {
            return false;
        }

        if (preg_match('/^([^.]+\.)?(in-addr|ip6)\.arpa$/D', $name) === 1) {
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
     * Without the domain module, a client or reseller may not use the name of a website or child domain of another
     * owner, or a name below it (a leading *. is ignored on both sides).
     */
    public function websiteOfOtherOwner(AuthScope $scope, string $domain): bool
    {
        if ($scope->isAdmin || $this->usesDomainModule()) {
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
