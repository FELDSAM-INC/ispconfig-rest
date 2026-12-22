<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ServerSchema;
use Tests\Support\SitesSchema;
use Tests\Support\SystemSchema;
use Tests\Support\TenantFixtures;
use Tests\Support\TenantSchema;
use Tests\TestCase;

/**
 * The options of a website are those ISPConfig 3.4 offers (custom_datasource web_domain_ips and
 * web_domain_directive_snippets, system::is_blacklisted_web_path, the 3.4 field formats), so no value reaches the web
 * server configuration that the panel would not write.
 */
class WebsiteOptionsParityTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        SitesSchema::create();
        ServerSchema::create();
        SystemSchema::create();
        TenantSchema::create();
        $this->seedTenants();
        foreach (['clientA', 'clientB', 'reseller'] as $tenant) {
            $this->assignServers($tenant, ['web' => [1]]);
        }

        DB::table('server')->insert([
            'server_id' => 1, 'server_name' => 'web1', 'web_server' => 1, 'mail_server' => 0, 'db_server' => 0, 'mirror_server_id' => 0, 'active' => 1,
            'config' => "[web]\nserver_type=apache\nwebsite_path=/var/www/clients/client[client_id]/web[website_id]\nphp_open_basedir=[website_path]/web:[website_path]/tmp\nenable_sni=y\nenable_ip_wildcard=y\n[server]\nip_address=192.0.2.1\n",
        ]);
        foreach ([['192.0.2.10', 0], ['192.0.2.11', $this->tenant('clientA')['client_id']], ['192.0.2.12', $this->tenant('clientB')['client_id']]] as [$ip, $client]) {
            DB::table('server_ip')->insert(['server_id' => 1, 'client_id' => $client, 'ip_type' => 'IPv4', 'ip_address' => $ip, 'virtualhost' => 'y']);
        }
        DB::table('server_ip')->insert(['server_id' => 1, 'client_id' => 0, 'ip_type' => 'IPv6', 'ip_address' => '2001:db8::10', 'virtualhost' => 'y']);
        DB::table('sys_ini')->updateOrInsert(['sysini_id' => 1], ['config' => "[sites]\ndbname_prefix=c[CLIENTID]\nreseller_can_use_options=y\n"]);
    }

    private function vhost(string $owner, array $attrs = []): int
    {
        return (int) DB::table('web_domain')->insertGetId($this->ownedBy($owner, array_merge([
            'server_id' => 1, 'ip_address' => '*', 'ipv6_address' => '', 'domain' => 'site.test', 'type' => 'vhost',
            'parent_domain_id' => 0, 'vhost_type' => 'name', 'hd_quota' => -1, 'traffic_quota' => -1, 'active' => 'y',
            'document_root' => '/var/www/clients/client1/web1', 'system_user' => 'web1', 'system_group' => 'client1',
            'php' => 'php-fpm', 'server_php_id' => 0, 'directive_snippets_id' => 0, 'pm' => 'ondemand', 'pm_max_children' => 10,
            'pm_start_servers' => 2, 'pm_min_spare_servers' => 1, 'pm_max_spare_servers' => 5, 'pm_process_idle_timeout' => 10,
            'php_open_basedir' => '/var/www/clients/client1/web1/web', 'allow_override' => 'All', 'web_folder' => '',
        ], $attrs)), 'domain_id');
    }

    public function test_a_website_uses_only_the_addresses_of_its_server_the_account_may_use(): void
    {
        $client = $this->tenantHeaders('clientA');

        foreach (['192.0.2.12', '198.51.100.7', '* *:8443', '192.0.2.10:80'] as $ip) {
            $this->postJson('/api/v1/sites/web-domains', ['domain' => 'a'.md5($ip).'.test', 'ip_address' => $ip], $client)
                ->assertStatus(422)->assertJsonValidationErrors('ip_address');
        }
        $this->postJson('/api/v1/sites/web-domains', ['domain' => 'v6.test', 'ipv6_address' => '2001:db8::99'], $client)
            ->assertStatus(422)->assertJsonValidationErrors('ipv6_address');
        foreach (['192.0.2.10', '192.0.2.11', '*'] as $n => $ip) {
            $this->postJson('/api/v1/sites/web-domains', ['domain' => "ok{$n}.test", 'ip_address' => $ip, 'ipv6_address' => '2001:db8::10'], $client)->assertCreated();
        }

        // The administrator uses every address of the server, still only of the server.
        $admin = $this->tenantHeaders('admin');
        $this->postJson('/api/v1/sites/web-domains', ['server_id' => 1, 'domain' => 'admin.test', 'ip_address' => '192.0.2.12'], $admin)->assertCreated();
        $this->postJson('/api/v1/sites/web-domains', ['server_id' => 1, 'domain' => 'admin2.test', 'ip_address' => '198.51.100.7'], $admin)
            ->assertStatus(422)->assertJsonValidationErrors('ip_address');

        // A stored address stays valid.
        $site = $this->vhost('admin', ['domain' => 'old.test', 'ip_address' => '198.51.100.7']);
        $this->putJson("/api/v1/sites/web-domains/{$site}", ['ip_address' => '198.51.100.7', 'active' => false], $admin)->assertOk();
    }

    public function test_a_website_uses_only_directive_snippets_offered_to_customers(): void
    {
        $offered = (int) DB::table('directive_snippets')->insertGetId(['name' => 'cache', 'type' => 'apache', 'snippet' => 'Header set X 1', 'customer_viewable' => 'y', 'active' => 'y'], 'directive_snippets_id');
        $hidden = (int) DB::table('directive_snippets')->insertGetId(['name' => 'internal', 'type' => 'apache', 'snippet' => 'ProxyPass / unix:/run/x.sock|http://x/', 'customer_viewable' => 'n', 'active' => 'y'], 'directive_snippets_id');
        $inactive = (int) DB::table('directive_snippets')->insertGetId(['name' => 'old', 'type' => 'apache', 'snippet' => '', 'customer_viewable' => 'y', 'active' => 'n'], 'directive_snippets_id');
        $nginx = (int) DB::table('directive_snippets')->insertGetId(['name' => 'nginx', 'type' => 'nginx', 'snippet' => '', 'customer_viewable' => 'y', 'active' => 'y'], 'directive_snippets_id');
        DB::table('client')->where('client_id', $this->tenant('clientA')['client_id'])->update(['limit_directive_snippets' => 'y']);
        $site = $this->vhost('clientA');

        foreach ([$hidden, $inactive, $nginx, 999] as $snippet) {
            foreach (['clientA', 'admin'] as $key) {
                $this->putJson("/api/v1/sites/web-domains/{$site}", ['directive_snippets_id' => $snippet], $this->tenantHeaders($key))
                    ->assertStatus(422)->assertJsonValidationErrors('directive_snippets_id');
            }
        }
        $this->putJson("/api/v1/sites/web-domains/{$site}", ['directive_snippets_id' => $offered], $this->tenantHeaders('clientA'))->assertOk();
    }

    public function test_a_vhost_subdomain_serves_none_of_the_websites_own_folders(): void
    {
        $site = $this->vhost('clientA');
        $client = $this->tenantHeaders('clientA');
        $child = ['type' => 'vhostsubdomain', 'parent_domain_id' => $site];

        foreach (['ssl', 'Log/old', '/backup', 'private/..', '.', 'private', 'tmp/sessions', 'webdav'] as $n => $folder) {
            $this->postJson('/api/v1/sites/web-domains', $child + ['domain' => "s{$n}.site.test", 'web_folder' => $folder], $client)
                ->assertStatus(422)->assertJsonValidationErrors('web_folder');
        }
        $this->postJson('/api/v1/sites/web-domains', $child + ['domain' => 'shop.site.test', 'web_folder' => '/Shop/'], $client)->assertCreated();
        $this->assertSame('shop', DB::table('web_domain')->where('domain', 'shop.site.test')->value('web_folder'));
    }

    public function test_options_follow_the_formats_of_ispconfig_3_4(): void
    {
        $site = $this->vhost('reseller', ['php_open_basedir' => '/var/www/old/../web']);
        $reseller = $this->tenantHeaders('reseller');

        foreach ([['jailkit_chroot_app_sections', '-v basicshell'], ['jailkit_chroot_app_sections', 'basicshell --config=/tmp/x'],
            ['jailkit_chroot_app_programs', '/usr/bin/php -x'], ['php_open_basedir', '/var/www/../etc'], ['php_open_basedir', 'relative/path']] as [$field, $value]) {
            $this->putJson("/api/v1/sites/web-domains/{$site}", [$field => $value], $reseller)
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->putJson("/api/v1/sites/web-domains/{$site}", [
            'jailkit_chroot_app_sections' => 'basicshell editors', 'jailkit_chroot_app_programs' => '/usr/bin/php-cli',
            'php_open_basedir' => '/var/www/old/../web',
        ], $reseller)->assertOk();
    }

    public function test_directives_on_the_directive_blacklist_are_the_administrators(): void
    {
        config(['api.directive_blacklist_dir' => '/nonexistent/security']);
        $site = $this->vhost('reseller');
        $reseller = $this->tenantHeaders('reseller');

        foreach ([
            ['apache_directives', "Header set X 1\nCustomLog /var/www/clients/client9/web9/web/index.php combined"],
            ['apache_directives', 'Include /etc/passwd'],
            ['apache_directives', "RewriteEngine on\nRewriteMap run prg:/tmp/x.sh"],
            ['apache_directives', "  'LoadModule' x_module /tmp/x.so"],
            ['apache_directives', "Header set X 1\n".'  ${SOME_VARIABLE} on'],
            ['apache_directives', 'ErrorLog \\\n /tmp/x'],
            ['nginx_directives', 'location /x { error_log /var/www/other/web/x.php; }'],
            ['proxy_directives', 'access_log /tmp/x;'],
        ] as [$field, $value]) {
            $this->putJson("/api/v1/sites/web-domains/{$site}", [$field => $value], $reseller)
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->putJson("/api/v1/sites/web-domains/{$site}", [
            'apache_directives' => "Header set X-Frame-Options DENY\nRewriteEngine on", 'nginx_directives' => 'access_log off;',
        ], $reseller)->assertOk();
        $this->putJson("/api/v1/sites/web-domains/{$site}", ['apache_directives' => 'ErrorLog /var/log/site.log'], $this->tenantHeaders('admin'))->assertOk();
    }

    public function test_a_readable_directive_blacklist_replaces_the_built_in_one(): void
    {
        $dir = sys_get_temp_dir().'/ispconfig-rest-directives-'.uniqid();
        mkdir($dir);
        file_put_contents("{$dir}/apache_directives.blacklist", "/^\\s*Header\\b/mi\n");
        config(['api.directive_blacklist_dir' => $dir]);
        $site = $this->vhost('reseller');

        try {
            $this->putJson("/api/v1/sites/web-domains/{$site}", ['apache_directives' => 'Header set X 1'], $this->tenantHeaders('reseller'))
                ->assertStatus(422)->assertJsonValidationErrors('apache_directives');
            $this->app->forgetScopedInstances();
            $this->putJson("/api/v1/sites/web-domains/{$site}", ['apache_directives' => 'CustomLog /tmp/x combined'], $this->tenantHeaders('reseller'))->assertOk();
        } finally {
            unlink("{$dir}/apache_directives.blacklist");
            rmdir($dir);
        }
    }
}
