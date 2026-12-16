<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a waiting patient tells their hospital: "I'm in hospital", "I'm away
 * 20 Dec - 5 Jan", and so on. Kept as its own record (not only a notification)
 * so the hospital can see who is unavailable when it ranks an offer, mark each
 * report as seen, and reply - and the patient can see that it was read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('hospital_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->text('note')->nullable();
            $table->string('summary', 700);
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reply', 500)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['hospital_id', 'acknowledged_at']);
            $table->index(['patient_id', 'created_at']);
        });

        // Reports sent before this table existed were kept only as activity
        // entries; bring them across so nothing a patient told us is lost.
        $old = DB::table('activities')->where('type', 'recipient_reported_change')->orderBy('id')->get();
        foreach ($old as $a) {
            $meta = json_decode($a->metadata ?? '[]', true) ?: [];
            if (!$a->user_id || empty($meta['notes'])) {
                continue;
            }
            DB::table('patient_reports')->insert([
                'patient_id'  => $a->user_id,
                'hospital_id' => DB::table('users')->where('id', $a->user_id)->value('preferred_hospital_id'),
                'kind'        => $meta['kind'] ?? 'other',
                'summary'     => mb_substr($meta['notes'], 0, 700),
                'created_at'  => $a->created_at,
                'updated_at'  => $a->created_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_reports');
    }
};
