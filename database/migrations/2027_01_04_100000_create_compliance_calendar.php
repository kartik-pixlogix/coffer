<?php

use App\Enums\CompanyRole;
use App\Support\Permissions\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Phase 17 (D185–D188): each company's kind of entity, its compliance calendar, and the
     * Compliance page and action.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('entity_type', 16)->default('other')->after('type');
        });

        // A joint venture is a partnership; a company named "Pvt Ltd" or "Private Limited" is one; else unknown.
        DB::table('companies')->where('type', 'jv')->update(['entity_type' => 'partnership']);
        DB::table('companies')->where('type', '!=', 'jv')->where(fn ($q) => $q->where('name', 'like', '%Pvt%')->orWhere('name', 'like', '%Private%')
            ->orWhere('legal_name', 'like', '%Pvt%')->orWhere('legal_name', 'like', '%Private%'))->update(['entity_type' => 'pvt_ltd']);
        DB::table('companies')->where('type', '!=', 'jv')->where(fn ($q) => $q->where('name', 'like', '%LLP%')->orWhere('legal_name', 'like', '%LLP%'))->update(['entity_type' => 'llp']);

        Schema::create('compliance_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('key', 32);
            $table->string('title', 120);
            $table->string('authority', 16);
            $table->string('period', 32);
            $table->date('due_on');
            $table->timestamp('done_at')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 200)->nullable();
            $table->smallInteger('reminded_days')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'key', 'period']);
            $table->index(['company_id', 'due_on']);
        });

        $registrar = app(PermissionRegistrar::class);
        Permission::query()->firstOrCreate(['name' => Catalog::pagePermission('compliance'), 'guard_name' => 'web']);
        Permission::query()->firstOrCreate(['name' => Catalog::actionPermission('compliance.manage'), 'guard_name' => 'web']);
        $registrar->forgetCachedPermissions();

        foreach (Role::query()->with('permissions')->whereIn('name', array_map(fn (CompanyRole $r) => $r->value, Catalog::EDITABLE_ROLES))->get() as $role) {
            $grant = array_values(array_filter([
                (Catalog::PAGES['compliance']['defaults'][$role->name] ?? false) ? Catalog::pagePermission('compliance') : null,
                (Catalog::ACTIONS['compliance.manage']['defaults'][$role->name] ?? false) ? Catalog::actionPermission('compliance.manage') : null,
            ]));

            if ($grant !== []) {
                $role->givePermissionTo($grant);
            }
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', [Catalog::pagePermission('compliance'), Catalog::actionPermission('compliance.manage')])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Schema::dropIfExists('compliance_items');
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('entity_type'));
    }
};
