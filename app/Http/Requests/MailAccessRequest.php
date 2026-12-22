<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesMailInput;
use App\Models\MailAccess;
use App\Support\IspContext;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

/**
 * Shared behavior for /mail/access-rules writes (contract:
 * api/modules/mail/access-rules.yaml; legacy:
 * source_code/interface/web/mail/form/mail_blacklist.tform.php +
 * mail_whitelist.tform.php).
 *
 * ISPConfig 3.4 parity (mail_whitelist/mail_blacklist forms and _edit.php):
 *  - source: an address, user@, @domain or domain, for the type client a host
 *    name or IP address (validate_mail::wblist_source); access: a Postfix
 *    access action, optionally with one line of text. Both for every key; a
 *    stored value sent back unchanged is kept (keep_stored_values).
 *  - clients and resellers: types recipient and sender, access OK (whitelist)
 *    or REJECT (blacklist), no new sender whitelist entries, and the source is
 *    an address of one of their mail domains on the rule's server. Before, a
 *    client key could redirect or accept the mail of any address.
 */
abstract class MailAccessRequest extends FormRequest
{
    use NormalizesMailInput;

    public const SOURCE_FORMAT = 'Invalid address: use an email address, user@, @domain or a domain, for the type client a host name or IP address.';

    public const ACCESS_FORMAT = 'Invalid access action. Allowed are OK, REJECT, DUNNO, DISCARD, HOLD, DEFER, DEFER_IF_REJECT, DEFER_IF_PERMIT or a 4xx/5xx code, optionally followed by one line of text.';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $input = $this->normalizeFlags(['active']);

        if ($this->has('source') && is_string($this->input('source')) && $this->input('source') !== '') {
            $input['source'] = $this->idnLowerEmail($this->input('source'));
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

    protected function sourceRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($this->storedValue('source') === (string) $value) {
                return;
            }

            $type = (string) ($this->input('type') ?? $this->storedValue('type') ?? 'recipient');
            $regex = $type === 'client' ? '/^[A-Za-z0-9.:_-]{1,253}$/D' : '/^[^@\x00-\x20\x7F"\\\\\/$]{0,253}@?[A-Za-z0-9.-]{0,253}$/D';

            if (preg_match($regex, (string) $value) !== 1) {
                $fail(self::SOURCE_FORMAT);
            }
        };
    }

    protected function accessRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($this->storedValue('access') !== (string) $value
                && preg_match('/^(OK|REJECT|DUNNO|DISCARD|HOLD|DEFER|DEFER_IF_REJECT|DEFER_IF_PERMIT|[45]\d\d)( [^\x00-\x1F\x7F]{1,240})?$/Di', (string) $value) !== 1) {
                $fail(self::ACCESS_FORMAT);
            }
        };
    }

    /**
     * The checks of mail_whitelist_edit.php / mail_blacklist_edit.php for
     * clients and resellers, on the rule as it will be stored.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $scope = app(IspContext::class)->authScope();

            if ($scope->isAdmin || $validator->errors()->isNotEmpty()) {
                return;
            }

            $type = (string) ($this->input('type') ?? $this->storedValue('type') ?? 'recipient');
            $access = (string) ($this->input('access') ?? $this->storedValue('access') ?? 'REJECT');
            $source = (string) ($this->input('source') ?? $this->storedValue('source') ?? '');
            $serverId = (int) ($this->input('server_id') ?? $this->storedValue('server_id') ?? 0);

            if (! in_array($type, ['recipient', 'sender'], true)) {
                $validator->errors()->add('type', 'This type requires admin permissions.');
            }

            if (! in_array($access, ['OK', 'REJECT'], true)) {
                $validator->errors()->add('access', 'The access value must be OK (whitelist) or REJECT (blacklist).');
            }

            // A stored sender whitelist entry stays as it is; its address cannot be changed either.
            if ($type === 'sender' && $access === 'OK'
                && ! ($this->storedValue('type') === 'sender' && $this->storedValue('access') === 'OK' && $this->storedValue('source') === $source)) {
                $validator->errors()->add('type', 'Sender whitelist entries can only be added by the administrator.');
            }

            if (filter_var($source, FILTER_VALIDATE_EMAIL) === false) {
                $validator->errors()->add('source', 'Invalid address: must be a valid email address.');

                return;
            }

            // A mail domain of the key's groups (read access alone, e.g. world-read, is not ownership).
            $domain = substr($source, strrpos($source, '@') + 1);
            $own = DB::table('mail_domain')
                ->whereIn('sys_groupid', $scope->groupIds)
                ->where('domain', $domain)
                ->where('server_id', $serverId)
                ->exists();

            if (! $own) {
                $validator->errors()->add('source', 'Invalid address: you have no permission for this domain.');
            }
        });
    }

    /** A column of the rule being updated (null on store). */
    protected function storedValue(string $column): ?string
    {
        $value = $this->currentAccessRule()?->getRawOriginal($column);

        return $value === null ? null : (string) $value;
    }

    /**
     * The route-bound record being updated (null on store).
     */
    protected function currentAccessRule(): ?MailAccess
    {
        $record = $this->route('mailAccess');

        return $record instanceof MailAccess ? $record : null;
    }
}
