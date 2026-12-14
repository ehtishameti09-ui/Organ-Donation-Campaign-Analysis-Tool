<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 11 — Governance alerts.
 *
 * governance_settings: admin-set thresholds. One row per changed value; a value
 * with no row uses its default from config/governance_alerts.php. The history of
 * changes lives in the immutable activities table, not here.
 *
 * governance_alerts: every alert ever raised, kept as a record. Two independent
 * facts per alert:
 *   - resolved_at:     when the condition stopped holding (null while it holds);
 *   - acknowledged_at: a person looked at it and said what was done.
 * An alert that clears by itself is still waiting to be acknowledged; that is
 * the point of keeping it.
 *
 * active_key is "rule|subject" while the alert is unresolved and NULL after.
 * The unique index makes "at most one live alert per rule and subject" a
 * database guarantee, so two evaluations racing (scheduler + a dashboard load)
 * cannot both open the same alert. NULLs do not collide in MySQL or SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();   // e.g. override_rate.threshold_pct
            $table->string('value', 100);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('governance_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('rule', 50);
            $table->string('severity', 20);
            // The hospital the alert is about (and whose staff see it). NULL =
            // network-level, visible to the super admin only.
            $table->unsignedBigInteger('hospital_id')->nullable();
            $table->string('subject_key', 100);      // hospital:5, user:42
            $table->string('subject_label')->nullable();
            $table->string('active_key', 160)->nullable()->unique();

            $table->string('title');
            $table->text('message');
            $table->decimal('value', 12, 2)->nullable();
            $table->decimal('threshold', 12, 2)->nullable();
            $table->string('unit', 30)->nullable();
            $table->json('data')->nullable();

            $table->dateTime('first_detected_at');
            $table->dateTime('last_detected_at');

            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_reason')->nullable();

            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->text('acknowledgement_note')->nullable();

            $table->timestamps();

            $table->index(['hospital_id', 'acknowledged_at']);
            $table->index(['rule', 'subject_key']);
            $table->index('first_detected_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('governance_alerts');
        Schema::dropIfExists('governance_settings');
    }
};
