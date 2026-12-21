<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Public SSH keys of a shell user, one per line (ISPConfig 3.3.3 and 3.4
 * validate_systemuser::check_ssh_keys): every line that is not empty or a
 * comment holds a key type and its base64 data, and no line is part of a
 * private key, which the server would otherwise copy into authorized_keys.
 */
class SshPublicKeys implements ValidationRule
{
    public const MESSAGE = 'The SSH key is not a valid public key. Enter one public key per line (e.g. ssh-ed25519 AAAA...), not a private key.';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (str_contains($value, 'PRIVATE KEY')) {
            $fail(self::MESSAGE);

            return;
        }

        foreach (preg_split('/\R/', $value) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/(^|\s)(sk-)?(ssh|ecdsa)-\S+\s+[A-Za-z0-9+\/]+={0,2}(\s|$)/', $line) !== 1) {
                $fail(self::MESSAGE);

                return;
            }
        }
    }
}
