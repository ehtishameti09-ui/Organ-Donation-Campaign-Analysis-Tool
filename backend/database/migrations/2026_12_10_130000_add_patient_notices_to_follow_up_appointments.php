<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transplant_follow_up_appointments', function (Blueprint $table) {
            if (!Schema::hasColumn('transplant_follow_up_appointments', 'status')) {
                $table->string('status', 20)->default('scheduled')->after('milestone');
            }
            if (!Schema::hasColumn('transplant_follow_up_appointments', 'timezone')) {
                $table->string('timezone', 64)->default('UTC')->after('scheduled_at');
            }
            if (!Schema::hasColumn('transplant_follow_up_appointments', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('scheduled_by');
            }
            if (!Schema::hasColumn('transplant_follow_up_appointments', 'cancelled_by')) {
                $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            }
        });

        if (!Schema::hasTable('transplant_follow_up_appointment_notices')) {
            Schema::create('transplant_follow_up_appointment_notices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('appointment_id')->constrained('transplant_follow_up_appointments')->cascadeOnDelete();
                $table->foreignId('notification_id')->nullable()->constrained('notifications')->nullOnDelete();
                $table->string('event', 20);
                $table->string('in_app_status', 24)->default('not_sent');
                $table->string('email_status', 24)->default('not_sent');
                $table->unsignedTinyInteger('email_attempts')->default(0);
                $table->timestamp('email_sent_at')->nullable();
                $table->text('email_error')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('transplant_follow_up_appointment_notices');

        Schema::table('transplant_follow_up_appointments', function (Blueprint $table) {
            $table->dropForeign(['cancelled_by']);
            $table->dropColumn(['status', 'timezone', 'cancelled_at', 'cancelled_by']);
        });
    }
};
