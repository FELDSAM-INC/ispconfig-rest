<?php

namespace App\Rules;

use App\Support\DomainBlacklist;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * ISPConfig 3.4 validate_domain::not_blacklisted, for every key: a new or changed domain name (or the domain of a
 * mail address) may not be on the domain blacklist. A record keeps the name it has ($stored).
 */
class NotBlacklistedDomain implements ValidationRule
{
    public function __construct(private readonly ?string $stored = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $same = fn (string $name): string => strtolower(trim(trim($name), '.'));

        if ($this->stored !== null && $same($this->stored) === $same($value)) {
            return;
        }

        $entry = app(DomainBlacklist::class)->entryFor($value);

        if ($entry !== null) {
            $fail(DomainBlacklist::message($value, $entry));
        }
    }
}
