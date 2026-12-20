<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// A migration, not only a seeder, because a deploy runs migrations but no seeders.
return new class extends Migration
{
    private const NEW_ROLES = ['manager', 'waiter'];

    public function up(): void
    {
        foreach (self::NEW_ROLES as $name) {
            DB::table('roles')->insertOrIgnore(['name' => $name, 'guard_name' => 'sanctum', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $roles = DB::table('roles')->whereIn('name', self::NEW_ROLES);

        // Removing a role in use would leave those people unable to do anything.
        if (DB::table('model_has_roles')->whereIn('role_id', (clone $roles)->pluck('id'))->exists()) {
            throw new RuntimeException('Give every manager and waiter another role before rolling back.');
        }
        $roles->delete();
    }
};
