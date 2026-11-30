<?php

use App\Enums\CompanyRole;
use App\Support\Permissions\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Phase 16 (D181–D184): the Exports page, CA referral codes and referred workspaces. The
     * Accountant role needs no permission rows: its read-only pages are fixed in Catalog and
     * checked by Access (D181).
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'referral_code')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('referral_code', 16)->nullable()->unique();
            });
        }

        if (! Schema::hasColumn('workspaces', 'referred_by')) {
            Schema::table('workspaces', function (Blueprint $table) {
                $table->foreignId('referred_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        $registrar = app(PermissionRegistrar::class);
        Permission::query()->firstOrCreate(['name' => Catalog::pagePermission('exports'), 'guard_name' => 'web']);
        $registrar->forgetCachedPermissions();

        // Existing roles get the Exports page by their default (Partners do).
        foreach (Role::query()->with('permissions')->whereIn('name', array_map(fn (CompanyRole $r) => $r->value, Catalog::EDITABLE_ROLES))->get() as $role) {
            if (Catalog::PAGES['exports']['defaults'][$role->name] ?? false) {
                $role->givePermissionTo(Catalog::pagePermission('exports'));
            }
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', Catalog::pagePermission('exports'))->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::table('workspaces', fn (Blueprint $t) => $t->dropConstrainedForeignId('referred_by'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('referral_code'));
    }
};
