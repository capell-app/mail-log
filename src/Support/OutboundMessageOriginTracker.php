<?php

declare(strict_types=1);

namespace Capell\MailLog\Support;

use Capell\Core\Data\Messaging\OutboundMessageOriginData;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Route;
use Throwable;

/**
 * Remembers what is running, innermost first: a queued job inside a command reports the job. Only
 * a job's display name, a command name or a route name is kept, never arguments or a URL.
 */
final class OutboundMessageOriginTracker
{
    /** @var list<OutboundMessageOriginData> */
    private array $stack = [];

    public function handle(object $event): void
    {
        match (true) {
            $event instanceof JobProcessing => $this->push(new OutboundMessageOriginData(OutboundMessageOriginData::JOB, $this->jobName($event->job))),
            $event instanceof CommandStarting => $this->push(new OutboundMessageOriginData(OutboundMessageOriginData::COMMAND, $event->command)),
            $event instanceof JobProcessed, $event instanceof JobExceptionOccurred => $this->pop(OutboundMessageOriginData::JOB),
            $event instanceof CommandFinished => $this->pop(OutboundMessageOriginData::COMMAND),
            default => null,
        };
    }

    public function current(): OutboundMessageOriginData
    {
        $top = $this->stack[array_key_last($this->stack) ?? -1] ?? null;

        if ($top instanceof OutboundMessageOriginData) {
            return $top;
        }

        try {
            $route = app()->bound('request') ? request()->route() : null;
        } catch (Throwable) {
            $route = null;
        }

        if ($route instanceof Route && is_string($route->getName()) && $route->getName() !== '') {
            return new OutboundMessageOriginData(OutboundMessageOriginData::ROUTE, $route->getName());
        }

        return OutboundMessageOriginData::unknown();
    }

    private function jobName(Job $job): ?string
    {
        try {
            return mb_substr($job->resolveName(), 0, 255);
        } catch (Throwable) {
            return null;
        }
    }

    private function push(OutboundMessageOriginData $origin): void
    {
        $this->stack[] = $origin;
    }

    private function pop(string $type): void
    {
        for ($index = count($this->stack) - 1; $index >= 0; $index--) {
            if ($this->stack[$index]->type === $type) {
                array_splice($this->stack, $index, 1);

                return;
            }
        }
    }
}
