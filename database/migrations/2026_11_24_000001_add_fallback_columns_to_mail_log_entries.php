<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $entries = TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries'));

        if (! Schema::hasTable($entries) || Schema::hasColumn($entries, 'delivered_mailer')) {
            return;
        }

        Schema::table($entries, static function (Blueprint $table): void {
            // The mailer that actually handed the message to a mail service, which differs from `mailer` after a fallback.
            $table->string('delivered_mailer', 64)->nullable()->index();
            // Set when the configured mailer refused the message and the fallback mailer was tried.
            $table->string('fallback_from', 64)->nullable()->index();
            $table->string('fallback_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        $entries = TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries'));

        if (! Schema::hasTable($entries) || ! Schema::hasColumn($entries, 'delivered_mailer')) {
            return;
        }

        Schema::table($entries, static function (Blueprint $table): void {
            $table->dropColumn(['delivered_mailer', 'fallback_from', 'fallback_reason']);
        });
    }
};
