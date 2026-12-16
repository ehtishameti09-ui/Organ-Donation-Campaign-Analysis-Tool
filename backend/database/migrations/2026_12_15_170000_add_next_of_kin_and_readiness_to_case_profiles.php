<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A donor's next of kin is who the hospital speaks to at the time of donation,
 * so it needs a phone number and relationship, not just a name. A recipient's
 * readiness checklist ("bag packed", "transport planned"...) is saved so it
 * follows them across devices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table) {
            $table->string('next_of_kin_relationship', 40)->nullable()->after('next_of_kin');
            $table->string('next_of_kin_phone', 30)->nullable()->after('next_of_kin_relationship');
        });
        Schema::table('recipient_profiles', function (Blueprint $table) {
            $table->json('readiness_checklist')->nullable()->after('contact_confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table) {
            $table->dropColumn(['next_of_kin_relationship', 'next_of_kin_phone']);
        });
        Schema::table('recipient_profiles', function (Blueprint $table) {
            $table->dropColumn('readiness_checklist');
        });
    }
};
