<?php

declare(strict_types=1);

namespace App\Application\Command;

/**
 * Tell browsers watching a payment that its status changed. Dispatched with
 * DispatchAfterCurrentBusStamp so it runs once the change is committed.
 */
final readonly class PublishPaymentStatus implements RunsOutsideTransaction
{
    public function __construct(
        public string $paymentId,
    ) {}
}
