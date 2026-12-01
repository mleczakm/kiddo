<?php

declare(strict_types=1);

namespace App\Application\Service;

use App\Application\Repository\SettingRepositoryInterface;
use App\Entity\Setting;
use Brick\Money\Money;
use Doctrine\ORM\EntityManagerInterface;

class PlatformBillingService
{
    private const string PLATFORM_BILLING_KEY = 'platform_billing';

    public function __construct(
        private readonly SettingRepositoryInterface $settingRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly PlatformFeeCalculator $feeCalculator,
    ) {}

    /**
     * @return array{currentDue: numeric-string, pastDue: numeric-string}
     */
    public function getBillingData(): array
    {
        $setting = $this->settingRepository->findOneByKey(self::PLATFORM_BILLING_KEY);

        if ($setting === null) {
            return [
                'currentDue' => '0.00',
                'pastDue' => '0.00',
            ];
        }

        $content = $setting->getContent();
        if (!is_array($content)) {
            return [
                'currentDue' => '0.00',
                'pastDue' => '0.00',
            ];
        }

        return [
            'currentDue' => $this->numericAmountOrZero($content['currentDue'] ?? null),
            'pastDue' => $this->numericAmountOrZero($content['pastDue'] ?? null),
        ];
    }

    /**
     * Add 2% commission to current due when a payment is marked as paid
     * @throws \Brick\Math\Exception\MathException
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\MoneyMismatchException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Brick\Money\Exception\ContextException
     */
    public function addCommissionToCurrentDue(Money $paymentAmount): void
    {
        $commission = $this->feeCalculator->commissionOn($paymentAmount);
        $currentDue = Money::of($this->getBillingData()['currentDue'], 'PLN');
        $newCurrentDue = $currentDue->plus($commission);

        $this->updateBillingData($newCurrentDue->getAmount()->toFloat(), (float) $this->getBillingData()['pastDue']);
    }

    /**
     * Process payment from super admin to lower past due
     * If payment amount > past due, lower current due (even to negative)
     */
    public function processPastDuePayment(float $paymentAmount): void
    {
        $billingData = $this->getBillingData();
        $pastDue = (float) $billingData['pastDue'];
        $currentDue = (float) $billingData['currentDue'];

        $newPastDue = max(0.0, $pastDue - $paymentAmount);

        if ($paymentAmount > $pastDue) {
            $excess = $paymentAmount - $pastDue;
            $newCurrentDue = $currentDue - $excess;
        } else {
            $newCurrentDue = $currentDue;
        }

        $this->updateBillingData($newCurrentDue, $newPastDue);
    }

    /**
     * Set past due as paid (move all past due to current due as negative)
     */
    public function setPastDueAsPaid(): void
    {
        $billingData = $this->getBillingData();
        $pastDue = (float) $billingData['pastDue'];
        $currentDue = (float) $billingData['currentDue'];

        $newPastDue = 0.0;
        $newCurrentDue = $currentDue - $pastDue;

        $this->updateBillingData($newCurrentDue, $newPastDue);
    }

    /**
     * Update billing data in settings
     */
    private function updateBillingData(float $currentDue, float $pastDue): void
    {
        $setting = $this->settingRepository->findOneByKey(self::PLATFORM_BILLING_KEY);

        if ($setting === null) {
            $setting = new Setting();
            $setting->setKey(self::PLATFORM_BILLING_KEY);
            $this->entityManager->persist($setting);
        }

        $setting->setContent([
            'currentDue' => number_format($currentDue, 2, '.', ''),
            'pastDue' => number_format($pastDue, 2, '.', ''),
        ]);

        $this->entityManager->flush();
    }

    /** @return numeric-string */
    private function numericAmountOrZero(mixed $amount): string
    {
        return is_string($amount) && is_numeric($amount) ? $amount : '0.00';
    }

    /**
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Brick\Math\Exception\MathException
     * @throws \Brick\Money\Exception\ContextException
     */
    public function getCurrentDue(): Money
    {
        return Money::of($this->getBillingData()['currentDue'], 'PLN');
    }

    /**
     * @throws \Brick\Math\Exception\NumberFormatException
     * @throws \Brick\Math\Exception\RoundingNecessaryException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Brick\Math\Exception\MathException
     * @throws \Brick\Money\Exception\ContextException
     */
    public function getPastDue(): Money
    {
        return Money::of($this->getBillingData()['pastDue'], 'PLN');
    }

    /**
     * @throws \Brick\Math\Exception\MathException
     * @throws \Brick\Money\Exception\MoneyMismatchException
     * @throws \Brick\Money\Exception\UnknownCurrencyException
     * @throws \Brick\Money\Exception\ContextException
     */
    public function hasPastDue(): bool
    {
        return $this->getPastDue()->isGreaterThan(Money::zero('PLN'));
    }
}
