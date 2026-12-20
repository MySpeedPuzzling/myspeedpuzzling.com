<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The other rounds of the event a personal link's person was in (README §5.4 "After a round"): what their page still shows
 * of them once it is about another round. Only ever the link's own rows - never in the state, whose reads are many; the
 * page asks for it once (ApiEarlierRoundsController).
 *
 * @phpstan-type OnlineEarlierRound array{
 *     id: string,
 *     name: string,
 *     endedAtMs: null|int,
 *     result: null|array{state: string, place: null|int, seconds: null|int, pieces: null|int},
 *     timelapse: bool,
 *     resultsUrl: null|string,
 * }
 */
readonly final class OnlineEarlierRounds
{
    // As long as the page asks for a video that is being made (timelapse_video_panel.js POLL_FOR_MS)
    private const int TIMELAPSE_COMES_WITHIN_MS = 90 * 60_000;

    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private AdvanceSolving $advanceSolving,
        private OnlineBoard $onlineBoard,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private GetOnlineTimelapseVideos $getOnlineTimelapseVideos,
        private OnlineRoundResultsLink $onlineRoundResultsLink,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Their rounds that are over, without the one their page is about - the latest first; one they took no part in is left
     * out
     *
     * @return list<OnlineEarlierRound>
     */
    public function of(OnlineAccessContext $access): array
    {
        $now = $this->clock->now();
        $participantId = strtolower($access->participant->id->toString());
        $ended = [];

        foreach ($this->onlineRoundRepository->ofCompetition($access->competition->id->toString()) as $onlineRound) {
            $clock = RoundClock::fromRound($onlineRound->round, $now);

            if ($clock->hasEnded() && $onlineRound->round->id->toString() !== $access->round?->id->toString()) {
                $ended[$onlineRound->round->id->toString()] = [$onlineRound, $clock];
            }
        }

        $rowIds = [];
        $ownRowIds = [];

        foreach ($this->competitionParticipantRoundRepository->findOfParticipantInRounds($participantId, array_keys($ended)) as $memberRound) {
            $row = OnlineEntryHolder::rowOf($memberRound);

            if ($row !== null) {
                $rowIds[$memberRound->round->id->toString()] = strtolower($row->id->toString());
                $ownRowIds[$memberRound->round->id->toString()] = strtolower($memberRound->id->toString());
            }
        }

        $readyAt = $this->onlineEntryRepository->readyAtOfEntries(array_values($rowIds));
        $rounds = [];

        foreach ($rowIds as $roundId => $rowId) {
            [$onlineRound, $clock] = $ended[$roundId];
            $result = $this->resultOf($roundId, $participantId);

            if ($result === null && !isset($readyAt[$rowId])) {
                continue;
            }

            $rounds[] = [
                'id' => $roundId,
                'name' => $onlineRound->round->name,
                'endedAtMs' => $clock->endsAtMs,
                'result' => $result,
                'timelapse' => $onlineRound->usesCamera() && isset($readyAt[$rowId]) && $rowId === $ownRowIds[$roundId]
                    && $this->hasTimelapse($access, $rowId, $clock->endsAtMs ?? 0, RoundClock::milliseconds($now)),
                'resultsUrl' => $this->onlineRoundResultsLink->of($onlineRound->round),
            ];
        }

        usort($rounds, static fn (array $a, array $b): int => [$b['endedAtMs'], $b['id']] <=> [$a['endedAtMs'], $a['id']]);

        return $rounds;
    }

    /**
     * The row that holds this person's online entry in a round of their event - as OnlineAccess does for the page's own
     * round: null when they are not entered there, and when they solved it in advance (venue-parts.md §7: no entry of the
     * live round)
     */
    public function entryIdIn(OnlineAccessContext $access, string $roundId): null|string
    {
        $onlineRound = array_find(
            $this->onlineRoundRepository->ofCompetition($access->competition->id->toString()),
            static fn (OnlineRound $one): bool => $one->round->id->toString() === strtolower($roundId),
        );
        $memberRound = $onlineRound === null ? null : $this->competitionParticipantRoundRepository->findOfParticipantInRound($access->participant->id->toString(), $roundId);
        $row = $memberRound === null ? null : OnlineEntryHolder::rowOf($memberRound);

        if ($onlineRound === null || $row === null) {
            return null;
        }

        $rowId = $row->id->toString();

        return $onlineRound->advanceEverAllowed && $this->advanceSolving->keepsOutOfTheLiveRound($rowId) ? null : $rowId;
    }

    /**
     * Their own row in a round of their event that is over, for a page that still shows it while the link is at the next one
     * (the window's answers go to the round they were asked about) - null: the round the link is about, or none of these
     */
    public function ownEntryIn(OnlineAccessContext $access, string $roundId): null|CompetitionParticipantRound
    {
        if ($roundId === '' || strtolower($roundId) === $access->round?->id->toString() || $this->entryIdIn($access, $roundId) === null) {
            return null;
        }

        $row = $this->competitionParticipantRoundRepository->findOfParticipantInRound($access->participant->id->toString(), $roundId);

        return $row !== null && RoundClock::fromRound($row->round, $this->clock->now())->hasEnded() ? $row : null;
    }

    /**
     * A video of theirs is there - or is to come: the render waits for the last pictures (venue.md §5), so right after the
     * round there is nothing but their wish. A team's is its captain's, on the captain's link only
     */
    private function hasTimelapse(OnlineAccessContext $access, string $rowId, int $endedAtMs, int $nowMs): bool
    {
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return false;
        }

        return ($access->participant->wantsOnlineTimelapse() && $nowMs - $endedAtMs < self::TIMELAPSE_COMES_WITHIN_MS)
            || $this->getOnlineTimelapseVideos->ofEntry($rowId) !== null;
    }

    /**
     * Their own row of the live results, as everybody reads it
     *
     * @return null|array{state: string, place: null|int, seconds: null|int, pieces: null|int}
     */
    private function resultOf(string $roundId, string $participantId): null|array
    {
        $row = array_find(
            $this->onlineBoard->of($roundId)['rows'] ?? [],
            static fn (array $row): bool => in_array($participantId, array_map(strtolower(...), $row['ids']), true),
        );

        return $row === null ? null : ['state' => $row['state'], 'place' => $row['place'], 'seconds' => $row['seconds'], 'pieces' => $row['pieces']];
    }
}
