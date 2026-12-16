<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who the proposed admin is at the hospital, and how to reach them, so the
 * super admin has something to judge a request by.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_requests', function (Blueprint $table) {
            $table->string('requested_admin_designation', 80)->nullable()->after('requested_admin_email');
            $table->string('requested_admin_phone', 30)->nullable()->after('requested_admin_designation');
        });
    }

    public function down(): void
    {
        Schema::table('admin_requests', function (Blueprint $table) {
            $table->dropColumn(['requested_admin_designation', 'requested_admin_phone']);
        });
    }
};
