<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\EnforcesBackupLimit;
use App\Models\WebDomain;
use App\Rules\InstallationPassword;
use App\Services\WebBackupService;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Shared rules for web-domain writes (api/modules/sites/web-domains.yaml;
 * legacy form/web_vhost_domain.tform.php + web_vhost_domain_edit.php).
 * Config-dependent checks (SNI, nginx rewrite rules, PHP-FPM pool
 * inequality, unique-key 409) live in WebDomainService.
 */
abstract class WebDomainRequest extends SitesRequest
{
    use EnforcesBackupLimit;

    /**
     * Folders of a website that no vhost subdomain or alias serves (ISPConfig system::is_blacklisted_web_path), and
     * also the website's private, tmp (PHP sessions) and webdav folders, which ISPConfig does not list.
     */
    public const RESERVED_WEB_FOLDERS = ['backup', 'bin', 'cgi-bin', 'dev', 'etc', 'home', 'lib', 'lib32', 'lib64', 'log', 'opt', 'ssl', 'usr', 'var', 'proc', 'net', 'sys', 'srv', 'sbin', 'run', 'private', 'tmp', 'webdav'];

    protected function booleanFields(): array
    {
        return ['dns_sync', 'mail_service',
            'cgi', 'ssi', 'suexec', 'perl', 'ruby', 'python',
            'enable_pagespeed', 'active', 'rewrite_to_https', 'ssl',
            'ssl_letsencrypt', 'ssl_letsencrypt_exclude', 'proxy_protocol',
            'php_fpm_use_socket', 'php_fpm_chroot', 'disable_symlinknotowner',
            'delete_unused_jailkit',
        ];
    }

    protected function normalizesDomain(): bool
    {
        return true;
    }

    /**
     * Rules identical between store and update.
     *
     * @return array<string, mixed>
     */
    protected function commonRules(): array
    {
        return [
            'dns_sync' => ['sometimes', 'boolean'],
            'mail_service' => ['sometimes', 'boolean'],
            'ip_address' => ['sometimes', 'nullable', 'string', 'max:39'],
            'ipv6_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'vhost_type' => ['sometimes', Rule::in(['name', 'ip'])],
            'web_folder' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:@^((?!(.*\.\.)|(.*\./)|(.*//)|(\.$))[\w\.\-][\w/_\.\-]{0,100})?$@D', $this->webFolderRule()],
            'traffic_quota' => ['sometimes', ...$this->quotaRules()],
            'cgi' => ['sometimes', 'boolean'],
            'ssi' => ['sometimes', 'boolean'],
            'suexec' => ['sometimes', 'boolean'],
            'errordocs' => ['sometimes', 'integer', Rule::in([0, 1])],
            'subdomain' => ['sometimes', Rule::in(['none', 'www', '*'])],
            'php' => ['sometimes', Rule::in(['no', 'fast-cgi', 'cgi', 'mod', 'suphp', 'php-fpm', 'hhvm'])],
            'server_php_id' => ['sometimes', 'integer', 'min:0'],
            'perl' => ['sometimes', 'boolean'],
            'ruby' => ['sometimes', 'boolean'],
            'python' => ['sometimes', 'boolean'],
            'enable_pagespeed' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            'directive_snippets_id' => ['sometimes', 'integer', 'min:0'],
            'redirect_type' => ['sometimes', 'nullable', Rule::in(['', 'no', 'R', 'L', 'R,L', 'R=301,L', 'last', 'break', 'redirect', 'permanent', 'proxy'])],
            'redirect_path' => [
                'sometimes', 'nullable', 'string', 'max:255',
                $this->redirectPathRule($this->storedWebValue('redirect_path')),
                $this->proxyRequiresUrlRule(),
            ],
            'seo_redirect' => ['sometimes', 'nullable', Rule::in(['', 'non_www_to_www', 'www_to_non_www', '*_domain_tld_to_domain_tld', '*_domain_tld_to_www_domain_tld', '*_to_domain_tld', '*_to_www_domain_tld'])],
            'rewrite_rules' => ['sometimes', 'nullable', 'string'],
            'rewrite_to_https' => ['sometimes', 'boolean'],
            'ssl' => ['sometimes', 'boolean'],
            'ssl_letsencrypt' => ['sometimes', 'boolean'],
            'ssl_letsencrypt_exclude' => ['sometimes', 'boolean'],
            'ssl_state' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ssl_locality' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ssl_organisation' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ssl_organisation_unit' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ssl_country' => ['sometimes', 'nullable', 'string', 'max:255', $this->keptOr('ssl_country', '/^[A-Z]{2}$/D')],
            'ssl_domain' => ['sometimes', 'nullable', 'string', 'max:255', $this->keptOr('ssl_domain', '/^((\*\.)?[\w\p{L}-]+(\.[\w\p{L}-]+)*)?$/uD')],
            'stats_type' => ['sometimes', 'nullable', Rule::in(['awstats', 'goaccess', 'webalizer', ''])],
            'stats_password' => ['sometimes', 'nullable', 'string', 'max:255', new InstallationPassword],
            'backup_interval' => ['sometimes', Rule::in(['none', 'daily', 'weekly', 'monthly'])],
            // Legacy options only (FR-016, owner decision 2026-09-14).
            'backup_copies' => ['sometimes', 'integer', Rule::in(WebBackupService::BACKUP_COPIES)],
            'backup_excludes' => ['sometimes', 'nullable', 'string', 'regex:@^(?!.*\.\.)[-a-zA-Z0-9_/.~,*]*$@'],
            'allow_override' => ['sometimes', 'string', 'max:255', $this->allowOverrideRule()],
            'proxy_protocol' => ['sometimes', 'boolean'],
            'php_fpm_use_socket' => ['sometimes', 'boolean'],
            'php_fpm_chroot' => ['sometimes', 'boolean'],
            'pm' => ['sometimes', Rule::in(['static', 'dynamic', 'ondemand'])],
            'pm_max_children' => ['sometimes', 'integer', 'min:1'],
            'pm_start_servers' => ['sometimes', 'integer', 'min:1'],
            'pm_min_spare_servers' => ['sometimes', 'integer', 'min:1'],
            'pm_max_spare_servers' => ['sometimes', 'integer', 'min:1'],
            'pm_process_idle_timeout' => ['sometimes', 'integer', 'min:1'],
            'pm_max_requests' => ['sometimes', 'integer', 'min:0'],
            'disable_symlinknotowner' => ['sometimes', 'boolean'],
            'php_open_basedir' => ['sometimes', 'nullable', 'string', $this->keptOr('php_open_basedir', '@^((?!(.*[:/])?\.\.([:/]|$))/[\w\p{L}\p{M}.*\-/]*(:/[\w\p{L}\p{M}.*\-/]*)*)?$@uD')],
            'custom_php_ini' => ['sometimes', 'nullable', 'string', $this->customPhpIniRule()],
            'apache_directives' => ['sometimes', 'nullable', 'string'],
            'nginx_directives' => ['sometimes', 'nullable', 'string'],
            'proxy_directives' => ['sometimes', 'nullable', 'string'],
            'http_port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'https_port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'log_retention' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            // ISPConfig 3.4: no word starts with "-", which jk_init and jk_cp would read as an option.
            'jailkit_chroot_app_sections' => ['sometimes', 'nullable', 'string', 'regex:/^(?!-)(?!.*\s-)[a-zA-Z0-9\-\_\ ]*$/D'],
            'jailkit_chroot_app_programs' => ['sometimes', 'nullable', 'string', 'regex:/^(?!-)(?!.*\s-)[a-zA-Z0-9\.\-\_\/\ ]*$/D'],
            'delete_unused_jailkit' => ['sometimes', 'boolean'],
            'sys_groupid' => ['sometimes', 'integer', Rule::exists('sys_group', 'groupid')],
        ];
    }

    /**
     * Legacy validate_domain::_regex_validate (no wildcard) + the
     * .acme.invalid rejection.
     */
    protected function webDomainFormatRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! preg_match('/^[\w\.\-]{1,255}\.[a-zA-Z0-9\-]{2,63}$/', $value)) {
                $fail('The :attribute must be a valid domain name.');

                return;
            }

            if (preg_match('/\.acme\.invalid$/', $value)) {
                $fail('The :attribute must not end in .acme.invalid.');
            }
        };
    }

    /**
     * The value matches the ISPConfig 3.4 format, or is the stored value sent back unchanged (keep_stored_values).
     */
    protected function keptOr(string $column, string $regex): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($column, $regex): void {
            if (! is_string($value) || $value === '' || $value === $this->storedWebValue($column)) {
                return;
            }

            if (preg_match($regex, $value) !== 1) {
                $fail("The {$attribute} format is invalid.");
            }
        };
    }

    /**
     * The folder of a vhost subdomain or alias is not one of the website's own folders (ISPConfig
     * system::is_blacklisted_web_path): a subdomain served from `ssl`, `log` or `backup` published the website's keys,
     * logs or backups.
     */
    protected function webFolderRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! in_array($this->input('type'), ['vhostsubdomain', 'vhostalias'], true)) {
                return;
            }

            $first = strtolower(explode('/', ltrim((string) $value, '/'))[0]);

            if (in_array($first, self::RESERVED_WEB_FOLDERS, true)) {
                $fail("The web_folder cannot be the website's own folder {$first}.");
            }
        };
    }

    /** A column of the website being updated (null on create). */
    protected function storedWebValue(string $column): ?string
    {
        $record = $this->route('webDomain');

        if (! $record instanceof WebDomain) {
            return null;
        }

        $value = $record->getRawOriginal($column);

        return $value === null ? null : (string) $value;
    }

    /**
     * ISPConfig 3.4 AllowOverride format: directive names with options, no
     * line breaks or quotes; a stored value sent back unchanged is kept.
     */
    protected function allowOverrideRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && $value !== $this->storedWebValue('allow_override')
                && preg_match('/^[A-Za-z][A-Za-z0-9=, ]*$/D', $value) !== 1) {
                $fail('Invalid Apache AllowOverride value.');
            }
        };
    }

    /**
     * Legacy: redirect_type=proxy requires a URL, not a path.
     */
    protected function proxyRequiresUrlRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $type = $this->input('redirect_type');

            if ($type === 'proxy' && is_string($value) && str_starts_with($value, '/')) {
                $fail('A proxy redirect requires a URL, not a path.');
            }
        };
    }

    /**
     * Legacy custom php.ini line-by-line whitelist.
     */
    protected function customPhpIniRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! WebDomain::validateCustomPhpIni($value)) {
                $fail('The :attribute contains invalid php.ini settings.');
            }
        };
    }

    /**
     * hd_quota may never be 0 for type=vhost (legacy
     * limit_web_quota_not_0).
     */
    protected function vhostQuotaNotZeroRule(Closure $resolveType): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($resolveType): void {
            if ((int) $value === 0 && $resolveType() === 'vhost') {
                $fail('The :attribute must not be 0 for a vhost (use -1 for unlimited).');
            }
        };
    }
}
