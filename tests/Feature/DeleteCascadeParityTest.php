<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClientSchema;
use Tests\Support\MailCompletionSchema;
use Tests\Support\SitesSchema;
use Tests\Support\TenantFixtures;
use Tests\Support\TenantSchema;
use Tests\Support\UsageSchema;
use Tests\TestCase;

/**
 * Deletes take the records along that ISPConfig 3.4 deletes with them (tools_mail::delete_mail_user_records,
 * client_del.php, tools_sites::delete_web_domain_children). Left behind, they would serve the next record of the same
 * name, also one of another client: a fetchmail account would deliver into the next mailbox of the address, a
 * transport would route the mail of the domain's next owner.
 */
class DeleteCascadeParityTest extends TestCase
{
    use RefreshDatabase;
    use TenantFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        ClientSchema::create();
        SitesSchema::create();
        MailCompletionSchema::create();
        UsageSchema::create();
        TenantSchema::create();
        $this->seedTenants();

        DB::table('server')->insert([
            'server_id' => 1, 'server_name' => 'host1', 'web_server' => 1, 'mail_server' => 1, 'mirror_server_id' => 0, 'active' => 1,
        ]);
    }

    /** @return list<string> "table dbidx" of the datalog delete entries */
    private function deleted(): array
    {
        return DB::table('sys_datalog')->where('action', 'd')->orderBy('datalog_id')->get()
            ->map(fn ($row) => $row->dbtable.' '.$row->dbidx)->all();
    }

    public function test_a_mailbox_takes_its_spamfilter_user_filters_and_fetchmail_accounts_along(): void
    {
        DB::table('mail_domain')->insert($this->ownedBy('clientA', ['server_id' => 1, 'domain' => 'a.test', 'active' => 'y']));
        $mailbox = (int) DB::table('mail_user')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'email' => 'box@a.test', 'login' => 'box@a.test',
        ]), 'mailuser_id');
        $spamfilterUser = (int) DB::table('spamfilter_users')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'email' => 'box@a.test', 'fullname' => 'box@a.test', 'local' => 'Y',
        ]), 'id');
        $otherSpamfilterUser = (int) DB::table('spamfilter_users')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'email' => 'other@a.test', 'fullname' => 'other@a.test', 'local' => 'Y',
        ]), 'id');
        $wblist = (int) DB::table('spamfilter_wblist')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'rid' => $spamfilterUser, 'wb' => 'W', 'email' => 'friend@b.test',
        ]), 'wblist_id');
        $filter = (int) DB::table('mail_user_filter')->insertGetId($this->ownedBy('clientA', [
            'mailuser_id' => $mailbox, 'rulename' => 'spam', 'source' => 'Subject', 'searchterm' => 'x', 'op' => 'contains', 'action' => 'delete', 'target' => '',
        ]), 'filter_id');
        $fetch = (int) DB::table('mail_get')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'type' => 'pop3', 'source_server' => 'pop.b.test', 'source_username' => 'u', 'source_password' => 'p', 'destination' => 'box@a.test',
        ]), 'mailget_id');
        $otherFetch = (int) DB::table('mail_get')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'type' => 'pop3', 'source_server' => 'pop.b.test', 'source_username' => 'v', 'source_password' => 'p', 'destination' => 'other@a.test',
        ]), 'mailget_id');

        $this->deleteJson("/api/v1/mail/users/{$mailbox}", [], $this->tenantHeaders('clientA'))->assertNoContent();

        $this->assertSame([
            "spamfilter_wblist wblist_id:{$wblist}",
            "spamfilter_users id:{$spamfilterUser}",
            "mail_user_filter filter_id:{$filter}",
            "mail_get mailget_id:{$fetch}",
            "mail_user mailuser_id:{$mailbox}",
        ], $this->deleted());
        $this->assertDatabaseHas('spamfilter_users', ['id' => $otherSpamfilterUser]);
        $this->assertDatabaseHas('mail_get', ['mailget_id' => $otherFetch]);
    }

    public function test_a_client_takes_its_transports_spamfilter_policies_and_webdav_users_along(): void
    {
        $transport = (int) DB::table('mail_transport')->insertGetId($this->ownedBy('clientB', [
            'server_id' => 1, 'domain' => 'b.test', 'transport' => 'smtp:[mx.b.test]', 'active' => 'y',
        ]), 'transport_id');
        $policy = (int) DB::table('spamfilter_policy')->insertGetId($this->ownedBy('clientB', ['policy_name' => 'mine']), 'id');
        $webdav = (int) DB::table('webdav_user')->insertGetId($this->ownedBy('clientB', [
            'server_id' => 1, 'parent_domain_id' => 0, 'username' => 'dav', 'dir' => 'dav',
        ]), 'webdav_user_id');
        $othersTransport = (int) DB::table('mail_transport')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'domain' => 'a.test', 'transport' => 'smtp:[mx.a.test]', 'active' => 'y',
        ]), 'transport_id');

        $this->deleteJson('/api/v1/clients/'.$this->tenant('clientB')['client_id'], [], $this->tenantHeaders('admin'))
            ->assertNoContent();

        $this->assertDatabaseMissing('mail_transport', ['transport_id' => $transport]);
        $this->assertDatabaseMissing('spamfilter_policy', ['id' => $policy]);
        $this->assertDatabaseMissing('webdav_user', ['webdav_user_id' => $webdav]);
        $this->assertDatabaseHas('mail_transport', ['transport_id' => $othersTransport]);
        foreach (["mail_transport transport_id:{$transport}", "spamfilter_policy id:{$policy}", "webdav_user webdav_user_id:{$webdav}"] as $entry) {
            $this->assertContains($entry, $this->deleted());
        }
    }

    public function test_a_website_and_a_child_domain_take_their_folders_and_traffic_along(): void
    {
        $site = (int) DB::table('web_domain')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'domain' => 'a.test', 'type' => 'vhost', 'parent_domain_id' => 0, 'document_root' => '/var/www/a.test', 'system_user' => 'web1', 'system_group' => 'client1',
        ]), 'domain_id');
        $child = (int) DB::table('web_domain')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'domain' => 'shop.a.test', 'type' => 'vhostsubdomain', 'parent_domain_id' => $site, 'document_root' => '/var/www/a.test', 'system_user' => 'web1', 'system_group' => 'client1',
        ]), 'domain_id');
        $alias = (int) DB::table('web_domain')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'domain' => 'a-alias.test', 'type' => 'alias', 'parent_domain_id' => $site,
        ]), 'domain_id');
        $childFolder = (int) DB::table('web_folder')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $child, 'path' => 'admin']), 'web_folder_id');
        $childFolderUser = (int) DB::table('web_folder_user')->insertGetId($this->ownedBy('clientA', [
            'server_id' => 1, 'web_folder_id' => $childFolder, 'username' => 'boss',
        ]), 'web_folder_user_id');
        $aliasFolder = (int) DB::table('web_folder')->insertGetId($this->ownedBy('clientA', ['server_id' => 1, 'parent_domain_id' => $alias, 'path' => 'x']), 'web_folder_id');
        // a-alias.test is also a website on another server: its statistics stay.
        DB::table('web_domain')->insert($this->ownedBy('clientB', ['server_id' => 2, 'domain' => 'a-alias.test', 'type' => 'vhost', 'parent_domain_id' => 0]));
        foreach (['a.test', 'shop.a.test', 'a-alias.test', 'b.test'] as $host) {
            DB::table('web_traffic')->insert(['hostname' => $host, 'traffic_date' => '2026-12-01', 'traffic_bytes' => 100]);
        }

        $this->deleteJson("/api/v1/sites/web-child-domains/{$alias}", [], $this->tenantHeaders('clientA'))->assertNoContent();

        $this->assertSame(["web_folder web_folder_id:{$aliasFolder}", "web_domain domain_id:{$alias}"], $this->deleted());
        $this->assertSame(['a-alias.test', 'a.test', 'b.test', 'shop.a.test'], DB::table('web_traffic')->orderBy('hostname')->pluck('hostname')->all());

        $this->deleteJson("/api/v1/sites/web-domains/{$site}", [], $this->tenantHeaders('clientA'))->assertNoContent();

        $deleted = $this->deleted();
        $this->assertContains("web_folder_user web_folder_user_id:{$childFolderUser}", $deleted);
        $this->assertContains("web_folder web_folder_id:{$childFolder}", $deleted);
        $this->assertLessThan(array_search("web_domain domain_id:{$child}", $deleted), array_search("web_folder web_folder_id:{$childFolder}", $deleted));
        $this->assertSame(['a-alias.test', 'b.test'], DB::table('web_traffic')->orderBy('hostname')->pluck('hostname')->all());
    }
}
