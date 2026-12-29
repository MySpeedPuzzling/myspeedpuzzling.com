<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Results\EventSetupFacts;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNightsNow;
use SpeedPuzzling\Web\Results\OnlineHostCards;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Value\League\LeagueNightState;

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
        private OnlineRoundToRun $onlineRoundToRun,
        private OnlineJoinLinks $onlineJoinLinks,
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

        $online = $this->onlineRoundToRun->withOnlineTiming($rounds);
        $round = $this->onlineRoundToRun->among($rounds, $now, $over);

        if ($round === null) {
            return null;
        }

        $alsoThatDay = array_values(array_filter($online, static fn (EventRound $other): bool => $other !== $round
            && $round->round->dayKnown
            && $other->round->dayKnown
            && $other->day == $round->day));

        // The rows of the card's rounds have no button of their own but publishing, so the card has the solid one - also
        // while a later round runs or counts down and a result of the page's main one is still open.
        // Before its day the next step of a draft is what is left to get ready, then publishing
        $controlRoomIsMain = $wizardGoesOn === false && ($now->main !== null
            ? in_array($now->main, [$round, ...$alsoThatDay], true) && $now->main->state !== LeagueNightState::Entered
            : $round->toCome && $competition->isDraft === false);

        return new OnlineHostCards(
            round: $round,
            alsoThatDay: $alsoThatDay,
            controlRoomIsMain: $controlRoomIsMain,
            // What waits is the page's solid button then, and it must not stand third
            workFirst: $wizardGoesOn === false && $controlRoomIsMain === false && $now->main !== null && OnlineRoundToRun::toPlayToday($now->main) === false,
            joinLink: $this->onlineJoinLinks->of(
                $setup->onlineJoinToken,
                joined: $setup->onlineJoiners,
                doorNote: $setup->onlineJoinToken !== null && $setup->hasOnlineVenue
                    ? $this->venueDoor->joinLinkNote($this->competitionRepository->get($competition->id))
                    : null,
            ),
        );
    }
}
