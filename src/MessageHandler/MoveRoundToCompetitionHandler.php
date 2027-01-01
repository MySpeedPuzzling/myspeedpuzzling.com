<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\PuzzleInTwoRoundsOfCategory;
use SpeedPuzzling\Web\Exceptions\RoundMovedMeanwhile;
use SpeedPuzzling\Web\Exceptions\RoundNotMovable;
use SpeedPuzzling\Web\Message\MoveRoundToCompetition;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetCompetitionRounds;
use SpeedPuzzling\Web\Repository\CompetitionAdvancementStepRepository;
use SpeedPuzzling\Web\Repository\CompetitionStandingRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRegistrationQuestionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\CompetitionSlugGenerator;
use SpeedPuzzling\Web\Services\Restructuring\EventUrlRedirects;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\EventUrlPath;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundNotMovableReason;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/organizations/README.md "Restructuring tools", D7: the round row moves (its puzzles with their reveal
 * settings and its table layout hang on it), and so does every explicit solving time that belongs to it - their
 * competition changes, their round link stays. Series picks of the edition do not move: the series reconcile both
 * competitions get matches them again (docs/features/events-page/high-frequency-series.md P29). A time of the old competition that belongs to the round by the derived rule but was
 * not linked yet (SolvingTimeRoundResolver) moves too and gets the link, so no result of the round stays behind. Both
 * competitions' round results are reconciled after the flush (CompetitionRoundsChanged, recorded by the round). The
 * round keeps the wall-clock zone it is shown in (P22) and its slug - with `-2`, `-3`, … when the target has it. A
 * target hidden as a draft takes only a round without solving times (a draft never gets linked times).
 */
#[AsMessageHandler]
readonly final class MoveRoundToCompetitionHandler
{
    public function __construct(
        private CompetitionStandingRepository $standingRepository,
        private CompetitionAdvancementStepRepository $advancementStepRepository,
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionRepository $competitionRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionTeamRepository $competitionTeamRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private PlayerRepository $playerRepository,
        private GetCompetitionRounds $getCompetitionRounds,
        private CompetitionSlugGenerator $slugGenerator,
        private EventUrlRedirects $eventUrlRedirects,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionRoundDivisionRepository $roundDivisionRepository,
        private LiveVideoRoomRepository $liveVideoRoomRepository,
        private CompetitionRoundRegistrationRepository $roundRegistrationRepository,
        private RoundRegistrations $roundRegistrations,
        private CompetitionRegistrationQuestionRepository $registrationQuestionRepository,
    ) {
    }

    /**
     * @throws RoundMovedMeanwhile
     * @throws RoundNotMovable
     * @throws PuzzleInTwoRoundsOfCategory
     * @throws OnlineTimingInUse a round using online timing moved to an event that is not online
     */
    public function __invoke(MoveRoundToCompetition $message): void
    {
        $round = $this->competitionRoundRepository->get($message->roundId);
        $source = $round->competition;

        if ($source->id->toString() !== strtolower($message->competitionId)) {
            throw new RoundMovedMeanwhile();
        }

        $target = $this->competitionRepository->get($message->targetCompetitionId);
        // Who moves it - the caller checked the rights, the player must exist
        $this->playerRepository->get($message->actingPlayerId);

        if ($target->id->equals($source->id)) {
            throw new RoundNotMovable(RoundNotMovableReason::SameCompetition);
        }

        // Online timing works only at an online event (docs/features/online-competitions/) - a round using it moves only
        // to one (EventIsOnline)
        if (EventIsOnline::of($target) === false && $this->onlineRoundRepository->ofRound($round->id->toString()) !== null) {
            throw new OnlineTimingInUse(OnlineTimingInUse::ROUND_MOVE, [$round->name]);
        }

        if (
            $this->participantRoundRepository->findByRound($round) !== []
            || $this->competitionTeamRepository->findByRound($round) !== []
            // Somebody waits for it or paid for it (registration.md "Per round")
            || $this->roundRegistrationRepository->isAskedFor($round)
        ) {
            throw new RoundNotMovable(RoundNotMovableReason::HasEntries);
        }

        // Running, or counting down to a scheduled start - organisers are timing it (or about to)
        if (in_array($round->stopwatchStatus, [RoundStopwatchStatus::RUNNING, RoundStopwatchStatus::SCHEDULED], true)) {
            throw new RoundNotMovable(RoundNotMovableReason::StopwatchRunning);
        }

        $puzzleIds = array_values(array_map(
            static fn (CompetitionRoundPuzzle $roundPuzzle): string => $roundPuzzle->puzzle->id->toString(),
            $round->roundPuzzles->toArray(),
        ));

        // Refused when the target has one of its puzzles in a round of the category already: other rounds of a category
        // may share a puzzle, but a moved round has no entries (refused above), so its times would be re-derived there
        // by weaker evidence than they have now (shared-puzzles-and-divisions.md §2.4 row 9). Restructuring is rare.
        $conflictingRound = $this->getCompetitionRounds->roundsSharingPuzzleInCategory(
            competitionId: $target->id->toString(),
            puzzleIds: $puzzleIds,
            category: $round->category,
        )[0] ?? null;

        if ($conflictingRound !== null) {
            throw new PuzzleInTwoRoundsOfCategory($round->category->value, $conflictingRound);
        }

        $oldPath = $this->resultsPath($source, $round->slug);
        $times = $this->puzzleSolvingTimeRepository->findByCompetitionRound($round);

        // A draft never gets linked times - their listings would show its name. Entries (and with them official
        // results) are refused above for every target
        if ($times !== [] && $target->isHiddenAsDraft()) {
            throw new RoundNotMovable(RoundNotMovableReason::DraftTargetWithResults);
        }

        // Nobody waits for it or paid for it (refused above) - what is noted of people taken out of it stays with neither event
        $this->roundRegistrations->forgetRound($round);

        if ($round->registersWholeTeams && EventIsOnline::of($target)) {
            // Nobody registers a whole team at an online event - and the number of places counted teams
            $round->changeWholeTeams(false);
            $round->changeRegistrationPlaces(null, $round->registrationLeftOut);
        }

        $round->moveToCompetition($target, $this->freeSlug($round, $target));

        // The source event's standings lose it (competition toolkit A6) - a round with entries never moves (refused
        // above), so no standing loses a result
        foreach ($this->standingRepository->ofCompetition($source) as $standing) {
            $standing->pruneRound($round->id->toString());
        }

        // ... and its advancement steps (competition toolkit A8): a step left without sources or targets goes too
        foreach ($this->advancementStepRepository->ofCompetition($source) as $step) {
            if ($step->pruneRound($round->id->toString()) && $step->isEmpty()) {
                $this->advancementStepRepository->delete($step);
            }
        }

        // ... and the divisions it used are the source event's list (shared-puzzles-and-divisions.md §3.2): the moved round
        // uses none - it has no entries to carry one (refused above)
        foreach ($this->roundDivisionRepository->ofRound($round) as $roundDivision) {
            $this->roundDivisionRepository->delete($roundDivision);
        }

        // ... and the questions of its registration that were about this round: with none left they ask nobody
        foreach ($source->registrationHasOwnQuestions ? $this->registrationQuestionRepository->ofCompetition($source->id->toString()) : [] as $question) {
            $question->forgetRound($round);
        }

        // ... and its live video studio, with the guests the target event has in it
        $this->liveVideoRoomRepository->ofScope(LiveVideoScope::studio($round->id->toString())->value)?->roundMovedTo($target);

        foreach ($times as $time) {
            $time->competitionRoundMovedTo($target);

            if ($time->competitionRound === null) {
                $time->changeCompetitionRound($round);
            }
        }

        if ($oldPath !== null) {
            $this->eventUrlRedirects->remember($oldPath, $round);
        }
    }

    /**
     * The round's slug, or with `-2`, `-3`, … when another round of the target has it (round slugs are unique per
     * competition). A round without a slug gets one from its name, like a new round.
     */
    private function freeSlug(CompetitionRound $round, Competition $target): string
    {
        $base = $round->slug ?? $this->slugGenerator->normalize($round->name);
        $base = $base !== '' ? $base : 'round';
        $taken = array_flip($this->eventUrlRedirects->roundSlugs($target));

        $slug = $base;

        for ($suffix = 2; isset($taken[$slug]); $suffix++) {
            $slug = $base . '-' . $suffix;
        }

        return $slug;
    }

    /**
     * The round's results address as it is now - null when the round or its competition has no address
     */
    private function resultsPath(Competition $competition, null|string $roundSlug): null|EventUrlPath
    {
        if ($roundSlug === null || $competition->slug === null) {
            return null;
        }

        if ($competition->series === null) {
            return EventUrlPath::eventRound($competition->slug, $roundSlug);
        }

        return $competition->series->slug !== null
            ? EventUrlPath::editionRound($competition->series->slug, $competition->slug, $roundSlug)
            : null;
    }
}
