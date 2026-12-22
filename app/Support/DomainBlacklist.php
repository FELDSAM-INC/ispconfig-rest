<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Domain names nobody may use for a website, DNS zone, mail domain or the other records with a domain name (ISPConfig
 * 3.4 functions::blacklisted_domain): an entry blocks the name and every name below it, a mail address and a
 * wildcard name are checked by their domain.
 *
 * The list is ISPConfig's security/domain.blacklist.custom when it exists, otherwise security/domain.blacklist.
 * ISPConfig 3.4 keeps that folder readable for root and its own group only, so the API usually cannot read it: then
 * the list that ISPConfig 3.4 ships (DEFAULT_ENTRIES) applies, also on ISPConfig 3.3, which has no list. To use an
 * own list, point API_DOMAIN_BLACKLIST to a copy the API can read.
 */
class DomainBlacklist
{
    /** security/domain.blacklist of ISPConfig 3.4.0. */
    public const DEFAULT_ENTRIES = [
        // ISPConfig
        'ispconfig.com', 'ispconfig.net', 'ispconfig.org', 'ispconfig.de',
        // mail providers
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'yahoo.com', 'icloud.com', 'gmx.de',
        'gmx.net', 'web.de', 't-online.de',
        // updates and certificates
        'letsencrypt.org', 'debian.org', 'ubuntu.com', 'almalinux.org', 'rockylinux.org', 'fedoraproject.org',
        'redhat.com',
        // services
        'paypal.com', 'google.com', 'microsoft.com', 'apple.com', 'amazon.com',
        // blocklists queried by Postfix and Rspamd
        'spamhaus.org', 'mailspike.net', 'senderscore.com', 'spameatingmonkey.net', 'surbl.org', 'uribl.com',
        'dnswl.org', 'msbl.org', 'rspamd.com', 'virusfree.cz', 'blocklist.de',
    ];

    /** @var array<int, string>|null */
    private ?array $entries = null;

    /**
     * The entry that blocks the name, or null.
     */
    public function entryFor(string $name): ?string
    {
        $name = strtolower(trim($name));

        if (str_contains($name, '@')) {
            $name = substr($name, strrpos($name, '@') + 1);
        }

        $name = self::idn(trim((string) preg_replace('/^\*\./', '', $name), '.'));

        if ($name === '') {
            return null;
        }

        foreach ($this->entries() as $entry) {
            if ($entry === '*' || $name === $entry || str_ends_with($name, '.'.$entry)) {
                return $entry;
            }
        }

        return null;
    }

    public static function message(string $name, string $entry): string
    {
        return "The domain {$name} is on the domain blacklist (entry {$entry} in security/domain.blacklist).";
    }

    /**
     * @return array<int, string>
     */
    protected function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $path = (string) config('api.domain_blacklist');
        $lines = null;

        if ($path !== '') {
            $file = is_file($path.'.custom') ? $path.'.custom' : $path;
            $lines = is_file($file) && is_readable($file) ? @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;

            if ($lines === false && is_dir(dirname($path)) && ! is_readable(dirname($path))) {
                Log::info("The domain blacklist in {$path} is not readable for the API; the list of ISPConfig 3.4 applies.");
            }
        }

        $entries = [];

        foreach (is_array($lines) ? $lines : self::DEFAULT_ENTRIES as $line) {
            $entry = trim(strtolower(trim((string) preg_replace('/#.*$/', '', $line))), '.');

            if ($entry !== '') {
                $entries[] = $entry === '*' ? '*' : self::idn($entry);
            }
        }

        return $this->entries = $entries;
    }

    private static function idn(string $name): string
    {
        if ($name === '' || ! function_exists('idn_to_ascii') || preg_match('/[^\x20-\x7e]/', $name) !== 1) {
            return $name;
        }

        $ascii = idn_to_ascii($name);

        return $ascii === false ? $name : $ascii;
    }
}
