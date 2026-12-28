<?php

declare(strict_types=1);

namespace Capell\MailLog\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\SecurityMessageSources;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * The catalogue is read by the same global administrators who may read the mail log. Marking a
 * source reviewed is the only change allowed, and needs its own permission; rows are never created or deleted
 * from the admin.
 */
final class OutboundMessageSourcePolicy
{
    use ResolvesShieldPermission;

    public const string SUBJECT = 'OutboundMessageSource';

    public function viewAny(User $user): bool
    {
        return Gate::forUser($user)->allows('viewAny', MailLogEntry::class);
    }

    public function view(User $user, OutboundMessageSource $source): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Marking a source reviewed needs its own permission as well as read access, so an
     * administrator can be allowed to see the catalogue without clearing its warnings.
     */
    public function review(User $user, OutboundMessageSource $source): bool
    {
        if (! $source->isNew() || ! $this->viewAny($user)) {
            return false;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission('review', self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Switching opens and clicks on or off needs the same permission as reviewing a source, because it
     * decides what is recorded about recipients. Sign-in and security mail can never be switched on.
     */
    public function manageEngagement(User $user, OutboundMessageSource $source): bool
    {
        if (SecurityMessageSources::isSecurity($source->source_class) || ! $this->viewAny($user)) {
            return false;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission('review', self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Changing a source's alert limits needs the same permission as reviewing it, because a limit set too
     * high hides a failing source from administrators.
     */
    public function manageHealth(User $user, OutboundMessageSource $source): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission('review', self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, OutboundMessageSource $source): bool
    {
        return false;
    }

    public function delete(User $user, OutboundMessageSource $source): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
