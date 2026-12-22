<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ServerSchema;
use Tests\Support\SitesSchema;
use Tests\Support\TenantFixtures;
use Tests\Support\TenantSchema;
use Tests\Support\UsageSchema;
use Tests\TestCase;

/**
 * A website update takes the records along that ISPConfig 3.4 updates with it (sites_web_vhost_domain_plugin,
 * web_vhost_domain_edit.php onAfterDatalogSave): a rename renames the child domains, the SSL domain, open_basedir and
 * the traffic statistics; backup settings go to the databases, addresses to the vhost children, a PHP change writes
 * the shell users and cron jobs again; a move to another client moves the files into the client's group and path.
 */
class WebsiteUpdateFollowUpsTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    private int $site;

    protected function setUp(): void
    {
        parent::setUp();

        SitesSchema::create();
        ServerSchema::create();
        UsageSchema::create();
        TenantSchema::create();
        $this->seedTenants();

        DB::table('server')->insert([
            'server_id' => 1, 'server_name' => 'web1', 'web_server' => 1, 'mail_server' => 0, 'db_server' => 0, 'mirror_server_id' => 0, 'active' => 1,
            'config' => "[web]\nserver_type=apache\nwebsite_path=/var/www/clients/client[client_id]/web[website_id]\nphp_open_basedir=[website_path]/web:[website_path]/private:/tmp\nenable_sni=y\nhtaccess_allow_override=All\n",
        ]);

        $client = $this->tenant('clientA')['client_id'];
        $this->site = (int) DB::table('web_domain')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'ip_address' => '*', 'ipv6_address' => '', 'domain' => 'a.test', 'type' => 'vhost', 'parent_domain_id' => 0,
            'vhost_type' => 'name', 'hd_quota' => -1, 'traffic_quota' => -1, 'active' => 'y', 'php' => 'php-fpm', 'server_php_id' => 0,
            'pm' => 'ondemand', 'pm_max_children' => 10, 'pm_start_servers' => 2, 'pm_min_spare_servers' => 1, 'pm_max_spare_servers' => 5,
            'pm_process_idle_timeout' => 10, 'allow_override' => 'All', 'ssl_domain' => 'www.a.test', 'backup_interval' => 'none', 'backup_copies' => 1,
            'system_user' => 'web1', 'system_group' => "client{$client}", 'document_root' => "/var/www/clients/client{$client}/web1",
            'php_open_basedir' => "/var/www/clients/client{$client}/web1/web:/var/www/a.test/private:/tmp",
        ]), 'domain_id');
        DB::table('web_domain')->where('domain_id', $this->site)->update(['system_user' => "web{$this->site}", 'document_root' => "/var/www/clients/client{$client}/web{$this->site}"]);
    }

    private function child(string $domain, string $type, array $attrs = []): int
    {
        return (int) DB::table('web_domain')->insertGetId($this->ownedBy('clientA', array_merge([
            'server_id' => 1, 'domain' => $domain, 'type' => $type, 'parent_domain_id' => $this->site, 'ip_address' => '*', 'ipv6_address' => '',
            'active' => 'y', 'web_folder' => '', 'document_root' => DB::table('web_domain')->where('domain_id', $this->site)->value('document_root'),
        ], $attrs)), 'domain_id');
    }

    /** @return array<string, mixed> the 'new' record of the last datalog entry of a row */
    private function logged(string $table, string $dbidx): array
    {
        $row = DB::table('sys_datalog')->where('dbtable', $table)->where('dbidx', $dbidx)->orderByDesc('datalog_id')->first();
        $this->assertNotNull($row, "no datalog entry for {$table} {$dbidx}");

        return unserialize($row->data)['new'];
    }

    public function test_a_renamed_website_renames_its_children_ssl_domain_open_basedir_and_traffic(): void
    {
        $shop = $this->child('shop.a.test', 'vhostsubdomain', ['web_folder' => 'shop']);
        $sub = $this->child('blog.a.test', 'subdomain');
        $alias = $this->child('other.test', 'alias');
        foreach (['a.test', 'shop.a.test', 'other.test', 'b.test'] as $host) {
            DB::table('web_traffic')->insert(['hostname' => $host, 'traffic_date' => '2026-12-01', 'traffic_bytes' => strlen($host)]);
        }

        $this->putJson("/api/v1/sites/web-domains/{$this->site}", ['domain' => 'b.test'], $this->tenantHeaders('admin'))->assertOk();

        $site = $this->logged('web_domain', "domain_id:{$this->site}");
        $this->assertSame('www.b.test', $site['ssl_domain']);
        $this->assertStringContainsString('/var/www/b.test/private', $site['php_open_basedir']);
        $this->assertSame('shop.b.test', $this->logged('web_domain', "domain_id:{$shop}")['domain']);
        $this->assertSame('blog.b.test', $this->logged('web_domain', "domain_id:{$sub}")['domain']);
        $this->assertSame('other.test', DB::table('web_domain')->where('domain_id', $alias)->value('domain'));
        $this->assertSame(
            ['b.test' => 6, 'other.test' => 10, 'shop.b.test' => 11],
            DB::table('web_traffic')->orderBy('hostname')->pluck('traffic_bytes', 'hostname')->map(fn ($bytes) => (int) $bytes)->all(),
        );
    }

    public function test_backup_settings_addresses_and_php_reach_the_dependent_records(): void
    {
        $database = (int) DB::table('web_database')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $this->site, 'database_name' => 'c1db']), 'database_id');
        $child = $this->child('shop.a.test', 'vhostsubdomain', ['web_folder' => 'shop']);
        $shell = (int) DB::table('shell_user')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $this->site, 'username' => 'c1shell', 'active' => 'y']), 'shell_user_id');
        $cronWithPhp = (int) DB::table('cron')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $this->site, 'type' => 'chrooted', 'command' => '[php] cron.php', 'active' => 'y']), 'id');
        $cronPlain = (int) DB::table('cron')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $this->site, 'type' => 'url', 'command' => 'https://a.test/cron', 'active' => 'y']), 'id');
        DB::table('server_php')->insert(['server_php_id' => 7, 'server_id' => 1, 'client_id' => 0, 'name' => 'PHP 8.4', 'php_fpm_init_script' => 'php8.4-fpm', 'php_fpm_ini_dir' => '/etc/php/8.4/fpm', 'php_fpm_pool_dir' => '/etc/php/8.4/fpm/pool.d', 'active' => 'y']);

        $this->putJson("/api/v1/sites/web-domains/{$this->site}", ['backup_interval' => 'daily', 'backup_copies' => 3, 'server_php_id' => 7], $this->tenantHeaders('admin'))->assertOk();

        $this->assertSame(['daily', 3], [($db = $this->logged('web_database', "database_id:{$database}"))['backup_interval'], (int) $db['backup_copies']]);
        $this->putJson("/api/v1/sites/web-domains/{$this->site}/backup-settings", ['backup_interval' => 'weekly'], $this->tenantHeaders('admin'))->assertOk();
        $this->assertSame('weekly', $this->logged('web_database', "database_id:{$database}")['backup_interval']);
        $this->logged('shell_user', "shell_user_id:{$shell}");
        $this->logged('cron', "id:{$cronWithPhp}");
        $this->assertSame(0, DB::table('sys_datalog')->where('dbtable', 'cron')->where('dbidx', "id:{$cronPlain}")->count());
        $this->assertSame(0, DB::table('sys_datalog')->where('dbtable', 'web_domain')->where('dbidx', "domain_id:{$child}")->count());

        DB::table('server_ip')->insert(['server_id' => 1, 'client_id' => 0, 'ip_type' => 'IPv4', 'ip_address' => '192.0.2.10', 'virtualhost' => 'y']);
        $this->putJson("/api/v1/sites/web-domains/{$this->site}", ['ip_address' => '192.0.2.10'], $this->tenantHeaders('admin'))->assertOk();
        $this->assertSame('192.0.2.10', $this->logged('web_domain', "domain_id:{$child}")['ip_address']);
    }

    public function test_a_website_moved_to_another_client_moves_into_its_group_and_path(): void
    {
        $old = (string) DB::table('web_domain')->where('domain_id', $this->site)->value('document_root');
        $ftp = (int) DB::table('ftp_user')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $this->site, 'username' => 'c1ftp', 'uid' => "web{$this->site}", 'gid' => 'clientX', 'dir' => "{$old}/web/upload"]), 'ftp_user_id');
        $shell = (int) DB::table('shell_user')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $this->site, 'username' => 'c1shell', 'puser' => "web{$this->site}", 'pgroup' => 'clientX', 'dir' => $old, 'active' => 'y']), 'shell_user_id');
        $cron = (int) DB::table('cron')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $this->site, 'type' => 'full', 'command' => '/bin/true', 'active' => 'y']), 'id');
        $child = $this->child('shop.a.test', 'vhostsubdomain', ['web_folder' => 'shop']);
        DB::table('client')->where('client_id', $this->tenant('clientB')['client_id'])->update(['limit_cron_type' => 'chrooted']);
        $clientB = $this->tenant('clientB')['client_id'];
        $new = "/var/www/clients/client{$clientB}/web{$this->site}";

        $this->putJson("/api/v1/sites/web-domains/{$this->site}", ['sys_groupid' => $this->tenant('clientB')['groupid']], $this->tenantHeaders('admin'))->assertOk();

        $site = $this->logged('web_domain', "domain_id:{$this->site}");
        $this->assertSame(["client{$clientB}", $new], [$site['system_group'], $site['document_root']]);
        $this->assertSame("{$new}/web:/var/www/a.test/private:/tmp", $site['php_open_basedir']);
        $this->assertSame(["client{$clientB}", "{$new}/web/upload"], [($row = $this->logged('ftp_user', "ftp_user_id:{$ftp}"))['gid'], $row['dir']]);
        $this->assertSame(["client{$clientB}", $new], [($row = $this->logged('shell_user', "shell_user_id:{$shell}"))['pgroup'], $row['dir']]);
        $this->assertSame('chrooted', $this->logged('cron', "id:{$cron}")['type']);
        $this->assertSame([$new, "client{$clientB}"], [($row = $this->logged('web_domain', "domain_id:{$child}"))['document_root'], $row['system_group']]);
        $this->assertStringStartsWith("{$new}/shop", $row['php_open_basedir']);
    }

    public function test_the_renamed_child_domains_pass_the_checks_of_a_direct_write(): void
    {
        $this->child('shop.a.test', 'vhostsubdomain', ['web_folder' => 'shop']);
        DB::table('web_domain')->insert($this->ownedBy('clientB', [
            'server_id' => 1, 'ip_address' => '192.0.2.50', 'domain' => 'shop.b.test', 'type' => 'vhost', 'parent_domain_id' => 0, 'active' => 'y',
        ]));
        DB::table('web_traffic')->insert(['hostname' => 'shop.b.test', 'traffic_date' => '2026-12-01', 'traffic_bytes' => 7]);

        // shop.b.test is a website of client B: the reseller of client A cannot take it through a rename.
        $this->putJson("/api/v1/sites/web-domains/{$this->site}", ['domain' => 'b.test'], $this->tenantHeaders('reseller'))
            ->assertStatus(422)->assertJsonValidationErrors('domain');
        $this->assertSame(0, DB::table('sys_datalog')->count());

        // The administrator may, on another address; client B's traffic statistics stay its own, and those of the
        // vacated name shop.a.test are not left for its next holder.
        DB::table('web_traffic')->insert(['hostname' => 'shop.a.test', 'traffic_date' => '2026-12-01', 'traffic_bytes' => 3]);
        $this->putJson("/api/v1/sites/web-domains/{$this->site}", ['domain' => 'b.test'], $this->tenantHeaders('admin'))->assertOk();
        $this->assertSame(7, (int) DB::table('web_traffic')->where('hostname', 'shop.b.test')->value('traffic_bytes'));
        $this->assertSame(0, DB::table('web_traffic')->where('hostname', 'shop.a.test')->count());

        // The same name on the same server and address is refused like a direct write.
        $other = $this->child('blog.b.test', 'subdomain');
        DB::table('web_domain')->insert($this->ownedBy('clientA', ['server_id' => 1, 'ip_address' => '*', 'domain' => 'blog.c.test', 'type' => 'alias', 'parent_domain_id' => 0, 'active' => 'y']));
        $this->putJson("/api/v1/sites/web-domains/{$this->site}", ['domain' => 'c.test'], $this->tenantHeaders('admin'))->assertStatus(409);
        $this->assertSame('blog.b.test', DB::table('web_domain')->where('domain_id', $other)->value('domain'));
    }
}
