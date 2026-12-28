<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * Keeps Sentry events in memory instead of sending them.
 */
final class RecordingSentryTransport implements TransportInterface
{
    /** @var list<Event> */
    public array $events = [];

    #[\Override]
    public function send(Event $event): Result
    {
        $this->events[] = $event;

        return new Result(ResultStatus::success(), $event);
    }

    #[\Override]
    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}
