<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the page of a link shows besides the key (system/key_link, `show`): "rows", "file" or both, with a comma. Null:
 * the key and what it may do, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_key_link') && !Schema::hasColumn('app_key_link', 'show')) {
            Schema::table('app_key_link', function (Blueprint $t) {
                $t->string('show', 32)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('app_key_link') && Schema::hasColumn('app_key_link', 'show')) {
            Schema::table('app_key_link', function (Blueprint $t) {
                $t->dropColumn('show');
            });
        }
    }
};
