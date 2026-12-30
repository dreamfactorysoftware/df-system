<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What belongs together: the action several requests were a part of (query parameter change_id), where it came from
 * (interface, api, command_line, scan, link), and the entry it took back. Empty for entries from before.
 */
return new class extends Migration
{
    const COLUMNS = ['action_id' => 64, 'origin' => 16, 'undoes' => 24];

    public function up(): void
    {
        if (!Schema::hasTable('system_change_log')) {
            return;
        }
        foreach (self::COLUMNS as $name => $length) {
            if (!Schema::hasColumn('system_change_log', $name)) {
                Schema::table('system_change_log', function (Blueprint $t) use ($name, $length) {
                    $t->string($name, $length)->nullable();
                });
            }
            if ($name !== 'origin' && !Schema::hasIndex('system_change_log', "system_change_log_{$name}_index")) {
                Schema::table('system_change_log', function (Blueprint $t) use ($name) {
                    $t->index($name, "system_change_log_{$name}_index");
                });
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $name) {
            if (Schema::hasTable('system_change_log') && Schema::hasColumn('system_change_log', $name)) {
                $indexed = Schema::hasIndex('system_change_log', "system_change_log_{$name}_index");
                Schema::table('system_change_log', function (Blueprint $t) use ($name, $indexed) {
                    if ($indexed) {
                        $t->dropIndex("system_change_log_{$name}_index");
                    }
                    $t->dropColumn($name);
                });
            }
        }
    }
};
