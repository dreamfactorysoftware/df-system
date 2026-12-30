<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People who own a key or decide about an API (system/contact), and who owns which key.
 *
 * Without foreign keys: a contact outlives its account, and every foreign key to app or user becomes a relation in
 * system/app and system/user. A removed contact stays as a row, because answers name it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_contact')) {
            Schema::create('system_contact', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('name', 120);
                $t->string('email', 190)->nullable();
                $t->string('note', 200)->nullable();
                $t->unsignedInteger('user_id')->nullable();
                $t->unsignedBigInteger('deputy_id')->nullable();
                // UTC
                $t->dateTime('removed_at')->nullable()->index('system_contact_removed_at');
                $t->dateTime('created_at');
                $t->dateTime('updated_at');
            });
        }
        if (!Schema::hasTable('app_owner')) {
            Schema::create('app_owner', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->unsignedInteger('app_id')->unique('app_owner_app_id');
                $t->unsignedBigInteger('contact_id')->index('app_owner_contact_id');
                // when the key was made (UTC): some databases give the id of a deleted one to the next new one
                $t->dateTime('app_made_at')->nullable();
                $t->dateTime('updated_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_owner');
        Schema::dropIfExists('system_contact');
    }
};
