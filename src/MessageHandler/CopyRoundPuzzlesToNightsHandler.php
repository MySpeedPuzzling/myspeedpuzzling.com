<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\PuzzleCopyRefused;
use SpeedPuzzling\Web\Message\ArrangeRoundPuzzles;
use SpeedPuzzling\Web\Message\CopyRoundPuzzlesToNights;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\SetCompetitionRoundPuzzles;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueHomeAccess;
use SpeedPuzzling\Web\Services\Leagues\PuzzleCopyNights;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Value\NightForPuzzles;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundPuzzleSet;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every night is checked before the first one changes. The nested messages run in this handler's transaction, so what
 * they refuse themselves (a puzzle another night keeps secret) takes back every night too.
 */
#[AsMessageHandler]
readonly final class CopyRoundPuzzlesToNightsHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private CompetitionRoundRepository $competitionRoundRepository,
        private PuzzleCopyNights $puzzleCopyNights,
        private LeagueHomeAccess $leagueHomeAccess,
        private SecretPuzzleHides $secretPuzzleHides,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionRoundNotFound also a round of another event than the caller authorised
     * @throws LeagueAccessDenied
     * @throws PuzzleCopyRefused
     */
    public function __invoke(CopyRoundPuzzlesToNights $message): void
    {
        $roundIds = array_map(static fn (NightForPuzzles $night): string => strtolower($night->roundId), $message->nights);

        // Every round and puzzle at once, before anything is read (the nested handlers take them again). A stopwatch
        // starting on one of the nights waits here, or is seen below
        $this->secretPuzzleHides->lockRoundsForChange(
            [$message->roundId, ...$roundIds],
            RoundPuzzleSet::ofRound($this->competitionRoundRepository->get($message->roundId))->puzzleIds,
        );

        $round = $this->competitionRoundRepository->get($message->roundId);

        if ($round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new CompetitionRoundNotFound();
        }

        $this->leagueHomeAccess->assertCanEditCompetition($message->actingPlayerId, $message->competitionId);

        $source = RoundPuzzleSet::ofRound($round);

        if ($source->signature() !== $message->seen) {
            throw new PuzzleCopyRefused(PuzzleCopyRefused::CHANGED);
        }

        $this->refuseSecrets($round, [], PuzzleCopyRefused::SECRET_HERE);
        $mayTake = $this->puzzleCopyNights->of($round, $message->actingPlayerId);

        foreach ($message->nights as $wanted) {
            $night = $mayTake[strtolower($wanted->roundId)] ?? null;

            // The round's own event is the one that was locked
            if ($night === null || $night->competitionId !== strtolower($wanted->competitionId) || $night->puzzles->signature() !== $wanted->seen) {
                throw new PuzzleCopyRefused(PuzzleCopyRefused::CHANGED);
            }

            $this->refuseSecrets($this->competitionRoundRepository->get($night->roundId), $source->puzzleIds, PuzzleCopyRefused::SECRET_THERE);
        }

        // Plain values from here on: every nested handler clears the entity manager
        foreach (array_unique($roundIds) as $roundId) {
            $this->copy($source, $mayTake[$roundId]->puzzles, $roundId, $mayTake[$roundId]->competitionId);
        }
    }

    private function copy(RoundPuzzleSet $source, RoundPuzzleSet $night, string $roundId, string $competitionId): void
    {
        $solvedAnotherWay = $night->format !== $source->format || $night->toSolve !== $source->toSolve;

        // A night picking 4 of its 6 puzzles cannot get 3, and one with 3 cannot be told to pick 4: its own choice goes
        // first, the new one comes once the puzzles are there
        if ($solvedAnotherWay && $night->format === RoundPuzzleFormat::Pick) {
            $this->changeFormat($roundId, $competitionId, RoundPuzzleFormat::Total, null);
        }

        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles($roundId, $source->puzzleIds, refuseToReveal: true));

        if ($solvedAnotherWay && $source->format === RoundPuzzleFormat::Pick) {
            $this->changeFormat($roundId, $competitionId, $source->format, $source->toSolve);
        }

        // Locked again to read the rows just added (it clears the entity manager)
        $this->secretPuzzleHides->lockRoundsForChange([$roundId]);
        $rows = [];

        foreach ($this->competitionRoundRepository->get($roundId)->roundPuzzles as $row) {
            $rows[$row->puzzle->id->toString()] = $row->id->toString();
        }

        $order = array_map(static fn (string $puzzleId): string => $rows[$puzzleId], $source->puzzleIds);

        // Every label, the empty ones too: a puzzle the night had already would keep its own
        $this->messageBus->dispatch(new ArrangeRoundPuzzles($roundId, $competitionId, $order, array_combine($order, $source->labels)));
    }

    private function changeFormat(string $roundId, string $competitionId, RoundPuzzleFormat $format, null|int $toSolve): void
    {
        $round = $this->competitionRoundRepository->get($roundId);

        $this->messageBus->dispatch(new EditCompetitionRound(
            roundId: $roundId,
            competitionId: $competitionId,
            name: $round->name,
            minutesLimit: $round->minutesLimit ?? 0,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: $round->category,
            keepFields: EditCompetitionRound::FIELDS,
            puzzleFormat: $format,
            puzzlesToSolve: $toSolve,
        ));
    }

    /**
     * @param list<string> $staying puzzles that may be secret: they stay on the round as they are
     */
    private function refuseSecrets(CompetitionRound $round, array $staying, string $reason): void
    {
        $now = $this->clock->now();

        foreach ($round->roundPuzzles as $row) {
            if ($row->isHiddenAt($now) && in_array($row->puzzle->id->toString(), $staying, true) === false) {
                throw new PuzzleCopyRefused($reason, $row->puzzle->name, $round->id->toString());
            }
        }
    }
}
