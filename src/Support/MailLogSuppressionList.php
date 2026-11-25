<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Capell\MailLog\Contracts\RecipientSuppressionList;
use Capell\MailLog\Enums\MailSuppressionReason;
use Capell\MailLog\Models\MailLogRecipient;
use Capell\MailLog\Models\MailSuppression;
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
            ->when(! $includeComplaints, static fn ($query) => $query->where('reason', '!=', MailSuppressionReason::Complaint->value))
            ->exists();
    }
}
