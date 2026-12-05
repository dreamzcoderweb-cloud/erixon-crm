<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('credit_requests')) {
            DB::table('credit_requests')
                ->whereIn('status', ['Pending Admin Approval', 'Pending Accountant / HR'])
                ->update(['status' => 'Pending Accountant / HR Approval']);

            DB::statement("ALTER TABLE `credit_requests` MODIFY COLUMN `status` VARCHAR(100) NOT NULL DEFAULT 'Pending Accountant / HR Approval'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('credit_requests')) {
            DB::table('credit_requests')
                ->where('status', 'Pending Accountant / HR Approval')
                ->update(['status' => 'Pending Admin Approval']);

            DB::statement("ALTER TABLE `credit_requests` MODIFY COLUMN `status` VARCHAR(100) NOT NULL DEFAULT 'Pending Admin Approval'");
        }
    }
};
