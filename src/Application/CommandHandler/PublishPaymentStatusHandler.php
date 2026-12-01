<?php

declare(strict_types=1);

namespace App\Application\CommandHandler;

use App\Application\Command\PublishPaymentStatus;
use App\Application\Service\Payment\PaymentStatusTopic;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Publishes to the Mercure hub embedded in the Swoole server (swoole_bundle_mercure): an
 * in-process call that fans out to every HTTP worker. A failure only costs the push - the
 * payment views keep a slow fallback poll.
 */
final readonly class PublishPaymentStatusHandler
{
    public function __construct(
        private HubInterface $hub,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(PublishPaymentStatus $command): void
    {
        try {
            $this->hub->publish(
                new Update(
                    PaymentStatusTopic::for($command->paymentId),
                    json_encode(['payment' => $command->paymentId], \JSON_THROW_ON_ERROR),
                    private: true,
                ),
            );
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not publish the payment status update.', [
                'payment' => $command->paymentId,
                'exception' => $exception,
            ]);
        }
    }
}
