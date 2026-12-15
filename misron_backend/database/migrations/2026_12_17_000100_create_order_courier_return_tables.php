<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Order QR scanning + courier return.
 *  - order_courier_returns : one row per order that was scanned (pickup time, return scan, manual return delivery cost, linked expense voucher)
 *  - order_scan_logs       : audit trail of every scan (accepted or rejected) and every cost change
 *  - permissions           : scan_orders, manage_courier_return_cost (given to roles that can already update delivery status)
 *  - account               : "Courier Return Delivery Expense" (expense) used by the return cost voucher
 * Nothing existing is altered; orders.delivery_status (varchar 20) simply gets a new value, 'courier_return'.
 */
return new class extends Migration
{
    private array $permissions = ['scan_orders', 'manage_courier_return_cost'];

    public function up()
    {
        if (!Schema::hasTable('order_courier_returns')) {
            Schema::create('order_courier_returns', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('order_id')->unique();
                $t->timestamp('picked_up_at')->nullable();
                $t->unsignedBigInteger('picked_up_by')->nullable();
                $t->timestamp('return_scanned_at')->nullable();
                $t->unsignedBigInteger('received_by')->nullable();
                $t->decimal('return_cost', 12, 2)->nullable();
                $t->timestamp('cost_entered_at')->nullable();
                $t->unsignedBigInteger('cost_entered_by')->nullable();
                $t->unsignedBigInteger('payment_account_id')->nullable();
                $t->unsignedBigInteger('expense_payment_id')->nullable()->index();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('order_scan_logs')) {
            Schema::create('order_scan_logs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('order_id')->nullable()->index();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('action', 30);             // pickup | courier_return | rejected | cost_set | cost_changed
                $t->string('old_status', 30)->nullable();
                $t->string('new_status', 30)->nullable();
                $t->string('scanned_code', 255)->nullable();
                $t->string('message', 255)->nullable();
                $t->text('meta')->nullable();
                $t->string('ip', 45)->nullable();
                $t->timestamp('created_at')->useCurrent();
            });
        }

        $now = now();
        $ids = [];
        foreach ($this->permissions as $name) {
            $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            if (!$id) {
                $id = DB::table('permissions')->insertGetId(['name' => $name, 'section' => 'orders', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
            }
            $ids[] = $id;
        }
        $base = DB::table('permissions')->where('name', 'update_order_delivery_status')->where('guard_name', 'web')->value('id');
        if ($base) {
            foreach (DB::table('role_has_permissions')->where('permission_id', $base)->pluck('role_id') as $roleId) {
                foreach ($ids as $pid) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $pid, 'role_id' => $roleId]);
                }
            }
        }

        if (Schema::hasTable('chart_of_accounts')
            && !DB::table('chart_of_accounts')->where(fn ($q) => $q->where('name', 'Courier Return Delivery Expense')->where('type', 'expense'))->orWhere('code', 'SYS-CRET-DLV')->exists()) {
            DB::table('chart_of_accounts')->insert([
                'code' => 'SYS-CRET-DLV', 'name' => 'Courier Return Delivery Expense', 'type' => 'expense', 'sub_type' => 'expense',
                'opening_balance' => 0, 'current_balance' => 0, 'status' => 'active', 'is_deleted' => 0,
                'description' => 'Manual courier return delivery cost, posted from the order page.', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down()
    {
        Schema::dropIfExists('order_scan_logs');
        Schema::dropIfExists('order_courier_returns');
        $ids = DB::table('permissions')->whereIn('name', $this->permissions)->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
