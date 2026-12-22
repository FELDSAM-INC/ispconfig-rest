<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The remote hosts of a database: a comma separated list of IP addresses and host names (ISPConfig 3.4
 * validate_database::valid_ip_list). The server grants the database users access from each of them.
 */
class RemoteHostList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        foreach (explode(',', $value) as $host) {
            $host = trim($host);

            if (filter_var($host, FILTER_VALIDATE_IP) === false && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                $fail('The remote_ips must be IP addresses or host names, separated by commas.');

                return;
            }
        }
    }
}
