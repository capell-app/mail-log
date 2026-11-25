<?php

declare(strict_types=1);

namespace Capell\MailLog\Actions;

use Capell\Core\Contracts\Messaging\OutboundMessageCatalogue;
use Capell\Core\Data\Messaging\OutboundMessageSourceData;
use Capell\MailLog\Catalogue\EloquentOutboundMessageCatalogue;
use Capell\MailLog\Models\OutboundMessageSource;
use Capell\MailLog\Support\Breaker\HeldOutboundMessagePayload;
use Capell\MailLog\Support\Breaker\OutboundMessageCircuitBreaker;
use Closure;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * The single point every outbound message passes before Laravel hands it to its channel, from
 * `NotificationSending` (any channel) and `MessageSending` (mail no notification sent). It records
 * the source and tells administrators once about a source never seen before.
 *
 * It returns whether the message may go. Both events let a listener cancel by returning false. A
 * new source is never held for being new; the circuit breaker holds a source only when it sends
 * more than its limits allow, keeping the message built by `$payload` for release.
 *
 * @method static bool run(OutboundMessageSourceData $source, ?Closure $payload = null)
 */
final class CaptureOutboundMessageAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly OutboundMessageCatalogue $catalogue,
        private readonly OutboundMessageCircuitBreaker $breaker,
    ) {}

    /**
     * @param  (Closure(): HeldOutboundMessagePayload)|null  $payload
     */
    public function handle(OutboundMessageSourceData $source, ?Closure $payload = null): bool
    {
        // A catalogue failure must not skip the circuit breaker below.
        try {
            if ($this->catalogue->observe($source) && $this->catalogue instanceof EloquentOutboundMessageCatalogue) {
                $row = $this->catalogue->find($source);

                if ($row instanceof OutboundMessageSource && $row->isNew()) {
                    NotifyAdminsOfNewOutboundMessageAction::run($row);
                }
            }
        } catch (Throwable $throwable) {
            Log::warning('Mail log could not catalogue an outbound message.', ['exception' => $throwable::class]);
        }

        return ! $payload instanceof Closure || $this->breaker->allows($source, $payload);
    }
}
