<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storage for the "database" filesystem disk (App\Support\Filesystem\DatabaseFilesystemAdapter).
 *
 * Used where the server has no lasting disk, such as the live site on Vercel. Local
 * development keeps uploads on the local disk, so these tables stay empty there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table) {
            $table->id();
            $table->string('path', 512)->unique();
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('visibility', 10)->default('private');
            $table->timestamps();
        });

        Schema::create('stored_file_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stored_file_id')->constrained('stored_files')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->binary('data');

            $table->unique(['stored_file_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stored_file_chunks');
        Schema::dropIfExists('stored_files');
    }
};
