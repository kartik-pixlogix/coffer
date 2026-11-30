<?php

use App\Enums\CompanyRole;
use App\Support\Permissions\Catalog;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** The pages and actions Phase 13 adds (D170). */
    private const array PAGES = ['invoices', 'receivables'];

    private const array ACTIONS = ['invoices.manage', 'invoices.adjust'];

    /**
     * Existing companies get the new pages and actions with each role's default (Partners: the
     * pages and "Create, issue and send"; credit notes and write-offs stay Admin-only), without
     * touching anything an Admin already changed in their matrix.
     */
    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);

        foreach (self::PAGES as $page) {
            Permission::query()->firstOrCreate(['name' => Catalog::pagePermission($page), 'guard_name' => 'web']);
        }

        foreach (self::ACTIONS as $action) {
            Permission::query()->firstOrCreate(['name' => Catalog::actionPermission($action), 'guard_name' => 'web']);
        }

        $registrar->forgetCachedPermissions();

        foreach (Role::query()->with('permissions')->whereIn('name', array_map(fn (CompanyRole $r) => $r->value, Catalog::EDITABLE_ROLES))->get() as $role) {
            $grant = [
                ...array_map(Catalog::pagePermission(...), array_filter(self::PAGES, fn (string $page) => Catalog::PAGES[$page]['defaults'][$role->name] ?? false)),
                ...array_map(Catalog::actionPermission(...), array_filter(self::ACTIONS, fn (string $action) => Catalog::ACTIONS[$action]['defaults'][$role->name] ?? false)),
            ];

            if ($grant !== []) {
                $role->givePermissionTo($grant);
            }
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', [
            ...array_map(Catalog::pagePermission(...), self::PAGES),
            ...array_map(Catalog::actionPermission(...), self::ACTIONS),
        ])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
