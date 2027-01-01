<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Capell\MailLog\Contracts\RecipientSuppressionList;
use Capell\MailLog\Enums\MailSuppressionReason;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\MailSuppression;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Mail Log's own list: recipients whose mail complained or hard-bounced, by keyed hash.
 */
final class MailLogSuppressionList implements RecipientSuppressionList
{
    #[Override]
    public function isSuppressed(string $address, bool $includeComplaints = true): bool
    {
        $hash = MailLogRecipient::hashAddress($address);

        if ($hash === null) {
            return false;
        }

        return MailSuppression::query()
            ->where('recipient_hash', $hash)
            ->whereNull('released_at')
            ->unless($includeComplaints, static fn ($query) => $query->where('reason', '!=', MailSuppressionReason::Complaint->value))
            ->exists();
    }

    /** Whether mail to someone this message went to is held back by the list. */
    public function holdsBack(MailLogEntry $entry): bool
    {
        return $this->activeFor($entry)->exists();
    }

    /** Takes the people this message went to off the list, so mail goes to them again. */
    public function releaseFor(MailLogEntry $entry, ?int $releasedBy = null): int
    {
        return $this->activeFor($entry)->update(['released_at' => now(), 'released_by' => $releasedBy]);
    }

    /** @return Builder<MailSuppression> */
    private function activeFor(MailLogEntry $entry): Builder
    {
        return MailSuppression::query()
            ->whereNull('released_at')
            ->whereIn('recipient_hash', $entry->recipients()->select('recipient_hash'));
    }
}
