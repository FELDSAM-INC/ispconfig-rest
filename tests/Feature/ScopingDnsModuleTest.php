<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DnsSchema;
use Tests\Support\TenantFixtures;
use Tests\Support\TenantSchema;
use Tests\TestCase;

/**
 * DNS-module authorization matrix (spec 011 SC-001/SC-002, FR-017): the
 * four-key matrix over dns/soa, dns/records and dns/slaves; template reads
 * stay row-scoped while template writes are admin-only.
 */
class ScopingDnsModuleTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        DnsSchema::create();
        TenantSchema::create();
        $this->seedTenants();

        // Spec 016: non-admin keys may only create on servers assigned to their account.
        foreach (['clientA', 'clientB', 'reseller'] as $tenant) {
            $this->assignServers($tenant, ['dns' => [1]], 1);
        }

        DB::table('server')->insert([
            'server_id' => 1, 'server_name' => 'ns1', 'dns_server' => 1, 'mirror_server_id' => 0, 'active' => 1,
        ]);
    }

    protected function seedZone(string $owner, string $origin): int
    {
        return (int) DB::table('dns_soa')->insertGetId($this->ownedBy($owner, [
            'server_id' => 1,
            'origin' => $origin,
            'ns' => 'ns1.'.$origin,
            'mbox' => 'hostmaster.'.$origin,
            'active' => 'Y',
        ]));
    }

    public function test_four_key_matrix_over_zones_records_and_slaves(): void
    {
        $zoneA = $this->seedZone('clientA', 'a-zone.test.');
        $zoneB = $this->seedZone('clientB', 'b-zone.test.');

        $recordA = (int) DB::table('dns_rr')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'zone' => $zoneA, 'name' => 'www', 'type' => 'A', 'data' => '198.51.100.1',
        ]));
        $recordB = (int) DB::table('dns_rr')->insertGetId($this->ownedBy('clientB', [
            'server_id' => 1, 'zone' => $zoneB, 'name' => 'www', 'type' => 'A', 'data' => '198.51.100.2',
        ]));

        $slaveA = (int) DB::table('dns_slave')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'origin' => 'slave-a.test.', 'ns' => '203.0.113.1', 'active' => 'Y',
        ]));
        $slaveB = (int) DB::table('dns_slave')->insertGetId($this->ownedBy('clientB', [
            'server_id' => 1, 'origin' => 'slave-b.test.', 'ns' => '203.0.113.2', 'active' => 'Y',
        ]));

        foreach (['dns/soa', 'dns/records', 'dns/slaves'] as $route) {
            $this->getJson("/api/v1/{$route}", $this->tenantHeaders('admin'))
                ->assertOk()->assertJsonPath('meta.total', 2);
            $this->getJson("/api/v1/{$route}", $this->tenantHeaders('clientA'))
                ->assertOk()->assertJsonPath('meta.total', 1);
            $this->getJson("/api/v1/{$route}", $this->tenantHeaders('reseller'))
                ->assertOk()->assertJsonPath('meta.total', 1);
        }

        // B's zone (and its records) are invisible to A, incl. by id.
        $this->getJson("/api/v1/dns/soa/{$zoneB}", $this->tenantHeaders('clientA'))->assertStatus(404);
        $this->getJson("/api/v1/dns/records/{$recordB}", $this->tenantHeaders('clientA'))->assertStatus(404);
        $this->getJson("/api/v1/dns/slaves/{$slaveB}", $this->tenantHeaders('clientA'))->assertStatus(404);

        $this->getJson("/api/v1/dns/soa/{$zoneA}", $this->tenantHeaders('clientA'))->assertOk();
        $this->getJson("/api/v1/dns/records/{$recordA}", $this->tenantHeaders('clientA'))->assertOk();
        $this->getJson("/api/v1/dns/slaves/{$slaveA}", $this->tenantHeaders('reseller'))->assertOk();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function createZone(string $origin, string $tenant = 'clientA', string $kind = 'soa', array $body = [])
    {
        $payload = $kind === 'soa'
            ? ['server_id' => 1, 'origin' => $origin, 'ns' => 'ns1.provider.test', 'mbox' => 'hostmaster@provider.test']
            : ['server_id' => 1, 'origin' => $origin, 'ns' => '203.0.113.9'];

        return $this->postJson($kind === 'soa' ? '/api/v1/dns/soa' : '/api/v1/dns/slaves', array_merge($payload, $body), $this->tenantHeaders($tenant));
    }

    public function test_clients_cannot_take_zone_names_of_other_customers_or_of_the_server(): void
    {
        $this->seedZone('clientB', 'b-zone.test.');
        DB::table('dns_slave')->insert($this->ownedBy('clientB', ['server_id' => 1, 'origin' => 'b-slave.test.', 'ns' => '203.0.113.1', 'active' => 'Y']));
        $message = 'This zone name is reserved for the server or belongs to another customer (a zone with this name, above or below it exists).';

        foreach (['soa', 'slave'] as $kind) {
            // Below or above another customer's primary or secondary zone, and the server's own zones.
            // (a single label such as localhost already fails the name format of a primary zone)
            foreach (['shop.b-zone.test', 'mx.b-slave.test', 'localhost.localdomain', '127.in-addr.arpa', '255.in-addr.arpa', '0.in-addr.arpa', '10.in-addr.arpa'] as $origin) {
                $this->createZone($origin, 'clientA', $kind)->assertStatus(422)->assertJsonPath('errors.origin.0', $message);
            }
            $this->createZone('localhost', 'clientA', $kind)->assertStatus(422)->assertJsonValidationErrors('origin');
        }

        $this->createZone('own.test')->assertStatus(201);
        $this->createZone('5.168.192.in-addr.arpa')->assertStatus(201);
        // The reseller sees clientA's zones as its own; the admin any name.
        $this->createZone('www.own.test', 'reseller')->assertStatus(201);
        $this->createZone('shop.b-zone.test', 'admin')->assertStatus(201);
        $this->createZone('10.in-addr.arpa', 'admin', 'slave')->assertStatus(201);
    }

    public function test_a_zone_keeps_its_name_and_renames_follow_the_same_rule(): void
    {
        $this->seedZone('clientB', 'b-zone.test.');
        $own = $this->seedZone('clientA', 'shop.b-zone.test.');

        // A zone created before (for example by the admin) stays editable.
        $this->putJson("/api/v1/dns/soa/{$own}", ['origin' => 'shop.b-zone.test', 'ttl' => 7200], $this->tenantHeaders('clientA'))->assertOk();
        $this->putJson("/api/v1/dns/soa/{$own}", ['origin' => 'eshop.b-zone.test'], $this->tenantHeaders('reseller'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('origin');
        $this->putJson("/api/v1/dns/soa/{$own}", ['origin' => 'eshop.test'], $this->tenantHeaders('reseller'))->assertOk();
    }

    public function test_with_the_domain_module_zones_of_other_customers_stay_refused(): void
    {
        // ISPConfig leaves this to the domain module, whose form offers only the user's domains; the API takes any name.
        $this->seedZone('clientB', 'b-zone.test.');
        DB::table('sys_ini')->insert(['sysini_id' => 1, 'config' => "[domains]\nuse_domain_module=y\n"]);

        foreach (['soa', 'slave'] as $kind) {
            $this->createZone('shop.b-zone.test', 'clientA', $kind)->assertStatus(422)->assertJsonValidationErrors('origin');
        }
        $this->createZone('10.in-addr.arpa')->assertStatus(201);
        $this->createZone('localhost.localdomain')->assertStatus(422)->assertJsonValidationErrors('origin');
    }

    public function test_create_slave_zone_is_stamped_with_the_key_identity(): void
    {
        $this->postJson('/api/v1/dns/slaves', [
            'server_id' => 1,
            'origin' => 'client-slave.test',
            'ns' => '203.0.113.9',
            // Forged ownership must be ignored (FR-012).
            'sys_userid' => 1,
            'sys_groupid' => 1,
        ], $this->tenantHeaders('clientA'))->assertStatus(201);

        $this->assertDatabaseHas('dns_slave', [
            'origin' => 'client-slave.test.',
            'sys_userid' => $this->tenant('clientA')['userid'],
            'sys_groupid' => $this->tenant('clientA')['groupid'],
        ]);
    }

    /**
     * Owning-client assignment is the BaseModel scope boundary (the
     * applySysFieldDefaults keep-if-in-scope change): a non-admin key may not
     * hand a resource to a client outside its own scope. clientB is
     * independent of clientA, so its group is out of clientA's scope.
     */
    public function test_non_admin_cannot_assign_resource_to_an_out_of_scope_client(): void
    {
        $before = DB::table('dns_soa')->count();

        $this->postJson('/api/v1/dns/soa', [
            'server_id' => 1,
            'origin' => 'forbidden.test',
            'ns' => 'ns1.forbidden.test',
            'mbox' => 'hostmaster@forbidden.test',
            'client_id' => $this->tenant('clientB')['client_id'],
        ], $this->tenantHeaders('clientA'))
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('status', 403);

        // The guard fires before any DB write — no row and no datalog.
        $this->assertSame($before, DB::table('dns_soa')->count());
        $this->assertDatabaseMissing('dns_soa', ['origin' => 'forbidden.test.']);
    }

    /**
     * The in-scope "keep" path: a non-admin assigning a resource to its OWN
     * client succeeds and the row lands in its own group (201).
     */
    public function test_non_admin_may_assign_resource_to_its_own_client(): void
    {
        $id = $this->postJson('/api/v1/dns/soa', [
            'server_id' => 1,
            'origin' => 'mine.test',
            'ns' => 'ns1.mine.test',
            'mbox' => 'hostmaster@mine.test',
            'client_id' => $this->tenant('clientA')['client_id'],
        ], $this->tenantHeaders('clientA'))
            ->assertStatus(201)
            ->json('id');

        $row = DB::table('dns_soa')->where('id', $id)->first();
        $this->assertSame($this->tenant('clientA')['groupid'], (int) $row->sys_groupid);
        $this->assertSame($this->tenant('clientA')['userid'], (int) $row->sys_userid);
    }

    public function test_cross_tenant_zone_mutation_is_impossible(): void
    {
        $zoneB = $this->seedZone('clientB', 'b-zone.test.');
        $datalogCount = DB::table('sys_datalog')->count();

        $this->putJson("/api/v1/dns/soa/{$zoneB}", ['ttl' => 60], $this->tenantHeaders('clientA'))
            ->assertStatus(404);
        $this->deleteJson("/api/v1/dns/soa/{$zoneB}", [], $this->tenantHeaders('clientA'))
            ->assertStatus(404);

        $this->assertSame($datalogCount, DB::table('sys_datalog')->count());
        $this->assertDatabaseHas('dns_soa', ['id' => $zoneB, 'origin' => 'b-zone.test.']);
    }

    public function test_dns_template_reads_are_row_scoped_and_writes_admin_only(): void
    {
        // Admin-owned template (installer-style, no world read).
        $template = (int) DB::table('dns_template')->insertGetId([
            'sys_userid' => 1,
            'sys_groupid' => 1,
            'sys_perm_user' => 'riud',
            'sys_perm_group' => 'riud',
            'sys_perm_other' => '',
            'name' => 'Default',
            'fields' => 'DOMAIN,IP,NS1,NS2,EMAIL',
            'template' => '[ZONE]',
            'visible' => 'Y',
        ]);

        $this->getJson('/api/v1/dns/templates', $this->tenantHeaders('admin'))
            ->assertOk()->assertJsonPath('meta.total', 1);
        // Row-scoped read: an admin-owned template is simply absent.
        $this->getJson('/api/v1/dns/templates', $this->tenantHeaders('clientA'))
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson("/api/v1/dns/templates/{$template}", $this->tenantHeaders('clientA'))
            ->assertStatus(404);

        // Writes are hard-gated for non-admins (FR-017), even on ids the
        // client could never see.
        $this->postJson('/api/v1/dns/templates', ['name' => 'Mine'], $this->tenantHeaders('clientA'))
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->putJson("/api/v1/dns/templates/{$template}", ['name' => 'Hacked'], $this->tenantHeaders('reseller'))
            ->assertStatus(403);
        $this->deleteJson("/api/v1/dns/templates/{$template}", [], $this->tenantHeaders('clientA'))
            ->assertStatus(403);
    }
}
