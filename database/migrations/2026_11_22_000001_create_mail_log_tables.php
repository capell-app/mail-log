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
        $recipients = TableName::resolve(Config::string('mail-log.recipients_table_name', 'mail_log_recipients'));

        if (! Schema::hasTable($entries)) {
            Schema::create($entries, static function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('mailer', 64)->nullable()->index();
                $table->string('mailable_class')->nullable()->index();
                $table->string('notification_class')->nullable()->index();
                $table->string('subject')->nullable();
                $table->unsignedSmallInteger('recipient_count')->default(0);
                $table->string('status', 16)->index();
                $table->string('provider_message_id', 191)->nullable()->index();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('bounced_at')->nullable();
                $table->timestamp('complained_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->string('error', 500)->nullable();
                $table->timestamps();

                $table->index(['status', 'created_at']);
                $table->index('created_at');
            });
        }

        if (! Schema::hasTable($recipients)) {
            Schema::create($recipients, static function (Blueprint $table) use ($entries): void {
                $table->id();
                $table->foreignId('mail_log_entry_id')->constrained($entries)->cascadeOnDelete();
                $table->string('kind', 8);
                $table->char('recipient_hash', 64)->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve(Config::string('mail-log.recipients_table_name', 'mail_log_recipients')));
        Schema::dropIfExists(TableName::resolve(Config::string('mail-log.table_name', 'mail_log_entries')));
    }
};
