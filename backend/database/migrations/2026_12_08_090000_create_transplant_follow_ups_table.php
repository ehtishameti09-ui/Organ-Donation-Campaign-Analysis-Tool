<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 10 — Post-Transplant Outcome Analytics.
 *
 * Until now the system ended at the operating theatre: an organ marked
 * "transplanted" was the last thing recorded, so nothing could say whether the
 * patient or the graft survived. This table is that missing record.
 *
 * One row per transplant per checkpoint (30 days, 6 months, 1 year). A
 * transplant IS an organ in status "transplanted", so the row hangs off
 * organs.id rather than inventing a separate transplant entity that would have
 * to be kept in sync with Module 8.
 *
 * hospital_id is the TRANSPLANT CENTRE - the hospital that implanted the organ
 * and follows the patient up. For a cross-hospital case that is the receiving
 * hospital, not the procuring one that owns the organ row. It is stamped here
 * so outcome analytics can group by centre without re-deriving it from the
 * approval case on every query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transplant_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organ_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('hospital_id')->index();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->string('milestone', 10);   // key of config('outcomes.milestones')

            $table->enum('patient_status', ['alive', 'deceased']);
            $table->enum('graft_status', ['functioning', 'failed']);
            $table->json('complications')->nullable();   // keys of config('outcomes.complications')
            $table->string('cause_of_death', 500)->nullable();
            $table->text('notes')->nullable();

            $table->date('assessed_on');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // A checkpoint is assessed once; corrections update the same row.
            $table->unique(['organ_id', 'milestone']);
            $table->index(['hospital_id', 'milestone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transplant_follow_ups');
    }
};
