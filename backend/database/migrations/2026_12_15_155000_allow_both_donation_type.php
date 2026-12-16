<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The registration wizard and every validator offer "Both living and
 * deceased", but the column was created with only 'deceased' and 'living',
 * so choosing "Both" failed with a database error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table) {
            $table->enum('donation_type', ['deceased', 'living', 'both'])->nullable()->change();
        });
    }

    public function down(): void
    {
        // 'both' includes donation after death, the narrower promise of the two.
        DB::table('donor_profiles')->where('donation_type', 'both')->update(['donation_type' => 'deceased']);
        Schema::table('donor_profiles', function (Blueprint $table) {
            $table->enum('donation_type', ['deceased', 'living'])->nullable()->change();
        });
    }
};
