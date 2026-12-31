<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\TellMonthReady;
use SpeedPuzzling\Web\Message\TellPortionOfMonthReady;
use SpeedPuzzling\Web\Query\GetMonthReadyToTell;
use SpeedPuzzling\Web\Query\GetMonthRecapCardAnswers;
use SpeedPuzzling\Web\Query\GetPlayerMonthRecap;
use SpeedPuzzling\Web\Query\GetUntoldReaders;
use SpeedPuzzling\Web\Results\MonthReadyToTell;
use SpeedPuzzling\Web\Value\DayHours;
use SpeedPuzzling\Web\Value\MonthRecapCalendar;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Once a month, on its first days (docs/features/quiet-notices.md "Your month is ready"): only with a month to show, and only while
 * nobody hid or shared its card on Home. Only reads: a run that stops midway keeps what its portions committed.
 */
#[AsMessageHandler]
readonly final class TellMonthReadyHandler
{
    private const int HOUR_FROM = 9;

    public function __construct(
        private GetMonthReadyToTell $getMonthReadyToTell,
        private GetMonthRecapCardAnswers $getMonthRecapCardAnswers,
        private GetPlayerMonthRecap $getPlayerMonthRecap,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many were told
     */
    public function __invoke(TellMonthReady $message): int
    {
        $now = $this->clock->now();
        $told = 0;

        // No zone of the world is in the first days of a month: nobody is asked for
        if ((int) $now->modify('-1 day')->format('j') > MonthRecapCalendar::LAST_NOTICE_DAY && (int) $now->modify('+1 day')->format('j') > MonthRecapCalendar::LAST_NOTICE_DAY) {
            return 0;
        }

        $readers = array_filter($this->getMonthReadyToTell->all(), fn (MonthReadyToTell $reader): bool => $this->isTheHour($reader, $now));

        foreach (array_chunk($readers, GetUntoldReaders::PORTION) as $portion) {
            $told += $this->tell($portion, $now);
        }

        return $told;
    }

    /**
     * @param list<MonthReadyToTell> $portion
     */
    private function tell(array $portion, DateTimeImmutable $now): int
    {
        $untold = array_flip($this->getMonthReadyToTell->untold(array_map(static fn (MonthReadyToTell $reader): string => $reader->playerId, $portion), $now));
        $readerIds = [];

        foreach ($portion as $reader) {
            if (isset($untold[$reader->playerId]) && $this->isThereAMonthToShow($reader, $now)) {
                $readerIds[] = $reader->playerId;
            }
        }

        if ($readerIds === []) {
            return 0;
        }

        $told = $this->messageBus->dispatch(new TellPortionOfMonthReady($readerIds))->last(HandledStamp::class)?->getResult();

        return is_int($told) ? $told : 0;
    }

    private function isTheHour(MonthReadyToTell $reader, DateTimeImmutable $now): bool
    {
        $month = $this->month($reader, $now);
        $zone = TimezoneIdentifier::daysOf($reader->timezone, $reader->country?->name);

        return $month !== null
            && DayHours::isDay($now, $zone)
            && (int) $now->setTimezone($zone)->format('G') >= self::HOUR_FROM
            // "Next time" is the next month: whoever said yes on the 1st has just seen this one
            && $reader->saidYesAt->setTimezone($zone)->format('Y-m') <= $month->format('Y-m');
    }

    private function isThereAMonthToShow(MonthReadyToTell $reader, DateTimeImmutable $now): bool
    {
        $month = $this->month($reader, $now);

        return $month !== null
            && $this->getMonthRecapCardAnswers->isMonthOver($reader->playerId, $month) === false
            && $this->getPlayerMonthRecap->hasSolve($reader->playerId, $month);
    }

    private function month(MonthReadyToTell $reader, DateTimeImmutable $now): null|DateTimeImmutable
    {
        return MonthRecapCalendar::at($now, $reader->timezone, $reader->country)->noticeMonth();
    }
}
