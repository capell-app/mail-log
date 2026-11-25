<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Capell\MailLog\Contracts\RecipientSuppressionList;
use Override;

/**
 * Asks Mail Log's own list and every list another package has tagged.
 */
final readonly class CompositeSuppressionList implements RecipientSuppressionList
{
    /**
     * @param  iterable<RecipientSuppressionList>  $lists
     */
    public function __construct(private iterable $lists) {}

    #[Override]
    public function isSuppressed(string $address, bool $includeComplaints = true): bool
    {
        foreach ($this->lists as $list) {
            if ($list->isSuppressed($address, $includeComplaints)) {
                return true;
            }
        }

        return false;
    }
}
