<?php

namespace App\Http\Requests;

use App\Support\DomainOwnership;
use App\Support\IspContext;
use Illuminate\Validation\Validator;

/**
 * PUT /mail/transports/{id} (api/modules/mail/transports.yaml).
 *
 * domain and server_id are immutable after creation (legacy reverts
 * server_id changes: mail_transport_edit.php:123-127); only transport,
 * sort_order and active can be updated. A client or reseller changes only
 * transports of its own domains (ISPConfig 3.4 validates the domain on
 * every save).
 */
class UpdateMailTransportRequest extends MailTransportRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->currentTransport()?->getRawOriginal();

        return [
            'server_id' => ['sometimes', 'integer', $this->immutableAttributeRule($current, 'server_id', 'server')],
            'domain' => ['sometimes', 'string', $this->immutableAttributeRule($current, 'domain', 'domain')],
            'transport' => ['sometimes', 'string', 'max:255', $this->transportRule()],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:10'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $domain = $this->currentTransport()?->getRawOriginal('domain');

            if ($domain !== null && ! $validator->errors()->has('domain')
                && ! app(DomainOwnership::class)->ownsNameOrParent(app(IspContext::class)->authScope(), (string) $domain)) {
                $validator->errors()->add('domain', self::DOMAIN_OWNER);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $data = parent::payload();

        unset($data['server_id'], $data['domain']); // immutable

        return $data;
    }
}
