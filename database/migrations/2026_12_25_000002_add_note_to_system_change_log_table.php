<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the person wrote about a change (query parameter change_note).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('system_change_log') && !Schema::hasColumn('system_change_log', 'note')) {
            Schema::table('system_change_log', function (Blueprint $t) {
                // 200 characters; SQL Server counts some of them as two
                $t->string('note', 400)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('system_change_log') && Schema::hasColumn('system_change_log', 'note')) {
            Schema::table('system_change_log', function (Blueprint $t) {
                $t->dropColumn('note');
            });
        }
    }
};
