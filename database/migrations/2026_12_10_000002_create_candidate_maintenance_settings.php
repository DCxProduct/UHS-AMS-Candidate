<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('candidate_maintenance_settings')) {
            Schema::create('candidate_maintenance_settings', function (Blueprint $table): void {
                $table->id();
                $table->boolean('enabled')->default(false);
                $table->timestamp('reopens_at')->nullable();
                $table->string('title')->default('ប្រព័ន្ធនឹងបើកដំណើរការឆាប់ៗនេះ');
                $table->text('message')->nullable();
                $table->text('html_code')->nullable();
                $table->timestamps();
            });
        }
        if (! DB::table('candidate_maintenance_settings')->where('id', 1)->exists()) {
            DB::table('candidate_maintenance_settings')->insert([
                'id' => 1, 'enabled' => false,
                'title' => 'ប្រព័ន្ធនឹងបើកដំណើរការឆាប់ៗនេះ',
                'message' => 'ក្រុមការងារកំពុងរៀបចំប្រព័ន្ធ។ សូមអរគុណសម្រាប់ការរង់ចាំ។',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if (Schema::hasTable('permissions') && Schema::hasTable('roles') && Schema::hasTable('role_has_permissions')) {
            $names = ['ViewAny:CandidateMaintenanceSetting', 'Update:CandidateMaintenanceSetting'];
            foreach ($names as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            }
            $permissions = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', $names)->pluck('id');
            foreach (DB::table('roles')->where('guard_name', 'web')->where('name', 'admin')->pluck('id') as $roleId) {
                foreach ($permissions as $permissionId) {
                    DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
                }
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        // Preserve saved page content and role grants on rollback.
    }
};
