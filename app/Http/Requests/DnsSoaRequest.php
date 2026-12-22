<?php

namespace App\Http\Requests;

use App\Models\DnsSoa;
use App\Services\DnssecStatusService;
use App\Support\DomainBlacklist;
use App\Support\DomainOwnership;
use App\Support\IspContext;
use App\Support\ProblemType;
use App\Support\ProblemTypeCollector;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

/**
 * Shared behavior for DNS zone writes, mirroring the legacy form
 * (source_code/interface/web/dns/form/dns_soa.tform.php and
 * dns_soa_edit.php::onSubmit()):
 *
 *  - origin/ns/mbox are IDN-encoded, lowercased and dot-terminated;
 *    '@' in mbox is replaced with '.' (legacy SAVE filters + onSubmit);
 *  - xfer/also_notify have all whitespace stripped and are validated as
 *    comma-separated IPs (legacy validate_dns::validate_ip — 'any' is
 *    allowed for xfer, never for also_notify);
 *  - a same-named secondary zone on the same server is rejected
 *    (legacy onSubmit's dns_slave collision check);
 *  - the boolean flags accept true/false as well as legacy 'Y'/'N' strings.
 *
 * `serial` is server-managed and never validated: client-sent values are
 * ignored (contract).
 */
abstract class DnsSoaRequest extends FormRequest
{
    /**
     * Authentication happens in the api.key middleware; per-record
     * sys_perm_* enforcement is out of scope (spec 002 assumption).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize input before validation (legacy SAVE filters + onSubmit).
     */
    protected function prepareForValidation(): void
    {
        $input = [];

        foreach (['origin', 'ns', 'mbox'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));

                // Legacy IDNTOASCII + TOLOWER filters.
                if ($value !== '' && function_exists('idn_to_ascii')) {
                    $ascii = idn_to_ascii($value);
                    if ($ascii !== false) {
                        $value = $ascii;
                    }
                }

                $value = strtolower($value);

                // Legacy onSubmit: replace '@' in mbox with '.'.
                if ($field === 'mbox' && str_contains($value, '@')) {
                    $value = str_replace('@', '.', $value);
                }

                // Legacy onSubmit: origin, ns and mbox are dot-terminated.
                if ($value !== '' && ! str_ends_with($value, '.')) {
                    $value .= '.';
                }

                $input[$field] = $value;
            }
        }

        // Legacy onSubmit strips all whitespace from the IP lists.
        foreach (['xfer', 'also_notify'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $input[$field] = preg_replace('/\s+/', '', $this->input($field));
            }
        }

        foreach (['active', 'dnssec_wanted'] as $flag) {
            if ($this->has($flag) && is_string($this->input($flag))) {
                $value = filter_var($this->input($flag), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                if ($value === null) {
                    $value = match (strtolower($this->input($flag))) {
                        'y' => true,
                        'n' => false,
                        default => $this->input($flag), // left invalid -> boolean rule fails
                    };
                }

                $input[$flag] = $value;
            }
        }

        if ($input !== []) {
            $this->merge($input);
        }
    }

    /**
     * Legacy onSubmit: "Check if a secondary zone with the same name already
     * exists" — a dns_slave row with the same origin + server refuses the
     * zone (422, distinct from the dns_soa origin UNIQUE which is a 409).
     */
    public function after(): array
    {
        return [
            // Spec 033: update_acl is administrator-only — legacy
            // dns_soa.tform.php:344 removes the field from the form for
            // non-admins, so a posted value is silently ignored. The API
            // refuses instead, except when the submitted value equals the
            // stored one (as spec 016 does for server_id).
            function (Validator $validator): void {
                if (! $this->exists('update_acl') || app(IspContext::class)->authScope()->isAdmin) {
                    return;
                }

                $current = $this->currentZone()?->getRawOriginal() ?? [];

                if ((string) ($this->input('update_acl') ?? '') === (string) ($current['update_acl'] ?? '')) {
                    return;
                }

                app(ProblemTypeCollector::class)->tag('update_acl', ProblemType::FEATURE_NOT_ALLOWED);
                $validator->errors()->add('update_acl', 'The dynamic update ACL can only be changed with an administrator key.');
            },
            // Spec 033: renaming a zone needs an administrator or reseller key
            // (legacy dns_soa_edit.php::onBeforeUpdate restores the origin for
            // a client user that has no clients of its own — has_clients()).
            function (Validator $validator): void {
                $zone = $this->currentZone();
                $scope = app(IspContext::class)->authScope();

                if ($zone === null || ! $this->exists('origin') || $scope->isAdmin || $scope->isReseller()) {
                    return;
                }

                if ((string) $this->input('origin') === (string) $zone->getRawOriginal()['origin']) {
                    return;
                }

                app(ProblemTypeCollector::class)->tag('origin', ProblemType::FEATURE_NOT_ALLOWED);
                $validator->errors()->add('origin', 'The zone name cannot be changed. Please contact your administrator to change the zone.');
            },
            // ISPConfig 3.4 validate_zone_owner: clients and resellers cannot
            // use the server's own zones or a zone name of another owner, nor
            // a name below or above it; a zone keeps the name it has.
            function (Validator $validator): void {
                $origin = $this->input('origin');

                if (! is_string($origin) || $validator->errors()->has('origin')
                    || $origin === (string) ($this->currentZone()?->getRawOriginal()['origin'] ?? '')) {
                    return;
                }

                // ISPConfig 3.4 not_blacklisted, for every key.
                $entry = app(DomainBlacklist::class)->entryFor($origin);

                if ($entry !== null) {
                    $validator->errors()->add('origin', DomainBlacklist::message(rtrim($origin, '.'), $entry));
                } elseif (app(DomainOwnership::class)->zoneOfOtherOwner(app(IspContext::class)->authScope(), $origin)) {
                    $validator->errors()->add('origin', DomainOwnership::ZONE_OF_OTHER_OWNER);
                }
            },
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $current = $this->currentZone()?->getRawOriginal() ?? [];
                $origin = $this->input('origin', $current['origin'] ?? null);
                $serverId = $this->input('server_id', $current['server_id'] ?? null);

                if ($origin === null || $serverId === null) {
                    return;
                }

                $collision = DB::table('dns_slave')
                    ->where('origin', $origin)
                    ->where('server_id', (int) $serverId)
                    ->exists();

                if ($collision) {
                    $validator->errors()->add('origin', 'A secondary (slave) zone with this origin already exists on the selected server.');
                }
            },
            // Spec 032: ISPConfig signs on the master only, so the panel hides
            // DNSSEC entirely when the zone's DNS server has mirrors
            // (dns_soa_edit.php:92-102). Switching signing ON there is refused
            // for every key type; switching it off, and re-sending the stored
            // value, stay allowed.
            function (Validator $validator): void {
                if (! $this->exists('dnssec_wanted')) {
                    return;
                }

                if (! filter_var($this->input('dnssec_wanted'), FILTER_VALIDATE_BOOLEAN)) {
                    return; // switching off is always possible
                }

                $current = $this->currentZone()?->getRawOriginal() ?? [];

                if (strtoupper((string) ($current['dnssec_wanted'] ?? 'N')) === 'Y') {
                    return; // already on: not a change
                }

                $serverId = (int) ($this->input('server_id') ?? ($current['server_id'] ?? 0));

                if (app(DnssecStatusService::class)->available($serverId)) {
                    return;
                }

                app(ProblemTypeCollector::class)->tag('dnssec_wanted', ProblemType::FEATURE_NOT_ALLOWED);
                $validator->errors()->add('dnssec_wanted', 'DNSSEC is not available for this zone because its DNS server is mirrored.');
            },
        ];
    }

    /**
     * Validated data ready for DnsSoa::fill(): nullable text inputs mapped
     * to the columns' legacy '' defaults.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $data = $this->validated();

        foreach (['xfer', 'also_notify', 'update_acl'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $data[$field] = '';
            }
        }

        return $data;
    }

    /**
     * The route-bound zone being updated (null on store).
     */
    protected function currentZone(): ?DnsSoa
    {
        $zone = $this->route('dnsSoa');

        return $zone instanceof DnsSoa ? $zone : null;
    }

    /**
     * Legacy validate_dns::validate_ip — a (comma-separated) list of IPv4/
     * IPv6 addresses with optional /prefix ranges; empty allowed here
     * because the columns are optional. 'any' is accepted except for
     * also_notify (legacy special case).
     */
    protected function ipListRule(bool $allowAny): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($allowAny): void {
            if (! is_string($value) || $value === '') {
                return;
            }

            if ($allowAny && $value === 'any') {
                return;
            }

            foreach (explode(',', $value) as $entry) {
                $ip = trim($entry);
                $prefix = null;

                if (str_contains($ip, '/')) {
                    [$ip, $prefix] = array_map('trim', explode('/', $ip, 2));
                }

                if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    $fail("The :attribute must be a comma-separated list of IP addresses (invalid entry: {$entry}).");

                    return;
                }

                if ($prefix !== null) {
                    $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 128 : 32;

                    // ISPConfig 3.4 validate_ip: BIND takes no networks in also-notify and only network
                    // addresses (no host bits) in address match lists; it refuses the configuration
                    // otherwise and stops loading the zones of the server.
                    if ($attribute === 'also_notify' || ! ctype_digit($prefix) || (int) $prefix < 1 || (int) $prefix > $max) {
                        $fail("The :attribute contains an invalid prefix length: {$entry}.");

                        return;
                    }

                    $bits = '';
                    foreach (str_split((string) inet_pton($ip)) as $byte) {
                        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
                    }

                    if (str_contains(substr($bits, (int) $prefix), '1')) {
                        $fail("The :attribute must name the network address of a range (no host bits): {$entry}.");

                        return;
                    }
                }
            }
        };
    }

    /**
     * Shared column rules (store makes the core fields required, update
     * relaxes them to 'sometimes').
     *
     * @return array<string, mixed>
     */
    protected function commonRules(): array
    {
        return [
            // Contract pattern (DnsSoa.yaml), validated after normalization.
            'origin' => ['string', 'max:255', 'regex:/^([a-z0-9]+(-[a-z0-9]+)*\.)+[a-z]{2,}\.?$/'],
            // Legacy dns_soa.tform ns regex (dot-terminated values pass).
            'ns' => ['string', 'max:255', 'regex:/^[a-zA-Z0-9\.\-]{1,255}$/'],
            // Legacy dns_soa.tform mbox regex (requires the trailing dot).
            'mbox' => ['string', 'max:255', 'regex:/^[a-zA-Z0-9\.\-\_\+]{0,255}\.$/'],
            'refresh' => ['sometimes', 'integer', 'min:60', 'max:4294967295'],
            'retry' => ['sometimes', 'integer', 'min:60', 'max:4294967295'],
            'expire' => ['sometimes', 'integer', 'min:60', 'max:4294967295'],
            'minimum' => ['sometimes', 'integer', 'min:60', 'max:4294967295'],
            'ttl' => ['sometimes', 'integer', 'min:60', 'max:4294967295'],
            'active' => ['sometimes', 'boolean'],
            'xfer' => ['sometimes', 'nullable', 'string', 'max:255', $this->ipListRule(allowAny: true)],
            'also_notify' => ['sometimes', 'nullable', 'string', 'max:255', $this->ipListRule(allowAny: false)],
            'update_acl' => ['sometimes', 'nullable', 'string', 'max:255'],
            'dnssec_wanted' => ['sometimes', 'boolean'],
            'dnssec_algo' => ['sometimes', 'string', 'in:NSEC3RSASHA1,ECDSAP256SHA256'],
            'sys_groupid' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
