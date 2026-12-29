<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\EstimateStoreShares;
use SpeedPuzzling\Web\Repository\RevenuePaymentRepository;
use SpeedPuzzling\Web\Value\Revenue\StoreShare;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EstimateStoreSharesHandler
{
    public function __construct(
        private RevenuePaymentRepository $paymentRepository,
    ) {
    }

    public function __invoke(EstimateStoreShares $message): void
    {
        $payments = $this->paymentRepository->findOfStores();
        $countries = [];

        foreach ($payments as $payment) {
            if ($payment->country !== null && $payment->subscriptionRef !== null) {
                $countries[$payment->subscriptionRef] = $payment->country;
            }
        }

        foreach ($payments as $payment) {
            // A row older than the column takes the country of its subscription's other payments
            $payment->country ??= $countries[$payment->subscriptionRef ?? ''] ?? null;

            $share = StoreShare::of($payment->amountCzk, $payment->source, $payment->country, $payment->paidAt);
            $payment->taxCzk = $share->taxCzk;
            $payment->feeCzk = $share->feeCzk;
        }
    }
}
