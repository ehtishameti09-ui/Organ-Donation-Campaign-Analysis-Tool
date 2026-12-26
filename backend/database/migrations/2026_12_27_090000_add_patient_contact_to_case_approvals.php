<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reaching the patient once their match is approved.
 *
 * The patient's own answer ("I am ready" / "I cannot come") sits on the case,
 * because only the latest one matters. Phone calls are rows of their own: each
 * is proof that somebody tried, so none may overwrite another.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_approvals', function (Blueprint $table) {
            $table->string('patient_response', 20)->nullable();
            $table->string('patient_response_reason', 20)->nullable();
            $table->string('patient_response_note', 500)->nullable();
            $table->timestamp('patient_responded_at')->nullable();
            // Set once, so the five-minute sweep alerts staff once per case.
            $table->timestamp('patient_chased_at')->nullable();
        });

        // Cases approved before this existed never asked the patient anything,
        // so staff must not get an alert for each of them on the first sweep.
        DB::table('case_approvals')->where('stage', 'approved')->update(['patient_chased_at' => now()]);

        Schema::create('case_contact_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('case_approval_id')->constrained()->cascadeOnDelete();
            $table->foreignId('called_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('outcome', 20);
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('case_contact_calls');
        Schema::table('case_approvals', function (Blueprint $table) {
            $table->dropColumn(['patient_response', 'patient_response_reason', 'patient_response_note', 'patient_responded_at', 'patient_chased_at']);
        });
    }
};
