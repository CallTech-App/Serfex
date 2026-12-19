<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Beni hatırla": one row per browser an account ticked the box on.
     * The browser's cookie holds the row's id and a secret; the row holds
     * the secret's hash and the day the browser stops being remembered,
     * so the server decides, not the cookie's own expiry.
     */
    public function up(): void
    {
        Schema::create('remembered_browsers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64);
            // The account's password when the browser was remembered; a
            // password changed since then ends the remembering.
            $table->char('password_hash', 64);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('last_used_at');
            $table->timestamp('expires_at')->index();
        });

        // Until now a ticked box gave the browser Laravel's own cookie,
        // good for 400 days and tied to this column. Emptying it ends all
        // of those: everyone signs in once more after the update.
        DB::table('users')->whereNotNull('remember_token')->update(['remember_token' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('remembered_browsers');
    }
};
