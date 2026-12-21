<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesMailInput;
use App\Models\MailTransport;
use App\Support\DomainOwnership;
use App\Support\IspContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Shared behavior for /mail/transports writes (contract:
 * api/modules/mail/transports.yaml; legacy:
 * source_code/interface/web/mail/form/mail_transport.tform.php +
 * mail_transport_edit.php):
 *
 *  - domain IDN + lowercase, unique per server (DB unique key -> 409 in the
 *    controller), not an existing local mail domain
 *    (validate_isnot_maildomain);
 *  - transport: one line "type:nexthop" (ISPConfig 3.4 validate_transport); for
 *    clients and resellers the nexthop format of smtp/uucp/slow, nothing for
 *    the null type, and no custom types (only error);
 *  - domain: for clients and resellers one of their domains or a subdomain
 *    of it (3.4 validate_own_domain), so a key cannot route the mail of
 *    another customer's domain;
 *  - sort_order 0-10, default 5 (C-5);
 *  - server_id immutable on update (legacy reverts changes).
 */
abstract class MailTransportRequest extends FormRequest
{
    use NormalizesMailInput;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $input = $this->normalizeFlags(['active']);

        if ($this->has('domain') && is_string($this->input('domain')) && $this->input('domain') !== '') {
            $input['domain'] = $this->idnLower($this->input('domain'));
        }

        if ($input !== []) {
            $this->merge($input);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->validated();
    }

    /**
     * The route-bound record being updated (null on store).
     */
    protected function currentTransport(): ?MailTransport
    {
        $record = $this->route('mailTransport');

        return $record instanceof MailTransport ? $record : null;
    }

    public const TRANSPORT_FORMAT = 'The destination is not valid for this type: a host name or IP address, optionally in brackets and with :port, a one-line text for the type error, nothing for the type null.';

    public const TRANSPORT_CUSTOM = 'Only the administrator can use the type custom.';

    public const DOMAIN_OWNER = 'The domain must be one of your domains or a subdomain of it.';

    /**
     * ISPConfig 3.4 validate_transport. A stored value sent back unchanged is
     * kept (keep_stored_values), so older transports stay editable.
     */
    protected function transportRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $value = (string) $value;
            $stored = $this->currentTransport()?->getRawOriginal('transport');

            if ($stored !== null && $value === (string) $stored) {
                return;
            }

            if (preg_match('/^[A-Za-z0-9._-]*(?::[^\x00-\x1F\x7F]*)?$/D', $value) !== 1) {
                $fail(self::TRANSPORT_FORMAT);

                return;
            }

            if (app(IspContext::class)->authScope()->isAdmin) {
                return;
            }

            $parts = explode(':', $value, 2);
            $type = isset($parts[1]) ? $parts[0] : 'custom';
            $nexthop = $parts[1] ?? '';

            if (in_array($type, ['smtp', 'uucp', 'slow'], true)) {
                // empty, host, [host] or [IPv6 address], each with an optional port; the host does not start with a hyphen
                if (preg_match('/^(?:(?!\[?-)(?:\[[A-Za-z0-9.:-]{1,253}\]|[A-Za-z0-9.-]{1,253})(?::\d{1,5})?)?$/D', $nexthop) !== 1) {
                    $fail(self::TRANSPORT_FORMAT);
                }
            } elseif ($type === '') {
                if ($nexthop !== '') {
                    $fail(self::TRANSPORT_FORMAT);
                }
            } elseif ($type !== 'error') {
                $fail(self::TRANSPORT_CUSTOM);
            }
        };
    }

    /**
     * ISPConfig 3.4 validate_own_domain: a client or reseller routes only its
     * own domains (mail domain, website, DNS zone, client domain) and the
     * names below them.
     */
    protected function ownDomainRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! app(DomainOwnership::class)->ownsNameOrParent(app(IspContext::class)->authScope(), (string) $value)) {
                $fail(self::DOMAIN_OWNER);
            }
        };
    }

    /**
     * Legacy validate_isnot_maildomain: the transport domain must not be a
     * local mail domain.
     */
    protected function notMailDomainRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $exists = DB::table('mail_domain')
                ->where('domain', (string) $value)
                ->exists();

            if ($exists) {
                $fail('The domain is a local mail domain; a transport for it is not allowed.');
            }
        };
    }
}
