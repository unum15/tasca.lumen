<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddAccountingPermissions extends Migration
{
    const PERMISSIONS = [
        'view-accounting' => ['View Accounting', 'See the books: accounts, registers, documents and reports.'],
        'edit-accounting' => ['Edit Accounting', 'Enter and change invoices, bills, payments and journal entries.'],
        'close-periods' => ['Close Accounting Periods', 'Lock and unlock accounting periods.'],
    ];

    /**
     * The accounting permissions (PHREEBOOKS_PLAN.md). The admin role gets view-accounting;
     * the others are given out on the Roles page once there is something to edit.
     *
     * @return void
     */
    public function up()
    {
        foreach (self::PERMISSIONS as $name => [$displayName, $description]) {
            if (!DB::table('permissions')->where('name', $name)->exists()) {
                DB::table('permissions')->insert(['name' => $name, 'display_name' => $displayName, 'description' => $description]);
            }
        }
        $admin = DB::table('roles')->where('name', 'admin')->value('id');
        $view = DB::table('permissions')->where('name', 'view-accounting')->value('id');
        if ($admin && !DB::table('permission_role')->where(['role_id' => $admin, 'permission_id' => $view])->exists()) {
            DB::table('permission_role')->insert(['role_id' => $admin, 'permission_id' => $view]);
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
}
