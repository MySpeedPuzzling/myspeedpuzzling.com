<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\CompetitionNotEditable;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Message\SetUpOnlineTimingForRounds;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\OnlineTimingSetUp;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSetUp;
use SpeedPuzzling\Web\Value\OnlineSeasonRound;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Everything is checked before the first write: each event is one the player may edit and a date of this series, each
 * round is that event's. Then every round that can take it is turned on and gets the settings by the rules of
 * EnableOnlineRound and UpdateOnlineRoundSettings (OnlineRoundSetUp). It reads once for all rounds, not once each: 24
 * dates with 6 rounds are pinned in SetUpOnlineTimingForRoundsHandlerTest.
 */
#[AsMessageHandler]
readonly final class SetUpOnlineTimingForRoundsHandler
{
    public function __construct(
        private CompetitionSeriesRepository $competitionSeriesRepository,
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineStageSettingsRepository $onlineStageSettingsRepository,
        private PlayerRepository $playerRepository,
        private GetCompetitionPermissions $getCompetitionPermissions,
        private OnlineRoundSetUp $onlineRoundSetUp,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws CompetitionNotEditable
     * @throws CompetitionRoundNotFound a round of another event or series, or one deleted meanwhile - nothing is set up
     */
    public function __invoke(SetUpOnlineTimingForRounds $message): OnlineTimingSetUp
    {
        $series = $this->competitionSeriesRepository->get($message->seriesId);
        $actor = $this->playerRepository->get($message->actingPlayerId);

        if ($actor->isAdmin === false) {
            $permissions = $this->getCompetitionPermissions->forPlayer($actor->id->toString());

            foreach (array_keys($message->roundIds) as $competitionId) {
                if ($permissions->canEditCompetition($competitionId) === false) {
                    throw new CompetitionNotEditable();
                }
            }
        }

        $roundIds = array_merge(...array_values($message->roundIds));
        $rounds = [];

        foreach ($this->competitionRoundRepository->withEvents($roundIds) as $round) {
            if (
                $round->competition->series === null
                || $round->competition->series->id->equals($series->id) === false
                || in_array($round->id->toString(), $message->roundIds[$round->competition->id->toString()] ?? [], true) === false
            ) {
                throw new CompetitionRoundNotFound();
            }

            $rounds[] = $round;
        }

        if (count($rounds) !== count($roundIds)) {
            throw new CompetitionRoundNotFound();
        }

        $inUse = array_map(
            static fn (OnlineRound $onlineRound): string => $onlineRound->round->id->toString(),
            $this->onlineRoundRepository->ofRounds($roundIds),
        );
        $now = $this->clock->now();
        $setUp = 0;
        $leftAlone = [];
        // event id => whom its people may meet changed
        $events = [];
        $online = $this->onlineRoundRepository->withOnlineTimingAmong(array_map(strval(...), array_keys($message->roundIds)));
        $withStageSettings = $this->onlineStageSettingsRepository->existingAmong(array_map(strval(...), array_keys($message->roundIds)));
        // An edition never has an organisation of its own
        $hasVenue = $this->onlineRoundSetUp->hasVenue($series->organization);

        foreach ($rounds as $round) {
            $roundId = $round->id->toString();

            if (OnlineSeasonRound::ofRound($round, in_array($roundId, $inUse, true), $now) !== OnlineSeasonRound::Free) {
                $leftAlone[] = $round->competition->name . ', ' . $round->name;

                continue;
            }

            $competitionId = $round->competition->id->toString();
            $this->onlineRoundSetUp->presetEvent(
                competition: $round->competition,
                // Its first round of this very message has set the presets already
                hasOnlineRounds: isset($online[$competitionId]) || isset($events[$competitionId]),
                hasStageSettings: isset($withStageSettings[$competitionId]),
                by: $actor,
                now: $now,
            );
            $onlineRound = $this->onlineRoundSetUp->turnOn($round, $hasVenue, $actor, $now);
            $whoMeetsWhomChanged = $this->onlineRoundSetUp->changeSettings($onlineRound, $message->settingsOf($roundId), $now);
            $events[$competitionId] = ($events[$competitionId] ?? false) || $whoMeetsWhomChanged;
            $setUp++;
        }

        $linksGiven = 0;

        foreach ($events as $competitionId => $whoMeetsWhomChanged) {
            $linksGiven += $this->onlinePersonalLinks->giveMissing($competitionId, $now);

            if ($whoMeetsWhomChanged) {
                $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($competitionId), [new DispatchAfterCurrentBusStamp()]);
            }
        }

        return new OnlineTimingSetUp(rounds: $setUp, leftAlone: $leftAlone, linksGiven: $linksGiven);
    }
}
