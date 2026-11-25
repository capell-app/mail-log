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
        $sources = TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources'));
        $suppressions = TableName::resolve(Config::string('mail-log.suppressions_table_name', 'mail_log_suppressions'));

        if (Schema::hasTable($entries) && ! Schema::hasColumn($entries, 'open_count')) {
            Schema::table($entries, static function (Blueprint $table): void {
                // Opens and clicks keep a first-seen time and a count, never who opened or from where.
                $table->timestamp('opened_at')->nullable();
                $table->unsignedInteger('open_count')->default(0);
                $table->timestamp('clicked_at')->nullable();
                $table->unsignedInteger('click_count')->default(0);
                $table->index('complained_at');
            });
        }

        if (Schema::hasTable($sources) && ! Schema::hasColumn($sources, 'track_engagement')) {
            Schema::table($sources, static function (Blueprint $table): void {
                $table->boolean('track_engagement')->default(false);
            });
        }

        if (! Schema::hasTable($suppressions)) {
            Schema::create($suppressions, static function (Blueprint $table): void {
                $table->id();
                // The keyed hash Mail Log already keeps for each recipient; the address is never stored.
                $table->string('recipient_hash', 64)->unique();
                $table->string('reason', 16);
                $table->string('provider', 32)->nullable();
                $table->string('source_key', 191)->nullable();
                $table->dateTime('suppressed_at');
                $table->timestamp('released_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        $entries = TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries'));
        $sources = TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources'));

        Schema::dropIfExists(TableName::resolve(Config::string('mail-log.suppressions_table_name', 'mail_log_suppressions')));

        if (Schema::hasTable($sources) && Schema::hasColumn($sources, 'track_engagement')) {
            Schema::table($sources, static function (Blueprint $table): void {
                $table->dropColumn('track_engagement');
            });
        }

        if (Schema::hasTable($entries) && Schema::hasColumn($entries, 'open_count')) {
            Schema::table($entries, static function (Blueprint $table): void {
                $table->dropIndex(['complained_at']);
                $table->dropColumn(['opened_at', 'open_count', 'clicked_at', 'click_count']);
            });
        }
    }
};
