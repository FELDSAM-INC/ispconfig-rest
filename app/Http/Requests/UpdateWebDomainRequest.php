<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\EnforcesWebPermissions;
use App\Http\Requests\Concerns\ScopesReferences;
use App\Models\WebDomain;
use App\Support\IspContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * PUT /sites/web-domains/{id} (api/modules/sites/web-domains.yaml).
 *
 * Partial updates; `server_id` is immutable (legacy onBeforeUpdate:
 * "The Server can not be changed."), `system_user`/`system_group`/
 * `web_folder` are preserved server-side (WebDomainService drops
 * web_folder from the payload).
 */
class UpdateWebDomainRequest extends WebDomainRequest
{
    use EnforcesWebPermissions;
    use ScopesReferences;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = fn (): string => (string) $this->input(
            'type',
            (string) ($this->currentDomain()?->getAttributes()['type'] ?? 'vhost')
        );

        return array_merge($this->commonRules(), [
            'server_id' => [
                'sometimes',
                'integer',
                $this->immutableRule(fn () => $this->currentDomain() ? (int) $this->currentDomain()->getAttributes()['server_id'] : null, 'server'),
            ],
            'domain' => [
                'sometimes',
                'string',
                'max:255',
                $this->webDomainFormatRule(),
            ],
            // ISPConfig 3.4: an existing record keeps its type (web_vhost_domain_edit.php); a
            // website has no parent and a vhost child moves only to a parent on its server.
            'type' => [
                'sometimes',
                Rule::in(['vhost', 'vhostsubdomain', 'vhostalias']),
                $this->immutableRule(fn () => $this->currentDomain() ? (string) $this->currentDomain()->getAttributes()['type'] : null, 'type'),
            ],
            'parent_domain_id' => [
                'sometimes',
                'integer',
                Rule::when(
                    in_array($type(), ['vhostsubdomain', 'vhostalias'], true),
                    [$this->readable(Rule::exists('web_domain', 'domain_id')->where('type', 'vhost')), $this->parentOnSameServerRule()],
                    [$this->immutableRule(fn () => $this->currentDomain() ? (int) $this->currentDomain()->getAttributes()['parent_domain_id'] : null, 'parent website')]
                ),
            ],
            // ISPConfig 3.4 moves a website to another client with its records (FTP, shell, cron,
            // databases, child domains); the API does so for admin keys and vhosts only. A vhost
            // child belongs to the owner of its parent.
            'sys_groupid' => [
                'sometimes',
                'integer',
                $this->immutableRule(fn () => $this->currentDomain() && ! (app(IspContext::class)->authScope()->isAdmin
                    && ($this->currentDomain()->getAttributes()['type'] ?? 'vhost') === 'vhost')
                    ? (int) $this->currentDomain()->getAttributes()['sys_groupid'] : null, 'owner'),
            ],
            'hd_quota' => [
                'sometimes',
                ...$this->quotaRules(),
                $this->vhostQuotaNotZeroRule($type),
            ],
        ]);
    }

    protected function extensionResource(): ?array
    {
        return [WebDomain::class, 'update'];
    }

    /** The new parent website must be on the server of the current record (error_parent_server_change_not_possible). */
    protected function parentOnSameServerRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $current = $this->currentDomain()?->getAttributes();

            if ($current === null || (int) $value === (int) ($current['parent_domain_id'] ?? 0)) {
                return;
            }

            $server = DB::table('web_domain')->where('domain_id', (int) $value)->value('server_id');

            if ($server !== null && (int) $server !== (int) ($current['server_id'] ?? 0)) {
                $fail('The new parent website must be on the server of this website.');
            }
        };
    }

    protected function currentDomain(): ?WebDomain
    {
        $domain = $this->route('webDomain');

        return $domain instanceof WebDomain ? $domain : null;
    }

    /**
     * Spec 020 context: the stored website (raw attributes), its server and
     * owning client.
     *
     * @return array{is_create: bool, type: string, server_id: int, owner_client_id: int, current: array<string, mixed>}|null
     */
    protected function webPermissionContext(): ?array
    {
        $domain = $this->currentDomain();

        if ($domain === null) {
            return null;
        }

        $current = $domain->getAttributes();

        return [
            'is_create' => false,
            'type' => (string) ($current['type'] ?? 'vhost'),
            'server_id' => (int) ($current['server_id'] ?? 0),
            'owner_client_id' => (int) DB::table('sys_group')->where('groupid', (int) ($current['sys_groupid'] ?? 0))->value('client_id'),
            'current' => $current,
        ];
    }
}
