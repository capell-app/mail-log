<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Data\Privacy\PrivacySubject;
use Capell\MailLog\Enums\HeldOutboundMessageStatus;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\OutboundHeldMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Removes a person from the log: their recipient rows are deleted, and any message left with no
 * recipient at all is deleted with them. A message that also went to other people keeps its row
 * for those people, with nothing left that points back to this person. Held messages that include
 * the person are discarded and their stored content deleted.
 *
 * @method static int run(PrivacySubject $subject)
 */
final class EraseMailLogPrivacyDataAction
{
    use AsFake;
    use AsObject;

    public function handle(PrivacySubject $subject): int
    {
        $hashes = ResolveMailLogSubjectHashesAction::run($subject);

        if ($hashes === []) {
            return 0;
        }

        return DB::transaction(function () use ($hashes): int {
            $this->discardHeldMessages($hashes);

            $entryIds = MailLogRecipient::query()->whereIn('recipient_hash', $hashes)->distinct()->pluck('mail_log_entry_id')->all();

            if ($entryIds === []) {
                return 0;
            }

            MailLogRecipient::query()->whereIn('recipient_hash', $hashes)->delete();

            $orphaned = MailLogEntry::query()->whereKey($entryIds)->whereDoesntHave('recipients')->pluck('id')->all();

            if ($orphaned !== []) {
                MailLogEntry::query()->whereKey($orphaned)->delete();
            }

            // Messages kept for other recipients drop to their remaining count.
            foreach (MailLogEntry::query()->whereKey($entryIds)->withCount('recipients')->get() as $entry) {
                $entry->forceFill(['recipient_count' => $entry->getAttribute('recipients_count')])->save();
            }

            return count($entryIds);
        });
    }

    /**
     * Held messages keep their addresses encrypted in the payload, so they are found by the hashes stored beside it.
     * A held message that includes the person is discarded whole, which deletes its content; the hashes go from every
     * row that carried them, so no decided row still points at the person.
     *
     * @param  list<string>  $hashes
     */
    private function discardHeldMessages(array $hashes): void
    {
        $matching = OutboundHeldMessage::query()->where(static function (Builder $query) use ($hashes): void {
            foreach ($hashes as $hash) {
                $query->orWhereJsonContains('recipient_hashes', $hash);
            }
        });

        $held = (clone $matching)->whereIn('status', [HeldOutboundMessageStatus::Held, HeldOutboundMessageStatus::Sending])->get(['id'])->map(static fn (OutboundHeldMessage $message): int => $message->id)->all();

        if ($held !== []) {
            DiscardHeldOutboundMessagesAction::run($held, includeSending: true);
        }

        $matching->update(['recipient_hashes' => null]);
    }
}
