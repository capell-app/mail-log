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

        if (! Schema::hasTable($sources) || Schema::hasColumn($sources, 'health_thresholds')) {
            return;
        }

        Schema::table($sources, static function (Blueprint $table): void {
            // Per-source alert limits an administrator set, keyed by metric. Null means the configured defaults apply.
            $table->json('health_thresholds')->nullable();
            // The alerts currently open for this source, keyed by metric, so each is announced once and its recovery once.
            $table->json('health_incidents')->nullable();
        });
    }

    public function down(): void
    {
        $sources = TableName::resolve(Config::string('mail-log.sources_table_name', 'outbound_message_sources'));

        if (! Schema::hasTable($sources) || ! Schema::hasColumn($sources, 'health_thresholds')) {
            return;
        }

        Schema::table($sources, static function (Blueprint $table): void {
            $table->dropColumn(['health_thresholds', 'health_incidents']);
        });
    }
};
