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
        $held = TableName::resolve(Config::string('mail-log.held_messages_table_name', 'outbound_held_messages'));
        $breakers = TableName::resolve(Config::string('mail-log.breakers_table_name', 'outbound_message_breakers'));
        $sources = TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources'));

        if (! Schema::hasTable($breakers)) {
            Schema::create($breakers, static function (Blueprint $table): void {
                $table->id();
                // A source key, or `*` for the pause on every outbound message.
                $table->string('scope_key', 191)->unique();
                $table->string('reason', 32);
                $table->unsignedBigInteger('tripped_by')->nullable();
                $table->dateTime('tripped_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable($held)) {
            Schema::create($held, static function (Blueprint $table): void {
                $table->id();
                $table->string('source_key', 191)->index();
                $table->string('channel', 191)->nullable();
                $table->string('reason', 32);
                $table->string('status', 16)->index();
                // Encrypted serialised message, null when it could not be kept for release.
                $table->longText('payload')->nullable();
                $table->dateTime('held_at');
                $table->timestamp('decided_at')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable($sources) && ! Schema::hasColumn($sources, 'hourly_baseline')) {
            Schema::table($sources, static function (Blueprint $table): void {
                $table->decimal('hourly_baseline', 12, 2)->default(0);
            });
        }
    }

    public function down(): void
    {
        $sources = TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources'));

        if (Schema::hasTable($sources) && Schema::hasColumn($sources, 'hourly_baseline')) {
            Schema::table($sources, static function (Blueprint $table): void {
                $table->dropColumn('hourly_baseline');
            });
        }

        Schema::dropIfExists(TableName::resolve(Config::string('mail-log.held_messages_table_name', 'outbound_held_messages')));
        Schema::dropIfExists(TableName::resolve(Config::string('mail-log.breakers_table_name', 'outbound_message_breakers')));
    }
};
