<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * For whom a link was made (system/key_link, `for_whom`): what its maker wrote, to tell several links of a key apart.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_key_link') && !Schema::hasColumn('app_key_link', 'for_whom')) {
            Schema::table('app_key_link', function (Blueprint $t) {
                $t->string('for_whom', 80)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('app_key_link') && Schema::hasColumn('app_key_link', 'for_whom')) {
            Schema::table('app_key_link', function (Blueprint $t) {
                $t->dropColumn('for_whom');
            });
        }
    }
};
