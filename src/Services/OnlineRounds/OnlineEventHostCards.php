<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Results\EventSetupFacts;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Results\OnlineHostCards;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Value\League\LeagueNightState;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What a host of an online event looks for first (OnlineHostCards): the control room and the join link, always at the top
 * of the event's Overview. Only for an event with a round that uses online timing - without one there is no control room
 * and no join link can be turned on (EnableOnlineJoin) - and until the event is over and nothing waits. Not for a
 * rejected event: what to do there is in its notice.
 *
 * Reads what the page has read already (its rounds, the setup facts, OnlineRoundTools' one statement for all rounds of
 * the event); only an event with an online venue reads that venue for the door's note.
 */
readonly final class OnlineEventHostCards
{
    public function __construct(
        private OnlineRoundTools $onlineRoundTools,
        private UrlGeneratorInterface $urlGenerator,
        private NameTagQrCode $qrCode,
        private CompetitionRepository $competitionRepository,
        private VenueDoor $venueDoor,
    ) {
    }

    /**
     * @param list<EventRound> $rounds by start
     * @param LeagueNightsNow<EventRound> $now
     * @param bool $over the event is over (it has no "Get ready" anymore)
     * @param bool $wizardGoesOn going on in the wizard is the page's solid button
     */
    public function of(CompetitionEvent $competition, array $rounds, LeagueNightsNow $now, EventSetupFacts $setup, bool $over, bool $wizardGoesOn): null|OnlineHostCards
    {
        if ($competition->isOnline === false || ($competition->seriesId === null && $competition->rejectedAt !== null)) {
            return null;
        }

        $online = array_values(array_filter($rounds, fn (EventRound $round): bool => $this->onlineRoundTools->forRound($round->round->id) !== null));
        $round = self::roundToRun($online, $now->main, $over === false || $now->main !== null);

        if ($round === null) {
            return null;
        }

        $joinUrl = $setup->onlineJoinToken !== null
            ? $this->urlGenerator->generate('online_join_link', ['token' => $setup->onlineJoinToken], UrlGeneratorInterface::ABSOLUTE_URL)
            : null;

        // Before its day the next step of a draft is what is left to get ready, then publishing
        $controlRoomIsMain = $wizardGoesOn === false && ($now->main !== null
            ? $now->main === $round && $round->state !== LeagueNightState::Entered
            : $round->toCome && $competition->isDraft === false);

        return new OnlineHostCards(
            round: $round,
            alsoThatDay: array_values(array_filter($online, static fn (EventRound $other): bool => $other !== $round
                && $round->round->dayKnown
                && $other->round->dayKnown
                && $other->day == $round->day)),
            controlRoomIsMain: $controlRoomIsMain,
            // What waits is the page's solid button then, and it must not stand third
            workFirst: $wizardGoesOn === false && $controlRoomIsMain === false && $now->main !== null && self::toPlayToday($now->main) === false,
            joinUrl: $joinUrl,
            joinQr: $joinUrl !== null ? $this->qrCode->svg($joinUrl) : null,
            joined: $setup->onlineJoiners,
            joinDoorNote: $joinUrl !== null && $setup->hasOnlineVenue
                ? $this->venueDoor->joinLinkNote($this->competitionRepository->get($competition->id))
                : null,
        );
    }

    /**
     * Today's round still to be played, else today's whose results wait to be published, else the next one to come, else
     * the one that waits longest (its row has no button of its own then), else today's published one, else ($withPlayed)
     * the last one played
     *
     * @param list<EventRound> $rounds by start
     */
    private static function roundToRun(array $rounds, null|EventRound $main, bool $withPlayed): null|EventRound
    {
        $todayToPublish = $toCome = $todayPublished = $played = null;

        foreach ($rounds as $round) {
            if ($round->today === false) {
                if ($round->toCome) {
                    $toCome ??= $round;
                } else {
                    $played = $round;
                }
            } elseif (self::toPlayToday($round)) {
                return $round;
            } elseif ($round->state === LeagueNightState::Entered) {
                $todayToPublish ??= $round;
            } else {
                $todayPublished = $round;
            }
        }

        $waiting = in_array($main, $rounds, true) ? $main : null;

        return $todayToPublish ?? $toCome ?? $waiting ?? $todayPublished ?? ($withPlayed ? $played : null);
    }

    /**
     * Today's, still to come or running, or its results are not all in
     */
    private static function toPlayToday(EventRound $round): bool
    {
        return $round->today && !in_array($round->state, [LeagueNightState::Entered, LeagueNightState::Incomplete, LeagueNightState::Published], true);
    }
}
