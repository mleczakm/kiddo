<?php

declare(strict_types=1);

namespace App\Application\CommandHandler;

use App\Application\Command\PurgeOldFeedback;
use App\Application\Feedback\FeedbackRequests;

// Tagged as a message handler by services.yaml (everything directly under Application/CommandHandler/).
final readonly class PurgeOldFeedbackHandler
{
    public function __construct(
        private FeedbackRequests $requests,
    ) {}

    /** @throws \Doctrine\DBAL\Exception */
    public function __invoke(PurgeOldFeedback $_command): void
    {
        $this->requests->purge();
    }
}
