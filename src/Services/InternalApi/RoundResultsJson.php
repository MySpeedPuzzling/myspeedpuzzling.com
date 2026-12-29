<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\InternalApi;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Query\GetAdminCompetitions;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\AdminCompetitionRound;
use SpeedPuzzling\Web\Results\AdminRoundPuzzle;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Results\RoundResultEntryMember;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * A round's official results as the internal API shows them (`GET /internal-api/rounds/{roundId}/results`, also the
 * answer of the PUT and of publish/unpublish) - the organiser read the live entry and the results desk use
 * (GetRoundResultEntries: every entry of the round, people going to the event only, unpublished results too) plus the
 * round's puzzles (GetAdminCompetitions::round()).
 *
 * Per entry: `entry` (the ref the PUT also takes), `participantIds` (the person, or the pair's/team's members - any of
 * them addresses the entry in the PUT), `status` none | finished | unfinished | did_not_start, `seconds`,
 * `piecesPlaced`, `missingPieces` (finished: pieces missing from the box; unfinished: the puzzle's pieces − placed, when
 * the puzzle is known), `puzzleId` (the round's one puzzle, or the puzzle a `pick` entry chose), `result` + `puzzles` in
 * the official results wire format, `lineUp` (a pair/team: "everyone" | "one_missing" | "substitute" - who played,
 * official-results.md "Who played"; null for a person), `solvedOffline` true = recorded with a camera before the round
 * and checked by a host (online-competitions/venue-parts.md §7).
 */
final readonly class RoundResultsJson
{
    public function __construct(
        private CompetitionRoundRepository $roundRepository,
        private GetAdminCompetitions $getAdminCompetitions,
        private GetRoundResultEntries $getRoundResultEntries,
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws CompetitionRoundNotFound
     */
    public function of(string $roundId): array
    {
        $round = $this->roundRepository->get($roundId);
        $admin = $this->getAdminCompetitions->round($round->id->toString());
        $puzzleByRoundPuzzle = self::puzzleByRoundPuzzle($admin);
        $piecesByPuzzle = [];

        foreach ($admin->puzzles as $puzzle) {
            $piecesByPuzzle[$puzzle->puzzle->puzzleId] = $puzzle->puzzle->piecesCount;
        }

        $single = count($admin->puzzles) === 1 ? $admin->puzzles[0]->puzzle->puzzleId : null;

        return [
            'roundId' => $admin->roundId,
            'competitionId' => $admin->competitionId,
            'name' => $admin->name,
            'category' => $admin->category,
            'minutesLimit' => $admin->minutesLimit,
            'puzzleFormat' => $admin->puzzleFormat,
            'puzzlesToSolve' => $admin->puzzlesToSolve,
            'published' => $round->areResultsPublished(),
            'publishedAt' => $round->resultsPublishedAt?->format(DateTimeImmutable::ATOM),
            'puzzles' => array_map(static fn (AdminRoundPuzzle $puzzle): array => [
                'puzzleId' => $puzzle->puzzle->puzzleId,
                'roundPuzzleId' => $puzzle->roundPuzzleId,
                'name' => $puzzle->puzzle->name,
                'piecesCount' => $puzzle->puzzle->piecesCount,
            ], $admin->puzzles),
            'entries' => array_map(
                static fn (RoundResultEntry $entry): array => self::entry($entry, $admin->puzzleFormat, $puzzleByRoundPuzzle, $piecesByPuzzle, $single),
                $this->getRoundResultEntries->forRound($round->id->toString()),
            ),
        ];
    }

    /**
     * @return array<string, string> competition_round_puzzle id => puzzle id, lower case
     */
    public static function puzzleByRoundPuzzle(AdminCompetitionRound $round): array
    {
        $map = [];

        foreach ($round->puzzles as $puzzle) {
            $map[strtolower($puzzle->roundPuzzleId)] = strtolower($puzzle->puzzle->puzzleId);
        }

        return $map;
    }

    /**
     * The puzzle an entry solved: the chosen one of a `pick` entry with exactly one chosen, the round's only puzzle
     * otherwise (the league reader's rule for a cell's puzzle).
     *
     * @param array<string, string> $puzzleByRoundPuzzle
     */
    public static function puzzleOf(RoundResultEntry $entry, string $puzzleFormat, array $puzzleByRoundPuzzle, null|string $single): null|string
    {
        if ($puzzleFormat === RoundPuzzleFormat::Pick->value) {
            $items = $entry->puzzles !== null ? $entry->puzzles->items : [];

            return count($items) === 1 ? ($puzzleByRoundPuzzle[$items[0]->roundPuzzleId] ?? null) : null;
        }

        return $single !== null ? strtolower($single) : null;
    }

    /**
     * @param array<string, string> $puzzleByRoundPuzzle
     * @param array<string, int> $piecesByPuzzle
     * @return array<string, mixed>
     */
    private static function entry(RoundResultEntry $entry, string $puzzleFormat, array $puzzleByRoundPuzzle, array $piecesByPuzzle, null|string $single): array
    {
        $result = $entry->result;
        $puzzleId = self::puzzleOf($entry, $puzzleFormat, $puzzleByRoundPuzzle, $single);
        $pieces = null;

        foreach ($piecesByPuzzle as $id => $count) {
            if ($puzzleId !== null && strtolower($id) === $puzzleId) {
                $pieces = $count;
            }
        }

        $status = match (true) {
            $result->isFinished() => 'finished',
            $result->isUnfinished() => 'unfinished',
            $result->didNotStart => 'did_not_start',
            default => 'none',
        };

        $missingPieces = match ($status) {
            'finished' => $entry->missingPieces,
            'unfinished' => $pieces !== null && $result->piecesPlaced !== null ? $pieces - $result->piecesPlaced : null,
            default => null,
        };

        return [
            'entry' => $entry->ref->toString(),
            'kind' => $entry->kind,
            'name' => $entry->displayName(),
            'participantIds' => $entry->participantIds(),
            'members' => array_map(static fn (RoundResultEntryMember $member): array => [
                'participantId' => $member->participantId,
                'name' => $member->name,
            ], $entry->members),
            'status' => $status,
            'seconds' => $result->seconds,
            'piecesPlaced' => $result->piecesPlaced,
            'missingPieces' => $missingPieces,
            'puzzleId' => $puzzleId,
            'result' => $result->toWire(),
            'puzzles' => $entry->puzzles?->toWire(),
            'lineUp' => $entry->kind === RoundResultEntry::KIND_TEAM ? $entry->lineUp->value ?? RoundEntryLineUp::EVERYONE : null,
            'solvedOffline' => $entry->solvedOfflineAt !== null,
            'rank' => $entry->rank,
            'enteredAt' => $entry->resultEnteredAt?->format(DateTimeImmutable::ATOM),
        ];
    }
}
