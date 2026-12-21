<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\EnforcesSshAuthenticationMode;
use App\Http\Requests\Concerns\ScopesReferences;
use App\Models\ShellUser;
use App\Rules\InstallationPassword;
use App\Rules\SshPublicKeys;
use Closure;
use Illuminate\Validation\Rule;

/**
 * POST /sites/shell-users (api/modules/sites/shell-users.yaml; legacy
 * form/shell_user.tform.php + shell_user_edit.php). The username submitted
 * here is the UN-prefixed name; the ≤32-char check on the PREFIXED name,
 * uniqueness, and derived fields are handled in the controller.
 */
class StoreShellUserRequest extends SitesRequest
{
    use EnforcesSshAuthenticationMode;
    use ScopesReferences;

    protected function booleanFields(): array
    {
        return ['active'];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'parent_domain_id' => [
                'required',
                'integer',
                $this->readable(Rule::exists('web_domain', 'domain_id')->whereIn('type', ['vhost', 'vhostsubdomain', 'vhostalias'])),
            ],
            'username' => [
                'required', 'string', 'max:32', 'regex:/^[\w\.\-]{1,32}$/',
                $this->usernameNotBlacklistedRule(),
            ],
            'password' => ['sometimes', 'nullable', 'string', 'max:255', new InstallationPassword],
            'ssh_rsa' => ['sometimes', 'nullable', 'string', 'max:600', new SshPublicKeys],
            'chroot' => ['sometimes', Rule::in(['no', 'jailkit'])],
            'shell' => ['sometimes', 'string', 'max:255'],
            'quota_size' => ['sometimes', ...$this->quotaRules()],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Legacy blacklist (interface/lib/shelluser_blacklist) + the
     * is_allowed_user check — both on the UN-prefixed submitted name.
     */
    protected function usernameNotBlacklistedRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $candidate = strtolower(trim($value));

            if (in_array($candidate, ShellUser::USERNAME_BLACKLIST, true)
                || ! ShellUser::isAllowedUser($candidate)) {
                $fail('This username is not allowed.');
            }
        };
    }
}
