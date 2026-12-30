<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What was said about a draft that was made live (system/rule_draft/live), one row for each. It is kept as long as the
 * change log has something of its action (`action_id`), so there is no foreign key: that one is not unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_draft_note')) {
            Schema::create('system_draft_note', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('action_id', 64);
                // of the kept draft it comes from
                $t->string('draft_id', 20)->nullable();
                // UTC
                $t->dateTime('at');
                $t->unsignedInteger('actor_id')->nullable();
                $t->string('actor')->nullable();
                // ids between commas, such as ",3,17,"
                $t->text('roles');
                $t->text('apps');
                $t->mediumText('content');

                $t->index('action_id', 'system_draft_note_action_index');
                $t->index('draft_id', 'system_draft_note_draft_index');
                $t->index('at', 'system_draft_note_at_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_draft_note');
    }
};
