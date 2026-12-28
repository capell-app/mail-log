<?php

declare(strict_types=1);

namespace Capell\MailLog\Policies;

use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\MailLog\Models\MailLogEntry;
use Capell\MailLog\Models\OutboundHeldMessage;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Held messages are listed to the administrators who may read the mail log. Releasing, discarding,
 * pausing and resuming change what the site sends, so they need the separate manage permission and
 * a global administrator. Rows are only ever created by the circuit breaker.
 */
final class OutboundHeldMessagePolicy
{
    use ResolvesShieldPermission;

    public const string SUBJECT = 'OutboundHeldMessage';

    public function viewAny(User $user): bool
    {
        return Gate::forUser($user)->allows('viewAny', MailLogEntry::class);
    }

    public function view(User $user, OutboundHeldMessage $message): bool
    {
        return $this->viewAny($user);
    }

    /** Release, discard, pause and resume. */
    public function manage(User $user): bool
    {
        if (! SiteScope::isGlobalActor($user)) {
            return false;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($user, self::permission('manage', self::SUBJECT));
        } catch (Throwable) {
            return false;
        }
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, OutboundHeldMessage $message): bool
    {
        return false;
    }

    public function delete(User $user, OutboundHeldMessage $message): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
