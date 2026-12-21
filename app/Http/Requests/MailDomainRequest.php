<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesSpamfilterPolicy;
use App\Models\MailDomain;
use App\Services\SitesConfigService;
use App\Support\IspContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Shared behavior for mail-domain writes, mirroring the legacy form
 * (source_code/interface/web/mail/form/mail_domain.tform.php and
 * mail_domain_edit.php::onSubmit()):
 *
 *  - domain is IDN-encoded (IDNTOASCII) and lowercased (TOLOWER) before
 *    validation, as promised by the MailDomain schema description;
 *  - the y/n flags accept booleans as well as legacy 'y'/'n' strings
 *    (constitution: the API speaks booleans, YesNoBoolean stores y/n);
 *  - the DKIM private key must parse via openssl (legacy validate_dkim);
 *  - relay_host/relay_user/relay_pass have the ISPConfig 3.4 formats (one
 *    line, Postfix next hops), so no key can add lines to the Postfix maps
 *    built from them. Clients and resellers set them only with the client
 *    limit "relayhost" and the system setting "show per domain relay
 *    options" (mail_domain_edit.php); otherwise they are ignored, as in the
 *    panel: a new domain gets none, an update keeps the stored ones.
 */
abstract class MailDomainRequest extends FormRequest
{
    use ValidatesSpamfilterPolicy;

    /**
     * Authentication happens in the api.key middleware; per-record
     * sys_perm_* enforcement is out of scope (spec 003 assumption).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Normalize input before validation (legacy SAVE filters).
     */
    protected function prepareForValidation(): void
    {
        $input = [];

        if ($this->has('domain') && is_string($this->input('domain'))) {
            $domain = trim($this->input('domain'));

            // Legacy IDNTOASCII filter (idn_encode in mail_domain_edit.php).
            if ($domain !== '' && function_exists('idn_to_ascii')) {
                $ascii = idn_to_ascii($domain);
                if ($ascii !== false) {
                    $domain = $ascii;
                }
            }

            // Legacy TOLOWER filter.
            $input['domain'] = strtolower($domain);
        }

        foreach (['dkim', 'active', 'local_delivery'] as $flag) {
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

    public const RELAY_FORMATS = [
        'relay_host' => ['/^((\[[A-Za-z0-9.:_-]{1,253}\]|[A-Za-z0-9._-]{1,253})(:\d{1,5})?(, ?(\[[A-Za-z0-9.:_-]{1,253}\]|[A-Za-z0-9._-]{1,253})(:\d{1,5})?)*)?$/D', 'Invalid relayhost. Enter a host name or IP address, optionally in square brackets and with :port.'],
        'relay_user' => ['/^[^:\x00-\x1F\x7F]{0,255}$/Du', 'Invalid relayhost user. One line without colon.'],
        'relay_pass' => ['/^[^\x00-\x1F\x7F]{0,255}$/Du', 'Invalid relayhost password. One line without control characters.'],
    ];

    /**
     * ISPConfig 3.4 format of a relay field; a stored value sent back
     * unchanged is kept (keep_stored_values).
     */
    protected function relayRule(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            $route = $this->route('mailDomain');
            $stored = $route instanceof MailDomain ? $route->getRawOriginal($field) : null;

            if ($value === null || ($stored !== null && (string) $stored === (string) $value)) {
                return;
            }

            if (preg_match(self::RELAY_FORMATS[$field][0], (string) $value) !== 1) {
                $fail(self::RELAY_FORMATS[$field][1]);
            }
        };
    }

    /** Whether the acting key may set the relay fields (mail_domain_edit.php). */
    protected function relayAllowed(): bool
    {
        $scope = app(IspContext::class)->authScope();

        if ($scope->isAdmin) {
            return true;
        }

        $limit = $scope->clientId > 0
            ? DB::table('client')->where('client_id', $scope->clientId)->value('limit_relayhost')
            : null;

        return $limit === 'y'
            && (app(SitesConfigService::class)->globalConfig('mail')['show_per_domain_relay_options'] ?? 'n') === 'y';
    }

    /**
     * Validated data ready for MailDomain::fill(): nullable inputs mapped
     * to the columns' NOT NULL '' defaults, dkim_selector falling back to
     * the legacy 'default'.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $data = $this->validated();

        // Spec 026: the level lives in spamfilter_users, not in mail_domain.
        unset($data['spamfilter_policy_id']);

        $relayAllowed = $this->relayAllowed();
        $update = $this->route('mailDomain') instanceof MailDomain;

        foreach (['relay_host', 'relay_user', 'relay_pass'] as $field) {
            if (! $relayAllowed) {
                unset($data[$field]);

                if (! $update) {
                    $data[$field] = '';
                }
            } elseif (array_key_exists($field, $data) && $data[$field] === null) {
                $data[$field] = '';
            }
        }

        if (array_key_exists('dkim_selector', $data) && ($data['dkim_selector'] === null || $data['dkim_selector'] === '')) {
            $data['dkim_selector'] = 'default';
        }

        return $data;
    }

    /**
     * The spam filter level to set (spec 026), or null when not sent.
     */
    public function spamfilterPolicyId(): ?int
    {
        return $this->validatedPolicy('spamfilter_policy_id');
    }

    /**
     * Legacy ISDOMAIN validator: filter_var('check@'.$domain, FILTER_VALIDATE_EMAIL)
     * (tform_base.inc.php), on top of the documented domain regex.
     */
    protected function domainFormatRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || filter_var('check@'.$value, FILTER_VALIDATE_EMAIL) === false) {
                $fail('The :attribute must be a valid domain name.');
            }
        };
    }

    /**
     * Legacy validate_dkim::check_private_key — the key must be parseable.
     */
    protected function dkimPrivateKeyRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && $value !== '' && openssl_pkey_get_private($value) === false) {
                $fail('The :attribute must be a valid PEM-encoded private key.');
            }
        };
    }
}
