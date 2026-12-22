<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Api;

use SpeedPuzzling\Web\Api\V1\ManagedRoundPuzzleResponse;
use SpeedPuzzling\Web\Api\V1\ManagedRoundResponse;
use SpeedPuzzling\Web\Api\V1\ManagedStopwatchResponse;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetRoundPuzzlesForManagement;
use SpeedPuzzling\Web\Query\GetRoundStopwatchState;
use SpeedPuzzling\Web\Results\CompetitionRoundForManagement;
use SpeedPuzzling\Web\Results\RoundPuzzleForManagement;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * The organisers' view of a competition's rounds for API v1 (docs/features/api/README.md "Competition management"),
 * read from the queries the website's organiser pages use: GetCompetitionRoundsForManagement (the rounds),
 * GetRoundPuzzlesForManagement (the round puzzles page, secret puzzles included - organisers see them there) and
 * GetRoundStopwatchState (the stopwatch control page). Call it only after ManagedCompetitionAccess::assertManages().
 *
 * Always read from the database (DBAL), so an answer after an action shows what was committed.
 */
readonly final class ManagedRoundsReader
{
    public function __construct(
        private GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private GetRoundPuzzlesForManagement $getRoundPuzzlesForManagement,
        private GetRoundStopwatchState $getRoundStopwatchState,
        private ApiImageUrl $imageUrl,
    ) {
    }

    /**
     * @return list<ManagedRoundResponse>
     */
    public function ofCompetition(string $competitionId): array
    {
        return array_values(array_map(
            $this->round(...),
            $this->getCompetitionRoundsForManagement->ofCompetition($competitionId),
        ));
    }

    /**
     * @throws CompetitionRoundNotFound
     */
    public function oneRound(string $competitionId, string $roundId): ManagedRoundResponse
    {
        foreach ($this->getCompetitionRoundsForManagement->ofCompetition($competitionId) as $round) {
            if ($round->id === strtolower($roundId)) {
                return $this->round($round);
            }
        }

        throw new CompetitionRoundNotFound();
    }

    /**
     * The round puzzles a stopwatch start with "Reveal the puzzles" reveals right now - secret, `stopwatch` mode and
     * still hidden (CompetitionRoundPuzzle::waitsForStopwatchStart(), the rows SecretRevealPreview::byStopwatchStart()
     * lists), sorted.
     *
     * @return list<string> round puzzle ids
     */
    public function revealsOnStopwatchStart(string $roundId): array
    {
        return self::waiting($this->getRoundPuzzlesForManagement->ofRound($roundId));
    }

    private function round(CompetitionRoundForManagement $round): ManagedRoundResponse
    {
        $puzzles = $this->getRoundPuzzlesForManagement->ofRound($round->id);
        usort($puzzles, static fn (RoundPuzzleForManagement $a, RoundPuzzleForManagement $b): int => $a->position <=> $b->position);
        $stopwatch = $this->getRoundStopwatchState->forRound($round->id);

        return new ManagedRoundResponse(
            id: $round->id,
            name: $round->name,
            startsAt: $round->startsAt->format(\DateTimeInterface::ATOM),
            minutesLimit: $round->minutesLimit,
            category: $round->category->value,
            stopwatch: new ManagedStopwatchResponse(
                status: $stopwatch->status(),
                startedAt: $stopwatch->startedAt?->format(\DateTimeInterface::ATOM),
                stoppedAt: $stopwatch->stoppedAt?->format(\DateTimeInterface::ATOM),
                minutesLimit: $stopwatch->minutesLimit,
                asOf: $stopwatch->asOf->format(\DateTimeInterface::ATOM),
            ),
            revealsOnStopwatchStart: self::waiting($puzzles),
            puzzles: array_map($this->puzzle(...), $puzzles),
            dayKnown: $round->dayKnown,
        );
    }

    /**
     * @param array<RoundPuzzleForManagement> $puzzles
     * @return list<string>
     */
    private static function waiting(array $puzzles): array
    {
        $ids = [];

        foreach ($puzzles as $puzzle) {
            if (self::waitsForStopwatchStart($puzzle)) {
                $ids[] = $puzzle->roundPuzzleId;
            }
        }

        sort($ids);

        return $ids;
    }

    private static function waitsForStopwatchStart(RoundPuzzleForManagement $puzzle): bool
    {
        // $hidden = secret and its moment none or ahead - CompetitionRoundPuzzle::isHiddenAt()
        return $puzzle->hideUntilRoundStarts && $puzzle->revealMode === RoundPuzzleReveal::Stopwatch && $puzzle->hidden;
    }

    private function puzzle(RoundPuzzleForManagement $puzzle): ManagedRoundPuzzleResponse
    {
        $status = $puzzle->status;

        return new ManagedRoundPuzzleResponse(
            roundPuzzleId: $puzzle->roundPuzzleId,
            puzzleId: $puzzle->puzzleId,
            name: $puzzle->puzzleName,
            piecesCount: $puzzle->piecesCount,
            image: $puzzle->puzzleImage,
            imageUrl: $this->imageUrl->ofPuzzle($puzzle->puzzleImage),
            manufacturerName: $puzzle->manufacturerName,
            position: $puzzle->position,
            label: $puzzle->label,
            secret: $puzzle->hideUntilRoundStarts,
            hideMode: $puzzle->hideUntilRoundStarts ? ($puzzle->hideMode->value ?? 'entirely') : null,
            revealMode: $puzzle->revealMode->value,
            revealsAt: $puzzle->revealsAt?->format(\DateTimeInterface::ATOM),
            hidden: $puzzle->hidden,
            waitsForStopwatchStart: self::waitsForStopwatchStart($puzzle),
            status: $status !== null ? $status->kind : 'not_secret',
            statusUntil: $status?->until?->format(\DateTimeInterface::ATOM),
            heldByAnotherRound: self::heldByAnotherRound($puzzle),
        );
    }

    /**
     * Where the round puzzles page asks "Reveal this puzzle on this round now? Another round keeps it hidden everywhere
     * else …" instead of the plain question (templates/manage_round_puzzles.html.twig) - the API asks for
     * confirm_held_by_another_round there.
     */
    public static function heldByAnotherRound(RoundPuzzleForManagement $puzzle): bool
    {
        return $puzzle->status !== null && $puzzle->status->heldByAnotherRound && $puzzle->status->heldLonger;
    }
}
