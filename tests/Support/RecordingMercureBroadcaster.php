<?php

declare(strict_types=1);

namespace App\Tests\Support;

use SwooleBundle\Mercure\Hub\Broadcaster;
use SwooleBundle\Mercure\Hub\Message;

/**
 * Test-env replacement for the hub's Swoole broadcaster: records what would have been pushed to
 * browsers (the test runs outside a Swoole server, where there are no subscribers).
 */
final class RecordingMercureBroadcaster implements Broadcaster
{
    /** @var list<Message> */
    public array $messages = [];

    #[\Override]
    public function broadcast(Message $message): void
    {
        $this->messages[] = $message;
    }
}
