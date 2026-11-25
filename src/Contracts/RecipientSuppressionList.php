<?php

declare(strict_types=1);

namespace Capell\MailLog\Contracts;

/**
 * A list of recipients that must not be sent to. Mail Log keeps its own from complaints and hard
 * bounces; a package that keeps another, such as a newsletter unsubscribe list, tags its
 * implementation `RecipientSuppressionList::TAG` and sending consults it too. Neither package
 * needs the other installed.
 *
 * Lists receive the plain address because they hash it their own way. A list must never log it.
 */
interface RecipientSuppressionList
{
    public const string TAG = 'capell.mail-log.suppression-lists';

    /**
     * @param  bool  $includeComplaints  false for sign-in and security mail, which a spam complaint about other mail must not block
     */
    public function isSuppressed(string $address, bool $includeComplaints = true): bool;
}
