<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\MessageHandler\RecordRoundResultsHandler;
use SpeedPuzzling\Web\Query\GetAdminCompetitions;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\AdminCompetitionRound;
use SpeedPuzzling\Web\Results\RecordedRoundResults;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\InternalApi\RoundResultsJson;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Value\RoundEntryPuzzle;
use SpeedPuzzling\Web\Value\RoundEntryLineUp;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A round's official results (internal-api.md "Round results") - the live entry / results desk's write path:
 * GET = RoundResultsJson; PUT `{"results": [...]}` (RoundResultsInput) = ONE RecordRoundResults set, as an organiser
 * (not results-only), credited to INTERNAL_API_REVIEWER_PLAYER_ID (400 when it is not configured).
 *
 * Each item becomes the changes the organiser's device sends for that entry: `result` (finished = `seconds`, unfinished =
 * pieces placed = the puzzle's pieces − `missingPieces`, or `piecesPlaced` as given - the score takes the round's time
 * limit; `absent` = did not start; `clear` = no result), on a `pick` round also `puzzles` (K = 1 only: the chosen
 * `puzzleId`, `atSeconds` = the time like the live entry's last split), and `missing_pieces` for a finished time with
 * pieces missing from the box, and `line_up` when the item says who played a pair's/team's result (`lineUp`, left out =
 * kept; a solo entry refuses it, `line_up_not_team`). `from` = what the entry holds now, a fresh change id per request; values the entry holds
 * already are not sent, so the same body again changes nothing.
 *
 * All or nothing: every item is checked against the round first (422 `results_refused` + `problems` [{index, code}]),
 * then the set is dispatched as a dry run - any refusal of the write path is 422 with its reason, a conflict 409 - and
 * only then for real. A change made by somebody else between the dry run and the write is 409 `changed_meanwhile` with
 * the outcomes (then the rest of the set may have gone through - GET and send again).
 */
final class RoundResultsController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly GetAdminCompetitions $getAdminCompetitions,
        private readonly GetRoundResultEntries $getRoundResultEntries,
        private readonly RoundResultsJson $roundResultsJson,
        private readonly MessageBusInterface $messageBus,
        private readonly OfficialResultsLiveUpdates $liveUpdates,
        private readonly AfterResponse $afterResponse,
        #[Autowire(env: 'INTERNAL_API_REVIEWER_PLAYER_ID')]
        private readonly string $reviewerPlayerId,
    ) {
    }

    #[Route(
        path: '/internal-api/rounds/{roundId}/results',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'PUT'],
    )]
    public function __invoke(string $roundId, Request $request): JsonResponse
    {
        $round = $this->roundRepository->get($roundId);
        $roundId = $round->id->toString();

        if ($request->isMethod('GET')) {
            return new JsonResponse($this->roundResultsJson->of($roundId));
        }

        if ($this->reviewerPlayerId === '') {
            throw new BadRequestHttpException('INTERNAL_API_REVIEWER_PLAYER_ID is not configured - no player to act as.');
        }

        $items = RoundResultsInput::parse(InternalApiJsonBody::parse($request));
        $admin = $this->getAdminCompetitions->round($roundId);
        $entries = $this->getRoundResultEntries->forRound($roundId);
        [$changes, $itemOfChange, $problems] = $this->changes($items, $admin, $entries);

        if ($problems !== []) {
            return new JsonResponse(['error' => 'results_refused', 'problems' => $problems], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $competitionId = $round->competition->id->toString();
        $changed = [];

        if ($changes !== []) {
            $problems = self::problems($this->record($competitionId, $roundId, $changes, dryRun: true), $itemOfChange);

            if ($problems !== []) {
                $refused = array_any($problems, static fn (array $problem): bool => $problem['code'] !== 'changed_meanwhile');

                return new JsonResponse(
                    ['error' => $refused ? 'results_refused' : 'changed_meanwhile', 'problems' => $problems],
                    $refused ? JsonResponse::HTTP_UNPROCESSABLE_ENTITY : JsonResponse::HTTP_CONFLICT,
                );
            }

            $recorded = $this->record($competitionId, $roundId, $changes, dryRun: false);
            $changed = $recorded->changedEntryRefs;

            // Committed by now - the organisers' open devices learn about it, as after the page's own change sets
            $changedProposalIds = $recorded->changedProposalIds;
            $this->afterResponse->defer(function () use ($roundId, $changed, $changedProposalIds): void {
                $this->liveUpdates->entriesChanged($roundId, $changed);
                // A time proposal the set decided (competition toolkit P1) - only when the competition has them
                $this->liveUpdates->proposalsChanged($roundId, $changedProposalIds);
            });

            $problems = self::problems($recorded, $itemOfChange);

            if ($problems !== []) {
                return new JsonResponse([
                    'error' => 'changed_meanwhile',
                    'message' => 'Somebody changed results of this round while these were written - the rest may have gone through. Read the results again and send what is still different.',
                    'changed' => $changed,
                    'problems' => $problems,
                ], JsonResponse::HTTP_CONFLICT);
            }
        }

        return new JsonResponse([
            'changed' => $changed,
            'round' => $this->roundResultsJson->of($roundId),
        ]);
    }

    /**
     * @param list<RoundResultChange> $changes
     */
    private function record(string $competitionId, string $roundId, array $changes, bool $dryRun): RecordedRoundResults
    {
        $envelope = $this->messageBus->dispatch(new RecordRoundResults(
            competitionId: $competitionId,
            roundId: $roundId,
            actingPlayerId: $this->reviewerPlayerId,
            changes: $changes,
            dryRun: $dryRun,
            resultsOnly: false,
        ));

        $recorded = $envelope->last(HandledStamp::class)?->getResult();
        assert($recorded instanceof RecordedRoundResults);

        return $recorded;
    }

    /**
     * The changes the write path did not take: refused (its reason) or `changed_meanwhile` (the entry holds something
     * else than what was read).
     *
     * @param array<int, int> $itemOfChange change index => item index of the body
     * @return list<array{index: null|int, entry: null|string, code: string}>
     */
    private static function problems(RecordedRoundResults $recorded, array $itemOfChange): array
    {
        $problems = [];

        foreach ($recorded->outcomes as $index => $outcome) {
            if ($outcome->status === RoundResultChangeStatus::Applied || $outcome->status === RoundResultChangeStatus::Unchanged) {
                continue;
            }

            $problems[] = [
                'index' => $itemOfChange[$index] ?? null,
                'entry' => $outcome->entryRef,
                'code' => $outcome->status === RoundResultChangeStatus::Conflict ? 'changed_meanwhile' : ($outcome->reason ?? 'invalid_change'),
            ];
        }

        return $problems;
    }

    /**
     * @param list<array{index: int, participantId: null|string, entry: null|RoundEntryRef, puzzleId: null|string, kind: 'finished'|'unfinished'|'absent'|'clear', seconds: null|int, missingPieces: null|int, piecesPlaced: null|int, lineUpSent: bool, lineUp: null|RoundEntryLineUp}> $items
     * @param list<RoundResultEntry> $entries
     * @return array{list<RoundResultChange>, array<int, int>, list<array{index: int, code: string, message: string}>}
     */
    private function changes(array $items, AdminCompetitionRound $round, array $entries): array
    {
        $byRef = [];
        $byParticipant = [];

        foreach ($entries as $entry) {
            $byRef[$entry->ref->toString()] = $entry;

            foreach ($entry->participantIds() as $participantId) {
                $byParticipant[strtolower($participantId)] = $entry;
            }
        }

        $puzzleByRoundPuzzle = RoundResultsJson::puzzleByRoundPuzzle($round);
        $roundPuzzleByPuzzle = array_flip($puzzleByRoundPuzzle);
        $piecesByPuzzle = [];

        foreach ($round->puzzles as $puzzle) {
            $piecesByPuzzle[strtolower($puzzle->puzzle->puzzleId)] = $puzzle->puzzle->piecesCount;
        }

        $pick = $round->puzzleFormat === RoundPuzzleFormat::Pick->value;
        $single = count($piecesByPuzzle) === 1 ? (string) array_key_first($piecesByPuzzle) : null;

        $changes = [];
        $itemOfChange = [];
        $problems = [];
        $seen = [];

        foreach ($items as $item) {
            $problem = static function (string $code, string $message) use (&$problems, $item): void {
                $problems[] = ['index' => $item['index'], 'code' => $code, 'message' => $message];
            };

            $entry = $item['entry'] !== null ? ($byRef[$item['entry']->toString()] ?? null) : ($byParticipant[(string) $item['participantId']] ?? null);

            if ($entry === null) {
                $problem('not_in_round', 'No entry of this round has this participant (or entry) - put them into the round first (participants sheet / import); the GET lists the entries.');

                continue;
            }

            $ref = $entry->ref->toString();

            if (isset($seen[$ref])) {
                $problem('entry_listed_twice', sprintf('The entry %s is already set by result %d (a pair/team is one entry - send one of its members).', $ref, $seen[$ref]));

                continue;
            }

            $seen[$ref] = $item['index'];
            $played = $item['kind'] === 'finished' || $item['kind'] === 'unfinished';

            if ($item['lineUpSent'] && $entry->kind !== RoundResultEntry::KIND_TEAM) {
                $problem('line_up_not_team', 'Who played ("lineUp") is said of a pair/team result only.');

                continue;
            }
            $puzzleId = null;

            if ($played && $pick) {
                if ($round->puzzlesToSolve !== 1) {
                    $problem('several_puzzles_to_solve', 'This round has every entry solve several of its puzzles - the API records a pick-one round only (PATCH the round to puzzlesToSolve 1, or use the results desk).');

                    continue;
                }

                if ($item['puzzleId'] === null) {
                    $problem('puzzle_required', 'This round lets every entry pick one of its puzzles - send "puzzleId".');

                    continue;
                }
            }

            if ($played && $item['puzzleId'] !== null) {
                if (!isset($roundPuzzleByPuzzle[$item['puzzleId']])) {
                    $problem('unknown_puzzle', 'The puzzle is not one of the round\'s puzzles.');

                    continue;
                }

                if (!$pick && $item['puzzleId'] !== $single) {
                    $problem('puzzle_choice_not_used', 'The round solves all its puzzles (format "total") - a puzzle per entry is recorded only on a pick-one round (PATCH the round to puzzleFormat "pick", puzzlesToSolve 1).');

                    continue;
                }

                $puzzleId = $item['puzzleId'];
            }

            $puzzleId ??= $played ? $single : null;
            $pieces = $puzzleId !== null ? ($piecesByPuzzle[$puzzleId] ?? null) : null;
            $missingPieces = null;
            $puzzles = null;

            if ($item['kind'] === 'finished') {
                assert($item['seconds'] !== null);
                $result = RoundEntryResult::finished($item['seconds']);
                $missingPieces = $item['missingPieces'];

                if ($missingPieces !== null && ($missingPieces < 1 || $missingPieces > min(($pieces ?? PHP_INT_MAX) - 1, RecordRoundResultsHandler::MAX_MISSING_PIECES))) {
                    $problem('invalid_missing_pieces', 'Pieces missing from a finished puzzle are 1 up to its pieces − 1.');

                    continue;
                }

                if ($pick && $puzzleId !== null) {
                    $puzzles = RoundEntryPuzzles::of([new RoundEntryPuzzle($roundPuzzleByPuzzle[$puzzleId], true, $item['seconds'])]);
                }
            } elseif ($item['kind'] === 'unfinished') {
                if ($item['missingPieces'] !== null) {
                    if ($pieces === null) {
                        $problem('pieces_unknown', 'The round has several puzzles and no single one to count from - send "piecesPlaced" instead of "missingPieces".');

                        continue;
                    }

                    if ($item['missingPieces'] < 1 || $item['missingPieces'] >= $pieces) {
                        $problem('invalid_missing_pieces', sprintf('An unfinished puzzle misses 1..%d pieces.', $pieces - 1));

                        continue;
                    }

                    $piecesPlaced = $pieces - $item['missingPieces'];
                } else {
                    $piecesPlaced = (int) $item['piecesPlaced'];

                    if ($piecesPlaced < 1 || ($pieces !== null && $piecesPlaced >= $pieces)) {
                        $problem('invalid_pieces_placed', sprintf('An unfinished puzzle has 1..%s pieces placed.', $pieces !== null ? (string) ($pieces - 1) : 'its pieces − 1'));

                        continue;
                    }
                }

                $result = RoundEntryResult::unfinished($piecesPlaced);

                if ($pick && $puzzleId !== null) {
                    $puzzles = RoundEntryPuzzles::of([new RoundEntryPuzzle($roundPuzzleByPuzzle[$puzzleId], false, null, $piecesPlaced)]);
                }
            } else {
                $result = $item['kind'] === 'absent' ? RoundEntryResult::didNotStart() : RoundEntryResult::none();
            }

            // The changes of the entry, in the order the device sends them: the result first (a `missing_pieces` change
            // needs the entry finished at its point of the set), then the pick record, then the pieces missing
            $entryRef = $entry->ref;

            if ($entry->result->equals($result) === false) {
                $changes[] = RoundResultChange::forEntry(Uuid::uuid7()->toString(), $entryRef, RoundResultField::Result, $entry->result, $result);
                $itemOfChange[count($changes) - 1] = $item['index'];
            }

            if ($pick && RoundEntryPuzzles::same($entry->puzzles, $puzzles) === false) {
                $changes[] = RoundResultChange::forEntry(Uuid::uuid7()->toString(), $entryRef, RoundResultField::Puzzles, $entry->puzzles, $puzzles);
                $itemOfChange[count($changes) - 1] = $item['index'];
            }

            // A result that is not finished drops the count by itself (HasOfficialResult::recordResult())
            $currentMissing = $entry->result->isFinished() ? $entry->missingPieces : null;

            if ($item['kind'] === 'finished' && $currentMissing !== $missingPieces) {
                $changes[] = RoundResultChange::forEntry(Uuid::uuid7()->toString(), $entryRef, RoundResultField::MissingPieces, $currentMissing, $missingPieces);
                $itemOfChange[count($changes) - 1] = $item['index'];
            }

            // Who played - after the result it goes with (a cleared or did-not-start result drops it by itself)
            if ($item['lineUpSent'] && $entry->lineUp !== $item['lineUp']) {
                $changes[] = RoundResultChange::forEntry(Uuid::uuid7()->toString(), $entryRef, RoundResultField::LineUp, $entry->lineUp, $item['lineUp']);
                $itemOfChange[count($changes) - 1] = $item['index'];
            }
        }

        return [$changes, $itemOfChange, $problems];
    }
}
