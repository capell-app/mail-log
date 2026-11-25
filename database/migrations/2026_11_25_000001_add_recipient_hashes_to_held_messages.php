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

        if (Schema::hasTable($held) && ! Schema::hasColumn($held, 'recipient_hashes')) {
            Schema::table($held, static function (Blueprint $table): void {
                // Keyed hashes of every address on the held message, so privacy erasure can find it without decrypting the payload.
                $table->json('recipient_hashes')->nullable();
            });
        }
    }

    public function down(): void
    {
        $held = TableName::resolve(Config::string('mail-log.held_messages_table_name', 'outbound_held_messages'));

        if (Schema::hasTable($held) && Schema::hasColumn($held, 'recipient_hashes')) {
            Schema::table($held, static function (Blueprint $table): void {
                $table->dropColumn('recipient_hashes');
            });
        }
    }
};
