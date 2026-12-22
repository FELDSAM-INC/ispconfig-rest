<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\DomainNamesSchema;
use Tests\Support\MailCompletionSchema;
use Tests\Support\TenantFixtures;
use Tests\Support\TenantSchema;
use Tests\TestCase;

/**
 * Mail routing a client key may not use for another customer's mail (ISPConfig 3.4 parity): transports only for
 * the key's own domains and with the nexthop formats of the panel, access rules only for addresses of its own mail
 * domains with OK or REJECT, and per-domain relay settings only with the relayhost limit. The formats hold for
 * every key, so no value adds lines to the Postfix maps.
 */
class MailRoutingOwnershipTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        MailCompletionSchema::create();
        TenantSchema::create();
        DomainNamesSchema::create();
        $this->seedTenants();

        if (! Schema::hasColumn('client', 'limit_relayhost')) {
            Schema::table('client', fn (Blueprint $table) => $table->string('limit_relayhost', 1)->default('n'));
        }

        foreach (['clientA', 'clientB', 'reseller'] as $tenant) {
            $this->assignServers($tenant, ['mail' => [1]]);
        }

        DB::table('server')->insert([
            'server_id' => 1, 'server_name' => 'mail1', 'mail_server' => 1, 'mirror_server_id' => 0, 'active' => 1,
        ]);
        DB::table('sys_ini')->insert(['sysini_id' => 1, 'config' => "[mail]\nshow_per_domain_relay_options=n\n"]);

        foreach (['clientA', 'reseller'] as $tenant) {
            $this->setClientLimit($tenant, 'limit_mailrouting', -1);
            $this->setClientLimit($tenant, 'limit_mail_wblist', -1);
            $this->setClientLimit($tenant, 'limit_maildomain', -1);
            $this->setClientLimit($tenant, 'limit_spamfilter_wblist', -1);
        }

        DB::table('dns_soa')->insert($this->ownedBy('clientA', ['origin' => 'azone.test.']));
        DB::table('mail_domain')->insert($this->ownedBy('clientA', ['server_id' => 1, 'domain' => 'a-mail.test', 'active' => 'y']));
        DB::table('web_domain')->insert($this->ownedBy('clientB', ['server_id' => 1, 'domain' => 'bsite.test', 'type' => 'vhost']));
        DB::table('mail_domain')->insert($this->ownedBy('clientB', ['server_id' => 1, 'domain' => 'b-mail.test', 'active' => 'y']));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function transport(array $body, string $tenant = 'clientA')
    {
        return $this->postJson('/api/v1/mail/transports', array_merge(['server_id' => 1], $body), $this->tenantHeaders($tenant));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    protected function accessRule(array $body, string $tenant = 'clientA')
    {
        return $this->postJson('/api/v1/mail/access-rules', array_merge(['server_id' => 1], $body), $this->tenantHeaders($tenant));
    }

    public function test_a_client_routes_only_its_own_domains_and_the_names_below_them(): void
    {
        foreach (['gmail.com', 'bsite.test', 'mx.bsite.test'] as $domain) {
            $this->transport(['domain' => $domain, 'transport' => 'smtp:[192.0.2.66]'])
                ->assertStatus(422)
                ->assertJsonPath('errors.domain.0', 'The domain must be one of your domains or a subdomain of it.');
        }

        $this->transport(['domain' => 'azone.test', 'transport' => 'smtp:[192.0.2.10]:25'])->assertStatus(201);
        $this->transport(['domain' => 'lists.azone.test', 'transport' => 'smtp:relay.azone.test'])->assertStatus(201);

        // A reseller routes the domains of its clients; the admin any domain.
        $this->transport(['domain' => 'old.azone.test', 'transport' => 'smtp:relay.example.net'], 'reseller')->assertStatus(201);
        $this->transport(['domain' => 'example.net', 'transport' => 'smtp:[192.0.2.66]'], 'admin')->assertStatus(201);
        // No key routes a domain of the domain blacklist (ISPConfig 3.4).
        $this->transport(['domain' => 'gmail.com', 'transport' => 'smtp:[192.0.2.66]'], 'admin')
            ->assertStatus(422)
            ->assertJsonPath('errors.domain.0', 'The domain gmail.com is on the domain blacklist (entry gmail.com in security/domain.blacklist).');
    }

    public function test_client_transports_use_the_formats_of_the_panel(): void
    {
        $refused = [
            'lmtp:unix:private/dovecot-lmtp' => 'Only the administrator can use the type custom.',
            'relay' => 'Only the administrator can use the type custom.',
            'smtp:-oProxyCommand' => null,
            'smtp:[-x]' => null,
            'smtp:host name' => null,
            ':somewhere' => null,
        ];

        foreach ($refused as $transport => $message) {
            $this->transport(['domain' => 'azone.test', 'transport' => $transport])
                ->assertStatus(422)
                ->assertJsonPath('errors.transport.0', $message ?? 'The destination is not valid for this type: a host name or IP address, optionally in brackets and with :port, a one-line text for the type error, nothing for the type null.');
        }

        foreach (['error:mail for this domain is disabled', ':', 'uucp:gateway.example.net', 'smtp:[2001:db8::25]:2525'] as $i => $transport) {
            $this->transport(['domain' => "n{$i}.azone.test", 'transport' => $transport])->assertStatus(201);
        }

        // The admin uses custom transports, but no key adds a line to the transport map.
        $this->transport(['domain' => 'azone.test', 'transport' => 'lmtp:unix:private/dovecot-lmtp'], 'admin')->assertStatus(201);
        $this->transport(['domain' => 'x.test', 'transport' => "smtp:[192.0.2.1]\ngmail.com smtp:[192.0.2.66]"], 'admin')
            ->assertStatus(422)
            ->assertJsonValidationErrors('transport');
    }

    public function test_a_client_cannot_change_a_transport_of_a_domain_it_does_not_own(): void
    {
        $foreign = (int) DB::table('mail_transport')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'domain' => 'gmail.com', 'transport' => 'smtp:[192.0.2.66]', 'active' => 'y', 'sort_order' => 5,
        ]), 'transport_id');
        $legacy = (int) DB::table('mail_transport')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'domain' => 'azone.test', 'transport' => 'relay:[mx.example.net]', 'active' => 'y', 'sort_order' => 5,
        ]), 'transport_id');

        $this->putJson("/api/v1/mail/transports/{$foreign}", ['active' => false], $this->tenantHeaders('clientA'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('domain');

        // A stored transport sent back unchanged stays editable (keep_stored_values).
        $this->putJson("/api/v1/mail/transports/{$legacy}", ['transport' => 'relay:[mx.example.net]', 'sort_order' => 3], $this->tenantHeaders('clientA'))
            ->assertOk()
            ->assertJsonPath('sort_order', 3);
        $this->putJson("/api/v1/mail/transports/{$legacy}", ['transport' => 'relay:[mx.example.org]'], $this->tenantHeaders('clientA'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('transport');
    }

    public function test_client_access_rules_cover_only_addresses_of_its_mail_domains(): void
    {
        $this->accessRule(['source' => 'ceo@b-mail.test', 'access' => 'REJECT'])
            ->assertStatus(422)
            ->assertJsonPath('errors.source.0', 'Invalid address: you have no permission for this domain.');
        $this->accessRule(['source' => 'a-mail.test', 'access' => 'REJECT'])
            ->assertStatus(422)
            ->assertJsonPath('errors.source.0', 'Invalid address: must be a valid email address.');
        $this->accessRule(['source' => '192.0.2.1', 'type' => 'client', 'access' => 'REJECT'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
        $this->accessRule(['source' => 'boss@a-mail.test', 'access' => 'DISCARD'])
            ->assertStatus(422)
            ->assertJsonPath('errors.access.0', 'The access value must be OK (whitelist) or REJECT (blacklist).');
        $this->accessRule(['source' => 'friend@a-mail.test', 'type' => 'sender', 'access' => 'OK'])
            ->assertStatus(422)
            ->assertJsonPath('errors.type.0', 'Sender whitelist entries can only be added by the administrator.');

        // Read access to another customer's mail domain (world-read) is not ownership.
        DB::table('mail_domain')->where('domain', 'b-mail.test')->update(['sys_perm_other' => 'r']);
        $this->accessRule(['source' => 'ceo@b-mail.test', 'access' => 'REJECT'])
            ->assertStatus(422)
            ->assertJsonPath('errors.source.0', 'Invalid address: you have no permission for this domain.');

        $this->accessRule(['source' => 'spam@a-mail.test', 'access' => 'REJECT'])->assertStatus(201);
        $this->accessRule(['source' => 'boss@a-mail.test', 'access' => 'OK'])->assertStatus(201);
        $this->accessRule(['source' => 'spammer@a-mail.test', 'type' => 'sender', 'access' => 'REJECT'])->assertStatus(201);
        $this->accessRule(['source' => 'news@a-mail.test', 'access' => 'REJECT'], 'reseller')->assertStatus(201);
    }

    public function test_access_rules_take_only_postfix_access_actions_and_one_line_sources(): void
    {
        foreach (['REDIRECT attacker@example.net', 'FILTER smtp:[192.0.2.66]', "REJECT\nb-mail.test OK", 'PREPEND X-Spam: no'] as $access) {
            $this->accessRule(['source' => 'x@example.net', 'access' => $access], 'admin')
                ->assertStatus(422)
                ->assertJsonValidationErrors('access');
        }

        $this->accessRule(['source' => "a@example.net\nb-mail.test", 'access' => 'REJECT'], 'admin')->assertStatus(422)->assertJsonValidationErrors('source');
        $this->accessRule(['source' => 'host name', 'type' => 'client', 'access' => 'REJECT'], 'admin')->assertStatus(422)->assertJsonValidationErrors('source');

        $this->accessRule(['source' => '192.0.2.1', 'type' => 'client', 'access' => '554 Go away'], 'admin')->assertStatus(201);
        $this->accessRule(['source' => 'example.net', 'type' => 'sender', 'access' => 'DISCARD'], 'admin')->assertStatus(201);
    }

    public function test_a_client_keeps_its_rules_but_cannot_widen_them(): void
    {
        $redirect = (int) DB::table('mail_access')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'source' => 'ceo@b-mail.test', 'access' => 'REDIRECT attacker@example.net', 'type' => 'recipient', 'active' => 'y',
        ]), 'access_id');
        $sender = (int) DB::table('mail_access')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'source' => 'friend@a-mail.test', 'access' => 'OK', 'type' => 'sender', 'active' => 'y',
        ]), 'access_id');

        $this->putJson("/api/v1/mail/access-rules/{$redirect}", ['active' => false], $this->tenantHeaders('clientA'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['access', 'source']);

        // A stored sender whitelist entry keeps its type, and its address.
        $this->putJson("/api/v1/mail/access-rules/{$sender}", ['active' => false], $this->tenantHeaders('clientA'))->assertOk();
        $this->putJson("/api/v1/mail/access-rules/{$sender}", ['source' => 'other@a-mail.test'], $this->tenantHeaders('clientA'))
            ->assertStatus(422)
            ->assertJsonPath('errors.type.0', 'Sender whitelist entries can only be added by the administrator.');
        $this->putJson("/api/v1/mail/access-rules/{$sender}", ['source' => 'other@a-mail.test'], $this->tenantHeaders('admin'))->assertOk();
    }

    public function test_spam_filter_lists_take_one_word_addresses_of_the_keys_own_users(): void
    {
        $user = (int) DB::table('spamfilter_users')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'email' => '@a-mail.test']));
        $wblist = fn (array $body, string $tenant = 'clientA') => $this->postJson('/api/v1/mail/spamfilter/wblist', array_merge(['server_id' => 1, 'wb' => 'W'], $body), $this->tenantHeaders($tenant));

        $wblist(['rid' => 0, 'email' => 'friend@example.net'])->assertStatus(422)->assertJsonValidationErrors('rid');

        foreach (['friend @example.net', "fri\tend@example.net", 'a"b@example.net', 'a\\b@example.net'] as $email) {
            $wblist(['rid' => $user, 'email' => $email], 'admin')->assertStatus(422)->assertJsonValidationErrors('email');
        }

        $wblist(['rid' => $user, 'email' => 'friend@example.net'])->assertStatus(201);
        $wblist(['rid' => 0, 'email' => '@example.org'], 'admin')->assertStatus(201);
    }

    public function test_clients_set_relay_settings_only_with_the_relayhost_limit(): void
    {
        $relay = ['relay_host' => '[192.0.2.25]:587', 'relay_user' => 'user@a.test', 'relay_pass' => 'secret'];

        $this->postJson('/api/v1/mail/domains', array_merge(['server_id' => 1, 'domain' => 'new-a.test', 'active' => true, 'dkim' => false], $relay), $this->tenantHeaders('clientA'))
            ->assertStatus(201);
        $this->assertDatabaseHas('mail_domain', ['domain' => 'new-a.test', 'relay_host' => '', 'relay_user' => '', 'relay_pass' => '']);

        $id = (int) DB::table('mail_domain')->where('domain', 'new-a.test')->value('domain_id');
        DB::table('mail_domain')->where('domain_id', $id)->update(['relay_host' => 'smtp.isp.example', 'relay_user' => 'u', 'relay_pass' => 'p']);

        $this->putJson("/api/v1/mail/domains/{$id}", $relay, $this->tenantHeaders('clientA'))->assertOk();
        $this->assertDatabaseHas('mail_domain', ['domain_id' => $id, 'relay_host' => 'smtp.isp.example', 'relay_user' => 'u', 'relay_pass' => 'p']);

        // With the client limit and the system setting, the client sets them.
        DB::table('client')->where('client_id', $this->tenant('clientA')['client_id'])->update(['limit_relayhost' => 'y']);
        DB::table('sys_ini')->update(['config' => "[mail]\nshow_per_domain_relay_options=y\n"]);

        $this->putJson("/api/v1/mail/domains/{$id}", $relay, $this->tenantHeaders('clientA'))->assertOk();
        $this->assertDatabaseHas('mail_domain', ['domain_id' => $id, 'relay_host' => '[192.0.2.25]:587', 'relay_user' => 'user@a.test', 'relay_pass' => 'secret']);
    }

    public function test_relay_settings_are_one_line_postfix_values_for_every_key(): void
    {
        $id = (int) DB::table('mail_domain')->where('domain', 'a-mail.test')->value('domain_id');

        foreach ([
            'relay_host' => ['smtp.example.net extra', "smtp.example.net\n@b-mail.test [192.0.2.66]"],
            'relay_user' => ['user:name', "user\nother"],
            'relay_pass' => ["pass\n@b-mail.test user:pass"],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->putJson("/api/v1/mail/domains/{$id}", [$field => $value], $this->tenantHeaders('admin'))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors($field);
            }
        }

        $this->putJson("/api/v1/mail/domains/{$id}", ['relay_host' => '[192.0.2.25]:587, backup.example.net', 'relay_user' => 'u@example.net', 'relay_pass' => 'p ä:ss'], $this->tenantHeaders('admin'))
            ->assertOk();
        $this->assertDatabaseHas('mail_domain', ['domain_id' => $id, 'relay_host' => '[192.0.2.25]:587, backup.example.net']);
    }
}
