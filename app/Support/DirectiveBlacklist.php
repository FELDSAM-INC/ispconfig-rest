<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Web server directives that no key below the administrator may set (ISPConfig 3.4 validate_domain::_scan_directives
 * with security/apache_directives.blacklist and nginx_directives.blacklist): loading modules or files, logs that the
 * web server opens as root, other users for CGI and PHP, rewrite maps that run programs, variables, virtual hosts and
 * macros. ISPConfig skips the scan for remote API users like the administrator; so does the API for admin keys.
 *
 * The patterns are ISPConfig's security/<server>_directives.blacklist.custom when it exists, otherwise
 * security/<server>_directives.blacklist, from API_DIRECTIVE_BLACKLIST_DIR. ISPConfig 3.4 keeps that folder readable
 * for root and its own group only: then the patterns ISPConfig 3.4 ships (DEFAULT_PATTERNS) apply, also on 3.3, whose
 * lists have fewer patterns. A readable list without a usable pattern refuses every directive, as in ISPConfig.
 */
class DirectiveBlacklist
{
    /** security/apache_directives.blacklist and nginx_directives.blacklist of ISPConfig 3.4.0. */
    public const DEFAULT_PATTERNS = [
        'apache' => [
            '/^\s*["\']?(LoadModule|LoadFile|Include|IncludeOptional)["\']?(\s+|[\\\\]|$)/mi',
            '/^\s*["\']?(SuexecUserGroup|suPHP_UserGroup|suPHP_PHPPath|suPHP_ConfigPath)["\']?(\s+|[\\\\]|$)/mi',
            '/^\s*["\']?(FCGIWrapper|FastCgiExternalServer)["\']?(\s+|[\\\\]|$)/mi',
            '/^\s*["\']?(CustomLog|ErrorLog|TransferLog|GlobalLog|ForensicLog|ScriptLog)["\']?(\s+|[\\\\]|$)/mi',
            '/^\s*["\']?(RewriteMap)["\']?(\s+|[\\\\]|$)/mi',
            '/^\s*["\']?\$\{/m',
            '/^\s*<\s*\/?\s*(VirtualHost|Macro)\b/mi',
            '/^\s*["\']?(Use)["\']?(\s+|[\\\\]|$)/mi',
        ],
        'nginx' => [
            '/(^|[;{}])\s*["\']?(load_module|error_log|include|client_body_temp_path|proxy_temp_path|fastcgi_temp_path|uwsgi_temp_path|scgi_temp_path)["\']?(\s|;|$)/mi',
            '/(^|[;{}])\s*["\']?access_log["\']?(\s|;|$)(?!\s*["\']?off["\']?\s*;)/mi',
        ],
    ];

    /** @var array<string, array<int, string>> */
    private array $patterns = [];

    /**
     * The first blocked directive of the value, '' when the list cannot be used (every directive is refused), null
     * when nothing is blocked. Apache directives are matched per line, nginx directives as a whole.
     */
    public function blocked(string $server, string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }

        $patterns = $this->patterns($server);
        if ($patterns === []) {
            return '';
        }

        foreach ($server === 'apache' ? explode("\n", $value) : [$value] as $directive) {
            $directive = trim($directive);
            foreach ($patterns as $pattern) {
                $result = @preg_match($pattern, $directive, $match);
                if ($result === false) {
                    Log::error("Invalid pattern {$pattern} in the {$server} directive blacklist, directives refused.");

                    return '';
                }
                if ($result === 1) {
                    return trim($server === 'apache' ? $directive : $match[0], " \t\r\n;{}");
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function patterns(string $server): array
    {
        if (isset($this->patterns[$server])) {
            return $this->patterns[$server];
        }

        $dir = rtrim((string) config('api.directive_blacklist_dir'), '/');
        $path = $dir.'/'.$server.'_directives.blacklist';
        $file = is_file($path.'.custom') ? $path.'.custom' : $path;
        $lines = $dir !== '' && is_file($file) && is_readable($file) ? @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;

        if (! is_array($lines)) {
            return $this->patterns[$server] = self::DEFAULT_PATTERNS[$server] ?? [];
        }

        return $this->patterns[$server] = array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
    }
}
