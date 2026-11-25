<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\MailLog\Data\MailLogPurgeResultData;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Enums\MailLogStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\OutboundHeldMessage;
use Capell\MailLog\Settings\MailLogSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Config;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * The daily clean-up. Deletes rows older than the retention setting, in chunks so a large backlog
 * never runs as one long delete, and fails rows the mailer never confirmed within the configured
 * window (a process that died mid-send leaves no other trace). Held messages past the retention
 * period are discarded too, which deletes their stored body and addresses. Records when it last ran.
 *
 * @method static MailLogPurgeResultData run()
 */
final class PurgeMailLogAction
{
    use AsFake;
    use AsObject;

    private const int CHUNK = 1000;

    public function handle(): MailLogPurgeResultData
    {
        $cutoff = now()->subDays(ResolveMailLogSettingsAction::run()->retentionDays);
        $deleted = 0;

        do {
            $ids = MailLogEntry::query()->where('created_at', '<', $cutoff)->orderBy('id')->limit(self::CHUNK)->pluck('id');

            if ($ids->isNotEmpty()) {
                // Deleted explicitly as well as by the foreign key, which SQLite enforces only when enabled.
                MailLogRecipient::query()->whereIn('mail_log_entry_id', $ids->all())->delete();
                $removed = MailLogEntry::query()->whereKey($ids->all())->delete();
                $deleted += is_int($removed) ? $removed : 0;
            }
        } while ($ids->count() === self::CHUNK);

        $this->discardOldHeldMessages($cutoff);

        $unconfirmed = MailLogEntry::query()
            ->where('status', MailLogStatus::Sending)
            ->where('created_at', '<', now()->subMinutes(max(1, Config::integer('mail-log.unconfirmed_after_minutes', 60))))
            ->update([
                'status' => MailLogStatus::Failed,
                'failed_at' => now(),
                'error' => (string) __('capell-mail-log::package.errors.unconfirmed'),
                'updated_at' => now(),
            ]);

        $this->recordPurge();

        return new MailLogPurgeResultData($deleted, $unconfirmed);
    }

    /**
     * A held message keeps its full body and addresses, so it ages out with the log: past the
     * retention period it is discarded exactly as an administrator would discard it. A Sending row that old is a release that died
     * mid-send: it is discarded, never re-sent.
     */
    private function discardOldHeldMessages(CarbonInterface $cutoff): void
    {
        do {
            $ids = OutboundHeldMessage::query()
                ->whereIn('status', [HeldOutboundMessageStatus::Held, HeldOutboundMessageStatus::Sending])
                ->where('held_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get(['id'])
                ->map(static fn (OutboundHeldMessage $message): int => $message->id)
                ->all();

            $discarded = $ids === [] ? 0 : DiscardHeldOutboundMessagesAction::run($ids, includeSending: true);
        } while ($discarded > 0 && count($ids) === self::CHUNK);
    }

    private function recordPurge(): void
    {
        try {
            /** @var MailLogSettings $settings */
            $settings = resolve(MailLogSettings::class);
            $settings->last_purged_at = now()->toIso8601String();
            $settings->save();
        } catch (Throwable) {
            // Settings are not migrated yet; the purge itself still ran.
        }
    }
}
