<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a template brings so that an install needs nobody afterwards:
     * the locale of its PostgreSQL database, permission to run commands,
     * a mailbox to send with, and a setup that is finished in a browser
     * (the application prints a link for it and answers 503 until then).
     * Every one of them is off for the templates that exist.
     */
    public function up(): void
    {
        Schema::table('app_templates', function (Blueprint $table) {
            // ICU locale of a new PostgreSQL database ("tr-TR"); null is
            // the server's own.
            $table->string('pg_locale', 60)->nullable();
            // exec, proc_open… allowed on the sites it is installed on.
            $table->boolean('allow_functions')->default(false);
            // Local part of the mailbox opened at install ("noreply").
            $table->string('mailbox', 64)->nullable();
            $table->boolean('browser_setup')->default(false);
            // What the path of the printed link starts with ("/setup").
            $table->string('setup_link_path', 200)->nullable();
            $table->boolean('setup_link_mail')->default(false);
        });
        Schema::table('laravel_apps', function (Blueprint $table) {
            // Since when the application waits for its setup in a browser.
            $table->timestamp('setup_pending_at')->nullable();
            // The link that finishes it, encrypted; gone once it answers.
            $table->text('setup_link')->nullable();
            $table->timestamp('setup_link_at')->nullable();
            $table->timestamp('setup_link_sent_at')->nullable();
            // True when its template turned exec, proc_open… on for the
            // site: removing the application turns them off again.
            $table->boolean('granted_functions')->default(false);
        });
        Schema::table('databases', function (Blueprint $table) {
            // ICU locale a PostgreSQL database was created with, so that
            // copies and restores create it the same.
            $table->string('locale', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_templates', fn (Blueprint $table) => $table->dropColumn(['pg_locale', 'allow_functions', 'mailbox', 'browser_setup', 'setup_link_path', 'setup_link_mail']));
        Schema::table('laravel_apps', fn (Blueprint $table) => $table->dropColumn(['setup_pending_at', 'setup_link', 'setup_link_at', 'setup_link_sent_at', 'granted_functions']));
        Schema::table('databases', fn (Blueprint $table) => $table->dropColumn('locale'));
    }
};
