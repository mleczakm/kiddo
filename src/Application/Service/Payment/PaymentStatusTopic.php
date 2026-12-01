<?php

declare(strict_types=1);

namespace App\Application\Service\Payment;

/**
 * Mercure topic announcing that a payment's status changed. Updates on it are private: only a
 * browser holding a subscriber cookie for this exact topic (minted while it renders the payment)
 * receives them, and they carry no data beyond the payment id - the page re-fetches the state.
 */
final class PaymentStatusTopic
{
    public static function for(string $paymentId): string
    {
        return 'urn:kiddo:payment:' . $paymentId;
    }
}
