<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * APIs whose database charges for being read: whether the page of a key link shows their rows, who switched it last and
 * when (UTC). An API without a row here shows none.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('service_charged_rows')) {
            Schema::create('service_charged_rows', function (Blueprint $t) {
                $t->integer('service_id')->primary('service_charged_rows_primary');
                $t->boolean('show_rows')->default(false);
                $t->integer('by_id')->nullable();
                $t->string('by_name', 120)->nullable();
                $t->dateTime('switched_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_charged_rows');
    }
};
