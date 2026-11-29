<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What connected apps changed, one row per record per request (#468): which record, what
 * the app did to it (created, updated, deleted, restored, retracted, linked, unlinked, or a
 * review decision), which app and person, and the record's opaque version before and after.
 * No clinical values: the record itself holds those.
 *
 * record_id is nullable because a native backup restores the rows without it (a record's
 * id is not portable across installations); every row an agent writes carries one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phr_agent_record_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->string('resource_type', 40);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('action', 24);
            // For a link or unlink: the visit or episode on the other side.
            $table->string('related_resource_type', 40)->nullable();
            $table->unsignedBigInteger('related_record_id')->nullable();
            $table->string('oauth_client_id', 64);
            // The app's name when it made the change, so a renamed or deleted client still reads.
            $table->string('client_name', 255)->nullable();
            $table->unsignedBigInteger('acting_user_id')->nullable();
            $table->char('version_before', 64)->nullable();
            $table->char('version_after', 64)->nullable();
            $table->char('request_id', 36)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['patient_id', 'created_at'], 'phr_agent_changes_patient_time_idx');
            $table->index(['patient_id', 'resource_type', 'record_id'], 'phr_agent_changes_record_idx');
            $table->index(['request_id'], 'phr_agent_changes_request_idx');
            $table->index(['created_at'], 'phr_agent_changes_time_idx');
            $table->foreign('patient_id', 'phr_agent_changes_patient_fk')
                ->references('id')->on('phr_patients')->cascadeOnDelete();
            $table->foreign('acting_user_id', 'phr_agent_changes_user_fk')
                ->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phr_agent_record_changes');
    }
};
