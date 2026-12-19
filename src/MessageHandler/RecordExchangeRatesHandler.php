<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ExchangeRate;
use SpeedPuzzling\Web\Message\RecordExchangeRates;
use SpeedPuzzling\Web\Repository\ExchangeRateRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordExchangeRatesHandler
{
    public function __construct(
        private ExchangeRateRepository $exchangeRateRepository,
    ) {
    }

    public function __invoke(RecordExchangeRates $message): void
    {
        $day = $message->day->setTime(0, 0);

        foreach ($message->rates as $currency => $czkPerUnit) {
            if ($currency === 'CZK' || $this->exchangeRateRepository->find($day, $currency) !== null) {
                continue;
            }

            $this->exchangeRateRepository->save(new ExchangeRate(Uuid::uuid7(), $day, $currency, $czkPerUnit));
        }
    }
}
