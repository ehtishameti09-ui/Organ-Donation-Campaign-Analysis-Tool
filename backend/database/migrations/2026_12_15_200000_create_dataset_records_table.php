<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row for every dataset row brought into the system, so an import can be
 * re-run without creating anyone twice and removed again without touching
 * anything it did not create.
 *
 *   action = created : the import made this account; dataset:remove deletes it.
 *   action = linked  : the person was already in the system (loaded earlier by
 *                      another seeder); the import left them unchanged and
 *                      dataset:remove leaves them alone too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dataset_records', function (Blueprint $table) {
            $table->id();
            $table->string('dataset', 40);              // e.g. odcat_dataset
            $table->string('record_type', 20);          // hospital | donor | recipient
            $table->string('dataset_id', 20);           // HSP-001, DNR-00001, RCP-00001
            $table->string('source', 60);               // the file the row came from
            $table->string('source_id', 40);            // its id in that file
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('action', 10);               // created | linked
            $table->json('payload')->nullable();        // the original row, plus notes
            $table->timestamps();

            $table->unique(['dataset', 'dataset_id']);
            $table->unique(['dataset', 'record_type', 'source', 'source_id'], 'dataset_records_source_unique');
            $table->index(['dataset', 'action']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dataset_records');
    }
};
