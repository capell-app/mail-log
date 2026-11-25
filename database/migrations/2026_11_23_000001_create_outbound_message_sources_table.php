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
        $sources = TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources'));
        $entries = TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries'));

        if (! Schema::hasTable($sources)) {
            Schema::create($sources, static function (Blueprint $table): void {
                $table->id();
                $table->string('source_key', 191)->unique();
                $table->string('kind', 16)->index();
                $table->string('source_class')->nullable()->index();
                $table->string('channel', 191)->nullable();
                $table->string('owning_package', 191)->nullable()->index();
                $table->boolean('discovered_statically')->default(false);
                $table->unsignedBigInteger('send_count')->default(0);
                $table->dateTime('first_seen_at');
                $table->timestamp('last_sent_at')->nullable();
                $table->timestamp('reviewed_at')->nullable()->index();
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable($entries) && ! Schema::hasColumn($entries, 'source_key')) {
            Schema::table($entries, static function (Blueprint $table): void {
                $table->string('source_key', 191)->nullable()->index();
                $table->string('owning_package', 191)->nullable();
                $table->string('origin_type', 16)->nullable();
                $table->string('origin_name')->nullable();
            });
        }
    }

    public function down(): void
    {
        $entries = TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries'));

        if (Schema::hasTable($entries) && Schema::hasColumn($entries, 'source_key')) {
            Schema::table($entries, static function (Blueprint $table): void {
                $table->dropIndex(['source_key']);
                $table->dropColumn(['source_key', 'owning_package', 'origin_type', 'origin_name']);
            });
        }

        Schema::dropIfExists(TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources')));
    }
};
