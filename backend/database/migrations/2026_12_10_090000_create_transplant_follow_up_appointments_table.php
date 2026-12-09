<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transplant_follow_up_appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organ_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('hospital_id')->index();
            $table->string('milestone', 10);
            $table->dateTime('scheduled_at');
            $table->string('location', 180)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('scheduled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organ_id', 'milestone']);
            $table->index(['hospital_id', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transplant_follow_up_appointments');
    }
};
