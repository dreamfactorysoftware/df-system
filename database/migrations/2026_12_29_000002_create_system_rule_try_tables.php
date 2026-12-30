<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The daily tries of the rules (df:rule-try): one row per day and one per call (system/rule_try).
 *
 * Names of APIs and tables, not their ids: a run says what was tried on its day, also when an API is gone. No foreign
 * keys, for the same reason. The day is a text, so that every database gives back the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_rule_run')) {
            Schema::create('system_rule_run', function (Blueprint $t) {
                $t->bigIncrements('id');
                // unique: of several servers one makes the run
                $t->string('day', 10)->unique('system_rule_run_day');
                $t->string('state', 16);
                $t->text('summary')->nullable();
                // UTC
                $t->dateTime('started_at');
                $t->dateTime('ended_at')->nullable();
            });
        }
        if (!Schema::hasIndex('system_rule_run', ['day'], 'unique')) {
            Schema::table('system_rule_run', fn (Blueprint $t) => $t->unique('day', 'system_rule_run_day'));
        }
        if (!Schema::hasTable('system_rule_try')) {
            Schema::create('system_rule_try', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('day', 10);
                $t->string('caller', 32);
                $t->string('rights', 64)->nullable();
                $t->string('service', 64);
                $t->string('table_name', 191)->nullable();
                $t->string('want', 8);
                $t->integer('status')->nullable();
                $t->string('result', 16);
                $t->dateTime('tried_at');
                $t->index(['day', 'caller'], 'system_rule_try_day_caller');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('system_rule_try');
        Schema::dropIfExists('system_rule_run');
    }
};
