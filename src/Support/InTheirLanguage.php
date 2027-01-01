<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Capell\Admin\Support\Users\AccountEmail;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Traits\Localizable;

/** Writes a notice for each administrator in their own language, not in that of the visitor whose mail caused it. */
final class InTheirLanguage
{
    use Localizable;

    /**
     * @param  iterable<Model>  $people
     * @param  Closure(Model): mixed  $tell
     */
    public static function tell(iterable $people, Closure $tell): void
    {
        $self = new self;

        foreach ($people as $person) {
            $self->withLocale(AccountEmail::locale($person), static fn (): mixed => $tell($person));
        }
    }
}
