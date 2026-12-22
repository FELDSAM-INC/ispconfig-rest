<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WebDomain;
use App\Services\LetsEncryptStatusService;
use App\Services\WebDomainService;
use App\Services\WebPermissionService;
use App\Support\IspContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * SSL certificate subresource of a web domain
 * (contract: api/modules/sites/web-domains.yaml, /sites/web-domains/{id}/ssl
 * + /ssl/renew) — maps to the web_domain ssl_* columns; writes datalog
 * `u` entries with ssl_action save/del, the mechanism the legacy SSL tab
 * uses to drive the server plugin. Client and reseller keys need the plan's
 * SSL option to upload or delete, and Let's Encrypt to renew (spec 020 FR-008).
 */
class WebDomainSslController extends Controller
{
    public function __construct(
        protected WebDomainService $service,
        protected WebPermissionService $permissions,
    ) {}

    /**
     * GET /sites/web-domains/{id}/ssl/status — Let's Encrypt issuance outcome
     * (spec 022); read-only, no plan gate.
     */
    public function status(WebDomain $webDomain, LetsEncryptStatusService $letsEncrypt): JsonResponse
    {
        return response()->json($letsEncrypt->status($webDomain));
    }

    /**
     * GET /sites/web-domains/{id}/ssl — 200 with the stored PEM material,
     * 204 when no certificate is configured.
     */
    public function show(WebDomain $webDomain): JsonResponse|Response
    {
        $attributes = $webDomain->getAttributes();
        if (! app(IspContext::class)->authScope()->allows($attributes, 'u')) {
            throw new AuthorizationException('Update permission is required to retrieve certificate key material.');
        }

        if (($attributes['ssl_cert'] ?? '') === '' || $attributes['ssl_cert'] === null) {
            return response()->noContent();
        }

        return response()->json([
            'ssl_cert' => (string) $attributes['ssl_cert'],
            'ssl_key' => (string) ($attributes['ssl_key'] ?? ''),
            'ssl_bundle' => (string) ($attributes['ssl_bundle'] ?? ''),
            'ssl_letsencrypt' => ($attributes['ssl_letsencrypt'] ?? 'n') === 'y',
        ]);
    }

    /**
     * POST /sites/web-domains/{id}/ssl — validate the PEM pair, store it
     * with ssl_action='save' (datalog `u`), 200.
     */
    public function store(Request $request, WebDomain $webDomain): JsonResponse
    {
        $this->assertCertificateOperation('store');

        $data = $request->validate([
            'ssl_cert' => ['required', 'string', 'max:65535'],
            'ssl_key' => ['required', 'string', 'max:65535'],
            'ssl_bundle' => ['sometimes', 'nullable', 'string', 'max:65535'],
        ]);

        // The openssl_* calls emit PHP warnings on malformed input —
        // suppressed so they surface as 422s, not 500s.
        $cert = @openssl_x509_read($data['ssl_cert']);
        if ($cert === false) {
            throw ValidationException::withMessages([
                'ssl_cert' => 'The certificate is not valid PEM.',
            ]);
        }

        $key = @openssl_pkey_get_private($data['ssl_key']);
        if ($key === false) {
            throw ValidationException::withMessages([
                'ssl_key' => 'The private key is not valid PEM.',
            ]);
        }

        if (! @openssl_x509_check_private_key($cert, $key)) {
            throw ValidationException::withMessages([
                'ssl_key' => 'The private key does not match the certificate.',
            ]);
        }

        // ISPConfig 3.4: a bundle holds readable certificates only; the web server refuses to load an unreadable one.
        $bundle = trim((string) ($data['ssl_bundle'] ?? ''));
        if ($bundle !== '') {
            $pems = self::certificateBlocks($bundle);
            $readable = $pems !== [];
            foreach ($pems as $pem) {
                $readable = $readable && @openssl_x509_read($pem) !== false;
            }
            if (! $readable) {
                throw ValidationException::withMessages([
                    'ssl_bundle' => 'The bundle must hold valid PEM certificates.',
                ]);
            }
        }

        $result = DB::transaction(fn () => $this->service->saveSsl(
            $webDomain,
            $data['ssl_cert'],
            $data['ssl_key'],
            $data['ssl_bundle'] ?? null
        ));

        return response()->json($result);
    }

    /**
     * DELETE /sites/web-domains/{id}/ssl — 204; datalog `u` with
     * ssl_action='del'.
     */
    public function destroy(WebDomain $webDomain): Response
    {
        $this->assertCertificateOperation('destroy');

        DB::transaction(function () use ($webDomain): void {
            $this->service->deleteSsl($webDomain);
        });

        return response()->noContent();
    }

    /**
     * POST /sites/web-domains/{id}/ssl/renew — forced no-change datalog
     * `u` (resync mechanism) so the Let's Encrypt plugin re-evaluates the
     * domain; 400 unless the domain is LE-managed and SSL-enabled.
     */
    public function renew(WebDomain $webDomain): JsonResponse
    {
        $this->assertCertificateOperation('renew');

        $attributes = $webDomain->getAttributes();

        if (($attributes['ssl_letsencrypt'] ?? 'n') !== 'y') {
            throw new BadRequestHttpException("Let's Encrypt is not enabled for this domain.");
        }

        if (($attributes['ssl'] ?? 'n') !== 'y') {
            throw new BadRequestHttpException('SSL is not enabled for this domain.');
        }

        DB::transaction(function () use ($webDomain): void {
            $this->service->renewLetsEncrypt($webDomain);
        });

        return response()->json([
            'ssl_letsencrypt' => 'y',
            'queued' => true,
        ]);
    }

    /**
     * 403 when the acting account's plan excludes the certificate operation.
     */
    protected function assertCertificateOperation(string $operation): void
    {
        $this->permissions->assertCertificateOperation(app(IspContext::class)->authScope(), $operation);
    }

    /**
     * The certificate blocks of a PEM bundle, found in one pass (no backtracking regex over the caller's text).
     *
     * @return list<string>
     */
    private static function certificateBlocks(string $bundle): array
    {
        $begin = '-----BEGIN CERTIFICATE-----';
        $end = '-----END CERTIFICATE-----';
        $blocks = [];
        $offset = 0;

        while (($start = strpos($bundle, $begin, $offset)) !== false) {
            $stop = strpos($bundle, $end, $start + strlen($begin));
            if ($stop === false) {
                break;
            }
            $blocks[] = substr($bundle, $start, $stop + strlen($end) - $start);
            $offset = $stop + strlen($end);
        }

        return $blocks;
    }
}
