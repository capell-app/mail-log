<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\View;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The mail health section of the operations digest as Markdown, ready to place in the digest mail.
 * Returns an empty string on a day with no mail and no open alerts, so the digest leaves it out.
 *
 * @method static string run(CarbonImmutable $date, int $limit = 5)
 */
final class RenderMailHealthDigestSectionAction
{
    use AsFake;
    use AsObject;

    public function handle(CarbonImmutable $date, int $limit = 5): string
    {
        $digest = BuildMailHealthDigestAction::run($date, $limit);

        if ($digest->isEmpty()) {
            return '';
        }

        return trim(View::make('capell-mail-log::digest.section', ['digest' => $digest])->render());
    }
}
