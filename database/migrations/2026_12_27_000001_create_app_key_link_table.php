<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links that hand an API key to somebody once (system/key_link). Of the token and of the key only SHA-256 digests.
 *
 * app_id has no foreign key: a link can still say that its key was deleted, and every foreign key to app becomes a
 * relation in system/app.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_key_link')) {
            Schema::create('app_key_link', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('app_id')->index();
                $t->char('token_digest', 64)->unique();
                $t->char('key_digest', 64);
                $t->unsignedInteger('created_by_id')->nullable();
                // UTC
                $t->dateTime('made_at');
                $t->dateTime('expires_at');
                $t->dateTime('opened_at')->nullable();
                $t->dateTime('ended_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_key_link');
    }
};
