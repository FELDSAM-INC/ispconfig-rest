<?php

namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tables App\Support\DomainOwnership reads, for module tests whose schema lacks them: websites, DNS zones,
 * secondary zones, client domains and the system settings. hasTable-guarded and minimal, so call it after the
 * module schemas: a fuller table created by another schema wins.
 */
class DomainNamesSchema
{
    public static function create(): void
    {
        $sys = function (Blueprint $table): void {
            $table->unsignedInteger('sys_userid')->default(0);
            $table->unsignedInteger('sys_groupid')->default(0);
            $table->string('sys_perm_user', 5)->default('');
            $table->string('sys_perm_group', 5)->default('');
            $table->string('sys_perm_other', 5)->default('');
        };

        if (! Schema::hasTable('web_domain')) {
            Schema::create('web_domain', function (Blueprint $table) use ($sys): void {
                $table->increments('domain_id');
                $sys($table);
                $table->unsignedInteger('server_id')->default(0);
                $table->string('domain', 255)->default('');
                $table->string('type', 32)->default('vhost');
                $table->unsignedInteger('parent_domain_id')->default(0);
            });
        }

        foreach (['dns_soa', 'dns_slave'] as $name) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) use ($sys): void {
                    $table->increments('id');
                    $sys($table);
                    $table->unsignedInteger('server_id')->default(1);
                    $table->string('origin', 255)->default('');
                    $table->string('active', 1)->default('Y');
                    $table->unsignedInteger('ttl')->default(3600);
                    $table->unsignedInteger('serial')->default(0);
                });
            }
        }

        if (! Schema::hasTable('mail_domain')) {
            Schema::create('mail_domain', function (Blueprint $table) use ($sys): void {
                $table->increments('domain_id');
                $sys($table);
                $table->unsignedInteger('server_id')->default(0);
                $table->string('domain', 255)->default('');
                $table->string('active', 1)->default('y');
            });
        }

        if (! Schema::hasTable('domain')) {
            Schema::create('domain', function (Blueprint $table) use ($sys): void {
                $table->increments('domain_id');
                $sys($table);
                $table->string('domain', 255)->default('');
            });
        }

        if (! Schema::hasTable('sys_ini')) {
            Schema::create('sys_ini', function (Blueprint $table): void {
                $table->increments('sysini_id');
                $table->text('config')->nullable();
            });
        }
    }
}
