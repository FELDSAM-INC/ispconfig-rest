<?php

namespace Tests\Feature;

use App\Support\DomainBlacklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DnsSchema;
use Tests\Support\DomainNamesSchema;
use Tests\Support\MailCompletionSchema;
use Tests\Support\SitesSchema;
use Tests\Support\TenantFixtures;
use Tests\Support\TenantSchema;
use Tests\TestCase;

/**
 * ISPConfig 3.4 domain blacklist (functions::blacklisted_domain, validate_domain::not_blacklisted): no key may use a
 * name on the list or below it for a zone, mail domain, alias domain, forward, relay domain, transport, website or
 * client domain. The API reads ISPConfig's list when it can and otherwise applies the list ISPConfig 3.4 ships.
 */
class DomainBlacklistTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    /** @var array<int, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        SitesSchema::create();
        DnsSchema::create();
        MailCompletionSchema::create();
        TenantSchema::create();
        DomainNamesSchema::create();
        $this->seedTenants();

        DB::table('server')->insert([
            'server_id' => 1, 'server_name' => 'host1', 'web_server' => 1, 'mail_server' => 1, 'dns_server' => 1, 'mirror_server_id' => 0, 'active' => 1,
        ]);
        config(['api.domain_blacklist' => '/nonexistent/security/domain.blacklist']);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /** A list file in the system temp folder; its .custom file is $list.'.custom'. */
    private function listFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ispconfig-rest-blacklist-');
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }

    public function test_the_list_of_ispconfig_3_4_applies_without_a_readable_list(): void
    {
        $list = app(DomainBlacklist::class);

        $this->assertSame('gmail.com', $list->entryFor('gmail.com'));
        $this->assertSame('gmail.com', $list->entryFor('MX.Gmail.com.'));
        $this->assertSame('gmail.com', $list->entryFor('*.gmail.com'));
        $this->assertSame('letsencrypt.org', $list->entryFor('postmaster@acme-v02.api.letsencrypt.org'));
        $this->assertNull($list->entryFor('notgmail.com'));
        $this->assertNull($list->entryFor('gmail.com.example.net'));
    }

    public function test_an_own_list_and_its_custom_file_win(): void
    {
        $path = $this->listFile("# comment\nexample.org\n");
        config(['api.domain_blacklist' => $path]);

        $this->assertSame('example.org', app(DomainBlacklist::class)->entryFor('www.example.org'));
        $this->assertNull(app(DomainBlacklist::class)->entryFor('gmail.com'));

        file_put_contents($path.'.custom', "Bücher.example.\n");
        $this->files[] = $path.'.custom';
        $this->app->forgetScopedInstances();

        $this->assertSame('xn--bcher-kva.example', app(DomainBlacklist::class)->entryFor('shop.bücher.example'));
        $this->assertNull(app(DomainBlacklist::class)->entryFor('www.example.org'));
    }

    public function test_no_key_uses_a_blacklisted_name_for_any_record(): void
    {
        $admin = $this->tenantHeaders('admin');
        $message = 'The domain gmail.com is on the domain blacklist (entry gmail.com in security/domain.blacklist).';

        $this->postJson('/api/v1/mail/domains', ['server_id' => 1, 'domain' => 'gmail.com', 'active' => true, 'dkim' => false], $admin)
            ->assertStatus(422)->assertJsonPath('errors.domain', [$message]);
        $this->postJson('/api/v1/dns/soa', ['server_id' => 1, 'origin' => 'mail.gmail.com', 'ns' => 'ns1.provider.test', 'mbox' => 'hostmaster@provider.test'], $admin)
            ->assertStatus(422)->assertJsonValidationErrors('origin');
        $this->postJson('/api/v1/dns/slaves', ['server_id' => 1, 'origin' => 'gmail.com', 'ns' => '203.0.113.9'], $admin)
            ->assertStatus(422)->assertJsonValidationErrors('origin');
        $this->postJson('/api/v1/sites/web-domains', ['server_id' => 1, 'domain' => 'www.paypal.com'], $admin)
            ->assertStatus(422)->assertJsonValidationErrors('domain');
        $this->postJson('/api/v1/mail/relay-domains', ['server_id' => 1, 'domain' => 'outlook.com'], $admin)
            ->assertStatus(422)->assertJsonValidationErrors('domain');
        $this->postJson('/api/v1/clients/domains', ['domain' => 'icloud.com', 'client_id' => $this->tenant('clientA')['client_id']], $admin)
            ->assertStatus(422)->assertJsonValidationErrors('domain');

        $this->assertSame(0, DB::table('sys_datalog')->count());
    }

    public function test_a_record_keeps_its_blacklisted_name(): void
    {
        $zone = (int) DB::table('dns_soa')->insertGetId([
            'sys_userid' => 1, 'sys_groupid' => 1, 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
            'server_id' => 1, 'origin' => 'gmail.com.', 'ns' => 'ns1.provider.test.', 'mbox' => 'hostmaster.provider.test.', 'active' => 'Y',
        ]);

        $this->putJson("/api/v1/dns/soa/{$zone}", ['origin' => 'gmail.com', 'ttl' => 7200], $this->tenantHeaders('admin'))->assertOk();
    }
}
