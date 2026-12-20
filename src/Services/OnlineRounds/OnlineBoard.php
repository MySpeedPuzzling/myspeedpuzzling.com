<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetOnlineBoardRows;
use SpeedPuzzling\Web\Services\OfficialResultsRanking;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineFinishRule;
use SpeedPuzzling\Web\Value\OnlineFinishTap;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\OnlineWaitsForHost;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The live results of an online round (docs/features/online-competitions/venue-parts.md §2 "Live results: what counts")
 * - `GET /api/compete/{token}/board`, **the same answer for everybody in the round**, kept TTL_SECONDS in the shared
 * cache: 150 pages reading after a signal cost the two statements of GetOnlineBoardRows once.
 *
 * It joins the official results with the finishes not official yet, one row per entry (a pair/team: one row, its
 * members' participant ids):
 *
 * | state      | what                                                                       | place | time / pieces |
 * |------------|----------------------------------------------------------------------------|-------|---------------|
 * | official   | an official result (finished or unfinished)                                | yes   | yes           |
 * | just_now   | the finish that stands (OnlineFinishRule: undo running, or not confirmed)  | yes   | yes           |
 * | waiting    | OnlineWaitsForHost, or the round is in review mode                         | no    | yes           |
 * | unfinished | the pieces reported at time-up, not official yet - after everybody with a time | yes | pieces      |
 *
 * A finish (or the pieces) whose result a host removed (OnlineReviewAssessment::isWithoutResult()) is `no_result`: no
 * place, no time, counted neither as finished nor as still puzzling - a row for the server only (who is still solving -
 * LoungeAccess; what holds the publishing), forPages() leaves it out: the own page says it (OnlineRoundState `noResult`),
 * nobody else is told whose result was removed.
 *
 * Undone, taken back, taken out of the round, did not start: no row (the official "did not start" are named in
 * `didNotStart`, so their own page hears of it). Places are OfficialResultsRanking's over the rows
 * with a place, so nothing jumps when a time becomes official; a row the page cannot name (blocked, OnlinePeople) is
 * not drawn and the places around it keep their numbers. The time of a finish not official yet is what its
 * confirmation would write (OnlineResultConfirmation::decide(): whole seconds from the start). No puzzle, no name: only
 * participant ids (`ids`), so no name of a private or blocked player can slip into the shared answer.
 *
 * `counts` = every entry of the round, drawn or not: `total`, `ready` (before the start: "96 of 150 people are ready"),
 * `finished` (a time), `unfinished` (pieces), `puzzling` (the rest, while the round runs).
 *
 * forget() runs after every write that moves the board (OnlineBoardSignal), before the pages are told: with a
 * generation (the OnlinePeopleDirectory pattern), so an answer computed before the commit and stored after the forget is
 * not believed.
 *
 * @phpstan-type OnlineBoardRow array{ids: list<string>, state: string, place: null|int, seconds: null|int, pieces: null|int}
 * @phpstan-type OnlineBoardAnswer array{
 *     roundId: string,
 *     asOfMs: int,
 *     status: string,
 *     review: bool,
 *     counts: array{total: int, ready: int, finished: int, unfinished: int, puzzling: int},
 *     rows: list<OnlineBoardRow>,
 *     didNotStart: list<string>,
 * }
 */
final readonly class OnlineBoard
{
    public const string KEY_PREFIX = 'online_board.v2.';
    public const string GENERATION_KEY_PREFIX = 'online_board_generation.';
    public const int TTL_SECONDS = 2;
    // Outlives every answer stored before it
    public const int GENERATION_TTL_SECONDS = 60;

    public const string OFFICIAL = 'official';
    public const string JUST_NOW = 'just_now';
    public const string WAITING = 'waiting';
    public const string UNFINISHED = 'unfinished';
    // For the server only - forPages()
    public const string NO_RESULT = 'no_result';

    public function __construct(
        private CacheInterface $cache,
        private GetOnlineBoardRows $getOnlineBoardRows,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|OnlineBoardAnswer null: the round has no online timing
     */
    public function of(string $roundId): null|array
    {
        if (Uuid::isValid($roundId) === false) {
            return null;
        }

        $key = self::KEY_PREFIX . strtolower($roundId);
        $generation = $this->generation($roundId);
        $compute = function (ItemInterface $item) use ($roundId, $generation): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return ['generation' => $generation, 'board' => $this->compute($roundId)];
        };

        /** @var array{generation: null|string, board: null|OnlineBoardAnswer} $cached */
        $cached = $this->cache->get($key, $compute);

        if ($cached['generation'] !== $generation) {
            $this->cache->delete($key);
            /** @var array{generation: null|string, board: null|OnlineBoardAnswer} $cached */
            $cached = $this->cache->get($key, $compute);
        }

        return $cached['board'];
    }

    public function forget(string $roundId): void
    {
        $generationKey = self::GENERATION_KEY_PREFIX . strtolower($roundId);
        $generation = Uuid::uuid7()->toString();

        $this->cache->delete($generationKey);
        $this->cache->get($generationKey, static function (ItemInterface $item) use ($generation): string {
            $item->expiresAfter(self::GENERATION_TTL_SECONDS);

            return $generation;
        });
        $this->cache->delete(self::KEY_PREFIX . strtolower($roundId));
    }

    /**
     * The board as the database has it now, past the cache - for a decision under the participants lock
     * (PublishOnlineRoundWhenDoneHandler), never for a page
     *
     * @return null|OnlineBoardAnswer
     */
    public function fresh(string $roundId): null|array
    {
        return Uuid::isValid($roundId) ? $this->compute($roundId) : null;
    }

    /**
     * The answer as the pages get it
     *
     * @param OnlineBoardAnswer $board
     * @return OnlineBoardAnswer
     */
    public static function forPages(array $board): array
    {
        $board['rows'] = array_values(array_filter($board['rows'], static fn (array $row): bool => $row['state'] !== self::NO_RESULT));

        return $board;
    }

    /**
     * @return null|OnlineBoardAnswer
     */
    private function compute(string $roundId): null|array
    {
        $round = $this->getOnlineBoardRows->round($roundId);

        if ($round === null) {
            return null;
        }

        $now = $this->clock->now();
        $nowMs = RoundClock::milliseconds($now);
        $clock = RoundClock::fromStopwatch($round['stopwatchStatus'], $round['startedAt'], $round['stoppedAt'], $round['minutesLimit'], $now);
        $runStartedAtMs = $clock->isWaiting() ? null : $clock->startedAtMs;
        $entries = $this->getOnlineBoardRows->entries($round['roundId'], $round['teams'], $runStartedAtMs);
        $review = $round['confirmation'] === OnlineConfirmation::Review->value;
        [$fromMs, $toMs] = OnlineReviewAssessment::window($clock);

        $counts = ['total' => count($entries), 'ready' => 0, 'finished' => 0, 'unfinished' => 0];
        /** @var list<array{ids: list<string>, state: string, result: RoundEntryResult, ranked: bool}> $rows */
        $rows = [];
        $done = 0;
        $didNotStart = [];
        $withoutResult = [];

        foreach ($entries as $entry) {
            if ($entry['ready']) {
                $counts['ready']++;
            }

            $row = self::rowOf($entry, ['confirmation' => $round['confirmation'], 'cameraMode' => $round['cameraMode'], 'piecesTotal' => $round['piecesTotal'], 'resultsPublished' => $round['resultsPublished']], $clock, $fromMs, $toMs, $review, $nowMs);

            if ($row === null) {
                if ($entry['resultDidNotStart']) {
                    $done++;
                    $didNotStart = [...$didNotStart, ...$entry['participantIds']];
                }

                continue;
            }

            if ($row['state'] === self::NO_RESULT) {
                $done++;
                $withoutResult[] = ['ids' => $row['ids'], 'state' => self::NO_RESULT, 'place' => null, 'seconds' => null, 'pieces' => null];

                continue;
            }

            $rows[] = $row;

            if ($row['result']->isFinished()) {
                $counts['finished']++;
            } else {
                $counts['unfinished']++;
            }
        }

        $counts['puzzling'] = max(0, $counts['total'] - $counts['finished'] - $counts['unfinished'] - $done);
        /** @var array{total: int, ready: int, finished: int, unfinished: int, puzzling: int} $counts */

        // Places by the one ranking of official results - over the rows that get one
        $ranked = [];

        foreach ($rows as $index => $row) {
            if ($row['ranked']) {
                $ranked[$index] = $row['result'];
            }
        }

        $places = OfficialResultsRanking::rank($ranked);

        // Everybody with a time by time (waiting ones among them, without a place), then the pieces, most first
        $order = array_keys($rows);
        usort($order, static function (int $a, int $b) use ($rows): int {
            $byResult = OfficialResultsRanking::compare($rows[$a]['result'], $rows[$b]['result']);

            return $byResult !== 0 ? $byResult : ($rows[$a]['ids'][0] ?? '') <=> ($rows[$b]['ids'][0] ?? '');
        });

        return [
            'roundId' => $round['roundId'],
            'asOfMs' => $nowMs,
            'status' => $clock->status,
            'review' => $review,
            'counts' => $counts,
            'rows' => [...array_map(static fn (int $index): array => [
                'ids' => $rows[$index]['ids'],
                'state' => $rows[$index]['state'],
                'place' => $places[$index] ?? null,
                'seconds' => $rows[$index]['result']->seconds,
                'pieces' => $rows[$index]['result']->piecesPlaced,
            ], $order), ...$withoutResult],
            'didNotStart' => $didNotStart,
        ];
    }

    /**
     * @param array{entryId: string, participantIds: list<string>, resultSeconds: null|int, resultPiecesPlaced: null|int, resultDidNotStart: bool, resultEnteredByPerson: bool, resultEnteredAt: null|DateTimeImmutable, onlineEntryId: null|string, ready: bool, reviewStatus: null|string, confirmedMomentMs: null|int, autoConfirmed: bool, reportedMeasure: null|string, reportedPieces: null|int, events: list<array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, pictures: null|\SpeedPuzzling\Web\Value\OnlineFinishPictures}>} $entry
     * @param array{confirmation: string, cameraMode: string, piecesTotal: null|int, resultsPublished: bool} $round
     * @return null|array{ids: list<string>, state: string, result: RoundEntryResult, ranked: bool}
     */
    private static function rowOf(array $entry, array $round, RoundClock $clock, null|int $fromMs, null|int $toMs, bool $review, int $nowMs): null|array
    {
        $official = RoundEntryResult::fromColumns($entry['resultSeconds'], $entry['resultPiecesPlaced'], $entry['resultDidNotStart']);

        if ($official->isFinished() || $official->isUnfinished()) {
            return ['ids' => $entry['participantIds'], 'state' => self::OFFICIAL, 'result' => $official, 'ranked' => true];
        }

        if ($official->didNotStart || $entry['onlineEntryId'] === null || $fromMs === null || $clock->startedAtMs === null) {
            return null;
        }

        $confirmed = $entry['reviewStatus'] === OnlineReviewStatus::Confirmed->value;
        $taps = array_values(array_filter(
            OnlineFinishRule::tapsFromEvents($entry['events']),
            static fn (OnlineFinishTap $tap): bool => $tap->momentMs >= $fromMs && ($toMs === null || $tap->momentMs <= $toMs),
        ));
        usort($taps, static fn (OnlineFinishTap $a, OnlineFinishTap $b): int => [$a->arrivalMs, $a->momentMs, $a->eventId] <=> [$b->arrivalMs, $b->momentMs, $b->eventId]);
        $rule = OnlineFinishRule::of($taps, keepPuzzlingTakesBack: true, confirmedMomentMs: $confirmed ? $entry['confirmedMomentMs'] : null);

        if ($rule->finish !== null) {
            $result = RoundEntryResult::finished(intdiv(max(0, $rule->finish->momentMs - $clock->startedAtMs), 1000));
        } elseif ($entry['reportedPieces'] !== null && $clock->hasEnded()) {
            $pieces = OnlineReviewAssessment::piecesPlaced($entry['reportedMeasure'], $entry['reportedPieces'], $round['piecesTotal']);

            if ($pieces === null) {
                return null;
            }

            $result = RoundEntryResult::unfinished($pieces);
        } else {
            return null;
        }

        $finishedMs = $rule->finish->momentMs ?? $clock->endsAtMs ?? $nowMs;

        $afterRemoval = OnlineReviewAssessment::isFinishAfterRemoval(
            $official,
            $confirmed,
            $round['resultsPublished'],
            $entry['resultEnteredByPerson'],
            $entry['resultEnteredAt'],
            $finishedMs,
            OnlineReviewAssessment::arrivalOf($rule, $entry['events']),
        );

        if ($afterRemoval === false && OnlineReviewAssessment::isWithoutResult($official, $confirmed, $round['resultsPublished'], $entry['resultEnteredByPerson'], $entry['resultEnteredAt'], $finishedMs)) {
            return ['ids' => $entry['participantIds'], 'state' => self::NO_RESULT, 'result' => $official, 'ranked' => false];
        }

        $waits = $review || $afterRemoval || OnlineWaitsForHost::of(
            confirmsAutomatically: $round['confirmation'] === OnlineConfirmation::Automatic->value,
            decided: $confirmed,
            afterRemoval: $afterRemoval,
            cameraRound: $round['cameraMode'] === OnlineCameraMode::Required->value,
            reportedPieces: $entry['reportedPieces'],
            rule: $rule,
            events: $entry['events'],
            runStartedAtMs: $clock->startedAtMs,
            asOfMs: $nowMs,
        ) !== null;

        if ($waits) {
            return ['ids' => $entry['participantIds'], 'state' => self::WAITING, 'result' => $result, 'ranked' => false];
        }

        return [
            'ids' => $entry['participantIds'],
            'state' => $result->isFinished() ? self::JUST_NOW : self::UNFINISHED,
            'result' => $result,
            'ranked' => true,
        ];
    }

    /**
     * Null when nothing was forgotten lately - a look only, nothing is stored on a miss
     */
    private function generation(string $roundId): null|string
    {
        /** @var mixed $generation */
        $generation = $this->cache->get(
            self::GENERATION_KEY_PREFIX . strtolower($roundId),
            static function (ItemInterface $item, bool &$save): null {
                $save = false;

                return null;
            },
        );

        return is_string($generation) ? $generation : null;
    }
}
