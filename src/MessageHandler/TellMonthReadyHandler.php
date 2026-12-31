<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\TellMonthReady;
use SpeedPuzzling\Web\Query\GetMonthReadyToTell;
use SpeedPuzzling\Web\Query\GetMonthRecapCardAnswers;
use SpeedPuzzling\Web\Query\GetPlayerMonthRecap;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\MonthReadyToTell;
use SpeedPuzzling\Web\Value\DayHours;
use SpeedPuzzling\Web\Value\MonthRecapCalendar;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Once a month, on its first days (docs/features/quiet-notices.md "Your month is ready"): only with a month to show, and only while
 * nobody hid or shared its card on Home.
 */
#[AsMessageHandler]
readonly final class TellMonthReadyHandler
{
    private const int HOUR_FROM = 9;

    public function __construct(
        private GetMonthReadyToTell $getMonthReadyToTell,
        private GetMonthRecapCardAnswers $getMonthRecapCardAnswers,
        private GetPlayerMonthRecap $getPlayerMonthRecap,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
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

        foreach ($this->getMonthReadyToTell->all($now) as $reader) {
            if ($this->isToTell($reader, $now)) {
                $player = $this->playerRepository->get($reader->playerId);
                $this->notificationRepository->save(new Notification(id: Uuid::uuid7(), player: $player, type: NotificationType::MonthReady, notifiedAt: $now));
                $told++;
            }
        }

        return $told;
    }

    private function isToTell(MonthReadyToTell $reader, DateTimeImmutable $now): bool
    {
        $month = MonthRecapCalendar::at($now, $reader->timezone, $reader->country)->noticeMonth();
        $zone = TimezoneIdentifier::daysOf($reader->timezone, $reader->country?->name);

        return $month !== null
            && DayHours::isDay($now, $zone)
            && (int) $now->setTimezone($zone)->format('G') >= self::HOUR_FROM
            // "Next time" is the next month: whoever said yes on the 1st has just seen this one
            && $reader->saidYesAt->setTimezone($zone)->format('Y-m') <= $month->format('Y-m')
            && $this->getMonthRecapCardAnswers->isMonthOver($reader->playerId, $month) === false
            && $this->getPlayerMonthRecap->hasSolve($reader->playerId, $month);
    }
}
