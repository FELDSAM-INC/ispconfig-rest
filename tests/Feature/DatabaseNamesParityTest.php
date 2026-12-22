<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\SitesApiTestCase;

/**
 * Database and database user names and remote hosts follow ISPConfig 3.4 (database_edit.php,
 * database_user_edit.php, validate_database::valid_ip_list).
 */
class DatabaseNamesParityTest extends SitesApiTestCase
{
    private function create(array $fields): TestResponse
    {
        $user = (int) DB::table('web_database_user')->insertGetId([
            'sys_userid' => 1, 'sys_groupid' => 5, 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
            'server_id' => 0, 'database_user' => uniqid('c3u'), 'database_user_prefix' => 'c3', 'database_password' => '*HASH',
        ], 'database_user_id');

        return $this->postJson('/api/v1/sites/databases', $fields + [
            'server_id' => 1, 'parent_domain_id' => $this->seedVhost(['domain' => uniqid('s').'.test', 'sys_groupid' => 5]),
            'database_user_id' => $user,
        ], $this->authHeaders());
    }

    public function test_a_prefix_that_ends_in_a_digit_takes_no_name_that_starts_with_one(): void
    {
        // c3 + 2wp would be the name c32wp, which client 32 gets for its database wp.
        $this->create(['database_name' => '2wp'])->assertStatus(422)->assertJsonValidationErrors('database_name');
        $this->create(['database_name' => 'wp2'])->assertCreated()->assertJsonPath('database_name_full', 'c3wp2');

        $this->postJson('/api/v1/sites/database-users', ['database_user' => '2admin', 'database_password' => 'Sup3rSecret', 'client_id' => 4], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('database_user');
        $this->postJson('/api/v1/sites/database-users', ['database_user' => 'admin2', 'database_password' => 'Sup3rSecret', 'client_id' => 4], $this->authHeaders())
            ->assertCreated();
    }

    public function test_system_databases_are_refused_in_any_case_and_underscores_count_twice(): void
    {
        DB::table('sys_ini')->where('sysini_id', 1)->update(['config' => str_replace('dbname_prefix=c[CLIENTID]', 'dbname_prefix=', (string) DB::table('sys_ini')->value('config'))]);

        foreach (['SYS', 'Information_Schema', 'performance_schema', 'MySQL', 'template1'] as $name) {
            $this->create(['database_name' => $name])->assertStatus(422)->assertJsonValidationErrors('database_name');
        }

        // 42 characters with 21 underscores: 63 escaped characters fit, one more underscore does not.
        $this->create(['database_name' => str_repeat('a_', 21)])->assertCreated();
        $this->create(['database_name' => str_repeat('a_', 21).'_'])->assertStatus(422)->assertJsonValidationErrors('database_name');
    }

    public function test_remote_hosts_are_ip_addresses_or_host_names(): void
    {
        foreach (['%', 'db host.test', "192.0.2.1'@'%", '192.0.2.0/24'] as $hosts) {
            $this->create(['database_name' => 'remote'.md5($hosts), 'remote_access' => true, 'remote_ips' => $hosts])
                ->assertStatus(422)->assertJsonValidationErrors('remote_ips');
        }
        $this->create(['database_name' => 'remoteok', 'remote_access' => true, 'remote_ips' => '192.0.2.1, 2001:db8::1,db.example.test'])->assertCreated();
    }
}
