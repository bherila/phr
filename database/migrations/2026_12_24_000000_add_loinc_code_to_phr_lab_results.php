<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The LOINC code a source gave a lab result's analyte. analyte_code stays what it was: the
 * source's own component code, in its own system. Null on every existing row; nothing is
 * backfilled, since a result without a code is matched by its name when it is read (see
 * App\Support\PHR\Labs\LabAnalyteMatcher).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phr_lab_results', function (Blueprint $table): void {
            $table->string('loinc_code', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('phr_lab_results', function (Blueprint $table): void {
            $table->dropColumn('loinc_code');
        });
    }
};
