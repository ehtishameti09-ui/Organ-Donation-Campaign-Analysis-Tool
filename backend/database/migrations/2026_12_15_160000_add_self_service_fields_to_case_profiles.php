<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service fields for donor and recipient accounts.
 *
 * A donor can withdraw their registration at any time and rejoin later. The
 * hospital's approval is kept, so rejoining does not need a new review; a
 * withdrawn donor is simply left out of allocation and of the public counts.
 *
 * A recipient confirms that their contact details are current, so the
 * hospital knows the patient can be reached when an organ is offered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table) {
            $table->timestamp('withdrawn_at')->nullable()->after('case_status');
            $table->string('withdrawal_reason', 500)->nullable()->after('withdrawn_at');
        });

        Schema::table('recipient_profiles', function (Blueprint $table) {
            $table->timestamp('contact_confirmed_at')->nullable()->after('case_status');
        });
    }

    public function down(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table) {
            $table->dropColumn(['withdrawn_at', 'withdrawal_reason']);
        });

        Schema::table('recipient_profiles', function (Blueprint $table) {
            $table->dropColumn('contact_confirmed_at');
        });
    }
};
