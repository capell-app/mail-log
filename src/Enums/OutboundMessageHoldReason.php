<?php

declare(strict_types=1);

namespace Capell\MailLog\Enums;

/** Why the circuit breaker stopped a source, or every source. */
enum OutboundMessageHoldReason: string
{
    case SourceLimit = 'source_limit';
    case Spike = 'spike';
    case Suspicious = 'suspicious';
    case GlobalLimit = 'global_limit';
    case Paused = 'paused';
    case SourceHeld = 'source_held';
}
