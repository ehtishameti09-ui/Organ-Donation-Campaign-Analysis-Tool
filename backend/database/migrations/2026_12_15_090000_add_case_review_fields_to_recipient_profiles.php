<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Recipients page's case editor collected lab values and clinical notes
 * that had nowhere to go: the request was accepted and the fields were dropped.
 * These columns hold them, plus who last edited the case and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipient_profiles', function (Blueprint $table) {
            $table->text('lab_values')->nullable()->after('diagnosis');
            $table->text('clinical_notes')->nullable()->after('lab_values');
            $table->dateTime('case_updated_at')->nullable()->after('clinical_notes');
            $table->foreignId('case_updated_by')->nullable()->after('case_updated_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recipient_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('case_updated_by');
            $table->dropColumn(['lab_values', 'clinical_notes', 'case_updated_at']);
        });
    }
};
