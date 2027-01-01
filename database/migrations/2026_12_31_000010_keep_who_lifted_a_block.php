<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/** A block that an administrator lifted keeps who did it, beside when. */
return new class extends Migration
{
    public function up(): void
    {
        $suppressions = TableName::resolve(Config::string('mail-log.suppressions_table_name', 'mail_log_suppressions'));

        if (Schema::hasTable($suppressions) && ! Schema::hasColumn($suppressions, 'released_by')) {
            Schema::table($suppressions, static function (Blueprint $table): void {
                $table->unsignedBigInteger('released_by')->nullable();
            });
        }
    }

    public function down(): void
    {
        $suppressions = TableName::resolve(Config::string('mail-log.suppressions_table_name', 'mail_log_suppressions'));

        if (Schema::hasTable($suppressions) && Schema::hasColumn($suppressions, 'released_by')) {
            Schema::table($suppressions, static function (Blueprint $table): void {
                $table->dropColumn('released_by');
            });
        }
    }
};
