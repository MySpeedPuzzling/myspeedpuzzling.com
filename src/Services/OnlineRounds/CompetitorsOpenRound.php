<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetVenueEvents;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Results\EventAttendance;
use SpeedPuzzling\Web\Results\PartnersAtEvent;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * Whether a round of this competitor is open right now: whoever lost the tab must find the way back at once, so "Open my
 * competition page" is then the event page's one solid button, whatever the header has
 * (docs/features/events-page/detail-pages.md "Taking part").
 *
 * No rule of its own, each part is asked where it lives:
 * - check-in: from GetVenueEvents::OPENS_BEFORE_HOURS before the day's first online round until the round begins - the
 *   same hours for an event without a venue;
 * - countdown, running and extra time: the round's clock (RoundClock);
 * - after it: the lounge of its day (LoungeDay::isOpenAt() - a host may close it sooner or keep it open).
 *
 * Theirs is a round they are entered in - or one they checked in to with a partner a host still has to confirm
 * (PartnersOfEvent): they sit on their page's waiting screen.
 */
readonly final class CompetitorsOpenRound
{
    public function __construct(
        private LoungeDays $loungeDays,
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private PartnersOfEvent $partnersOfEvent,
        private ClockInterface $clock,
    ) {
    }

    /**
     * For the event and edition page: asked only for somebody who has the button, and only where the header has a solid one
     * ("Registration", "Add my time") - everywhere else the button is solid anyway and nothing is read.
     */
    public function takesOverFromTheHeader(string $competitionId, EventAttendance $attendance, bool $eventIsPast): bool
    {
        return $attendance->onlineParticipantId !== null
            && ($eventIsPast || $attendance->registration !== null)
            && $this->has($competitionId, $attendance->onlineParticipantId);
    }

    /**
     * Two statements, a third one while a round of the event is open; who is entered in none of the open ones asks for the
     * partners as well (PartnersOfEvent keeps them for the whole event)
     */
    public function has(string $competitionId, string $participantId): bool
    {
        $now = $this->clock->now();
        $openRoundIds = [];

        foreach ($this->loungeDays->allOf($competitionId) as $day) {
            foreach ($day->rounds as $round) {
                if (self::isOpen($day, $round, $now)) {
                    $openRoundIds[] = strtolower($round->id->toString());
                }
            }
        }

        if ($openRoundIds === []) {
            return false;
        }

        return $this->competitionParticipantRoundRepository->findOfParticipantInRounds($participantId, $openRoundIds) !== []
            || array_any(
                $this->partnersOfEvent->of($competitionId, $participantId, $now),
                static fn (PartnersAtEvent $line): bool => $line->state === PartnersAtEvent::TO_CONFIRM && in_array($line->roundId, $openRoundIds, true),
            );
    }

    private static function isOpen(LoungeDay $day, CompetitionRound $round, DateTimeImmutable $now): bool
    {
        $clock = $day->clockOf($round, $now);

        return match (true) {
            $clock->isLive(), $clock->isInExtraTime() => true,
            // Never started: no longer than the day itself
            $clock->isWaiting() => $now >= $day->opensAt->modify('-' . GetVenueEvents::OPENS_BEFORE_HOURS . ' hours') && $now < $day->closesAt(),
            default => $day->isOpenAt($now),
        };
    }
}
