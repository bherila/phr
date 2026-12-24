<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinus Sentinel: how contested each detection was (sinus-sentinel#26).
 *
 * From the window that decided the event: what stood second and its score, the
 * margin between the two when they are on one scale, and which scale the event won
 * on. All null on events recorded before the device reported them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phr_respiratory_events', function (Blueprint $table): void {
            $table->string('runner_up_class', 32)->nullable()->after('noise_floor_dbfs');
            $table->float('runner_up_score')->nullable()->after('runner_up_class');
            $table->float('decision_margin')->nullable()->after('runner_up_score');
            $table->string('win_source', 16)->nullable()->after('decision_margin');
        });
    }

    public function down(): void
    {
        Schema::table('phr_respiratory_events', function (Blueprint $table): void {
            $table->dropColumn(['runner_up_class', 'runner_up_score', 'decision_margin', 'win_source']);
        });
    }
};
