<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permissions for Smart QR POS:
 *   smart_qr_pos      use the scanning POS page and its cart actions
 *   manage_qr_codes   generate QR codes, enable / disable them, view history
 *   print_qr_labels   print and reprint QR labels
 *
 * Roles that already hold `pos_manager` receive all three, so cashiers keep working; every other role gets nothing until it is
 * ticked in Staff > Roles (section "POS System"). Super Admin passes every check through Gate::before.
 */
return new class extends Migration
{
    private array $permissions = ['smart_qr_pos', 'manage_qr_codes', 'print_qr_labels'];

    public function up()
    {
        $now = now();
        $ids = [];
        foreach ($this->permissions as $name) {
            $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            if (!$id) {
                $id = DB::table('permissions')->insertGetId(['name' => $name, 'section' => 'pos_system', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            }
            $ids[] = $id;
        }

        $posManager = DB::table('permissions')->where('name', 'pos_manager')->where('guard_name', 'web')->value('id');
        if ($posManager) {
            foreach (DB::table('role_has_permissions')->where('permission_id', $posManager)->pluck('role_id') as $roleId) {
                foreach ($ids as $permissionId) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down()
    {
        $ids = DB::table('permissions')->whereIn('name', $this->permissions)->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
