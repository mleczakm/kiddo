<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Application\UseCase\CancelAndRequestRefund;
use App\Message\RefundLessonBooking;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class RefundLessonBookingHandler
{
    public function __construct(
        private readonly CancelAndRequestRefund $cancelAndRequestRefund,
    ) {}

    /**
     * @throws \Symfony\Component\Messenger\Exception\ExceptionInterface
     * @throws \LogicException
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \RuntimeException
     * @throws \Doctrine\ORM\Exception\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     * @throws \Brick\Math\Exception\MathException
     */
    public function __invoke(RefundLessonBooking $command): void
    {
        ($this->cancelAndRequestRefund)(
            $command->getBookingId(),
            $command->getLessonId(),
            $command->getRefundedBy()->getId() ?? throw new \LogicException('Refunding user has no id'),
            $command->getReason(),
        );
    }
}
