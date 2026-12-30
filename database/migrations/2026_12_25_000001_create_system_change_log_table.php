<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who changed what, one row per record and request (system/change_log).
 *
 * record_id is text because not every record has a number: scripts, settings and masked columns are known by name.
 * No foreign keys: a change stays on record after the person or the record is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_change_log')) {
            Schema::create('system_change_log', function (Blueprint $t) {
                $t->bigIncrements('id');
                // the trace id of the request, shared by everything one request changed
                $t->string('batch', 64);
                // UTC
                $t->dateTime('at');
                $t->unsignedInteger('actor_id')->nullable();
                $t->string('actor')->nullable();
                $t->string('via')->nullable();
                $t->string('record_type', 16);
                $t->string('record_id', 191)->nullable();
                $t->string('record_name')->nullable();
                $t->string('parent_type', 16)->nullable();
                $t->string('parent_id', 191)->nullable();
                $t->string('action', 8);
                $t->mediumText('changes');

                $t->index(['record_type', 'record_id', 'id'], 'system_change_log_record_index');
                $t->index(['actor_id', 'id'], 'system_change_log_actor_index');
                $t->index('at', 'system_change_log_at_index');
                $t->index('batch', 'system_change_log_batch_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_change_log');
    }
};
