<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 11 — per-hospital governance limits.
 *
 * Clinical limits belong to each hospital: a row with hospital_id set is that
 * hospital's own value and affects nobody else. A row with hospital_id NULL is
 * a network-level value, used only for the security rule (failed sign-ins) that
 * the super admin owns.
 *
 * Earlier rows were network-wide values for every rule. Values for the clinical
 * rules are dropped (each hospital starts from the defaults and sets its own);
 * the failed sign-in values are kept as the network values. Every past change is
 * still in the activities trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('governance_settings')->where('key', 'not like', 'failed_logins.%')->delete();

        Schema::table('governance_settings', function (Blueprint $table) {
            $table->dropUnique(['key']);
            $table->foreignId('hospital_id')->nullable()->after('id')->constrained('users')->cascadeOnDelete();
            $table->unique(['hospital_id', 'key']);
        });
    }

    public function down(): void
    {
        DB::table('governance_settings')->whereNotNull('hospital_id')->delete();

        Schema::table('governance_settings', function (Blueprint $table) {
            $table->dropForeign(['hospital_id']);
            $table->dropUnique(['hospital_id', 'key']);
            $table->dropColumn('hospital_id');
            $table->unique('key');
        });
    }
};
