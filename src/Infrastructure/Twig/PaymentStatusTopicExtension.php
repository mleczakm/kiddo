<?php

declare(strict_types=1);

namespace App\Infrastructure\Twig;

use App\Application\Service\Payment\PaymentStatusTopic;
use Twig\Attribute\AsTwigFunction;

final readonly class PaymentStatusTopicExtension
{
    #[AsTwigFunction('payment_status_topic')]
    public function topic(string $paymentId): string
    {
        return PaymentStatusTopic::for($paymentId);
    }
}
