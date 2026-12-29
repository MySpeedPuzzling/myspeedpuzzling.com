<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineTable;
use SpeedPuzzling\Web\Entity\OnlineTableSeat;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The tables of a lounge as they are now (docs/features/online-competitions/venue-parts.md §4 "Tables", "As built: F3") -
 * **the one rule of reading** for the venue answer, the video keys and every table write. The rows are only tidied after
 * it (TidyOnlineTables): what this says counts, whatever a row still holds.
 *
 * A **seat counts** while its person may be in the lounge now: not solving (LoungeAccess::stillSolvingAmong() - the 60 s
 * before a start included), not taken since before a round of theirs began (LoungeAccess::takenBeforeTheirRound(), the
 * microphones' rule: after the Done only their own tap seats them again), and their page is there (no beat for
 * LiveVideoVoices::GONE_AFTER_MS = gone). A knock counts for KNOCK_MS. A ban deletes the seats when it is written.
 *
 * A table **is open** until the earliest of: closed by a write, EMPTY_CLOSES_AFTER_MS after the last person left
 * (`emptySince`; nobody counting and no `emptySince` yet = from now: the tidy writes it), CALL_BACK_MS after a host's
 * "Call tables back", ROUND_CALLS_BACK_MS before the planned or scheduled start of a round of the event that has not started
 * (a round overdue for more than OVERDUE_ROUND_MS no longer counts - nobody waits for a start that is not coming), and the
 * lounge's own close. A countdown of CALL_BACK_MS stands on its pages before each but the empty one.
 *
 * Two statements per read (tables, seats), one when the lounge has none; presence is one Redis read.
 */
final readonly class LoungeTables
{
    public const int MAX_TABLES = 25;
    public const int MAX_SEATS = 8;
    public const int KNOCK_MS = 60_000;
    public const int EMPTY_CLOSES_AFTER_MS = 120_000;
    public const int CALL_BACK_MS = 30_000;
    public const int ROUND_CALLS_BACK_MS = 5 * 60_000;
    public const int OVERDUE_ROUND_MS = 15 * 60_000;
    // A table its opener left this soon after opening it, with nobody else there, closes at once (opening and leaving
    // over and over makes no tables nobody sits at)
    public const int OPENER_LEFT_CLOSES_WITHIN_MS = 60_000;

    /**
     * How many tables count toward MAX_TABLES: only those somebody counts at (sitting) - an empty table waiting its
     * 2 minutes does not hold one of the 25 (one person opening and leaving cannot take them all)
     *
     * @param list<array{seats: list<mixed>, ...}> $tables open tables (of()) or the venue's refs
     */
    public static function countingTowardsTheCap(array $tables): int
    {
        return count(array_filter($tables, static fn (array $table): bool => $table['seats'] !== []));
    }

    /**
     * Does the table close at once as its opener leaves? Within 60 s of opening it and nobody else sits or knocks there
     *
     * @param list<OnlineTableSeat> $othersSeatsAndKnocks
     */
    public static function closesAsItsOpenerLeaves(OnlineTable $table, CompetitionParticipant $leaving, array $othersSeatsAndKnocks, DateTimeImmutable $now): bool
    {
        return $table->openedBy !== null
            && $table->openedBy->id->equals($leaving->id)
            && $othersSeatsAndKnocks === []
            && RoundClock::milliseconds($now) - RoundClock::milliseconds($table->openedAt) < self::OPENER_LEFT_CLOSES_WITHIN_MS;
    }

    public function __construct(
        private OnlineTableRepository $onlineTableRepository,
        private LoungeAccess $loungeAccess,
        private LiveVideoVoices $liveVideoVoices,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The open tables, by number, each with the seats that count, the knocks that count, the hosts visiting, when it closes
     * and from when its countdown stands - and what of its rows no longer counts (`stale`: for the tidy)
     *
     * @return list<array{table: OnlineTable, seats: list<OnlineTableSeat>, knocks: list<OnlineTableSeat>, visits: list<OnlineTableSeat>, stale: list<OnlineTableSeat>, closesAtMs: int, countdownFromMs: null|int}>
     */
    public function of(LoungeDay $day): array
    {
        return $this->worked($day, $this->onlineTableRepository->notClosedOf($day->scope))['open'];
    }

    /**
     * Does this person's seat at this table count now (sitting, not a knock)? - what a table's video key asks
     *
     * @phpstan-impure read again after a key is made
     */
    public function sitsAt(LoungeDay $day, string $tableId, string $participantId): bool
    {
        return $this->seatedSince($day, $tableId, $participantId) !== null;
    }

    /**
     * Since when this person sits at this table (a seat that counts now; let in or taken anew = from then) - the table's
     * chat shows them only what was written since, like walking up to a table in a room. Null: not sitting there.
     *
     * @phpstan-impure
     */
    public function seatedSince(LoungeDay $day, string $tableId, string $participantId): null|DateTimeImmutable
    {
        foreach ($this->of($day) as $open) {
            if ($open['table']->id->toString() !== strtolower($tableId)) {
                continue;
            }

            foreach ($open['seats'] as $seat) {
                if ($seat->participant !== null && $seat->participant->id->toString() === strtolower($participantId)) {
                    return $seat->since;
                }
            }
        }

        return null;
    }

    /**
     * The open table this person sits at now (a seat that counts), or null - the same read as of()
     *
     * @phpstan-impure
     */
    public function tableOf(LoungeDay $day, string $participantId): null|string
    {
        foreach ($this->of($day) as $open) {
            foreach ($open['seats'] as $seat) {
                if ($seat->participant !== null && $seat->participant->id->toString() === strtolower($participantId)) {
                    return $open['table']->id->toString();
                }
            }
        }

        return null;
    }

    /**
     * Does this host visit this open table now? - what a host's key of a table asks
     *
     * @phpstan-impure read again after a key is made
     */
    public function isVisitedBy(LoungeDay $day, string $tableId, string $playerId): bool
    {
        foreach ($this->of($day) as $open) {
            if ($open['table']->id->toString() !== strtolower($tableId)) {
                continue;
            }

            foreach ($open['visits'] as $seat) {
                if ($seat->host !== null && $seat->host->id->toString() === strtolower($playerId)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The same, with the tables that are due to be closed (the tidy closes them)
     *
     * @param list<OnlineTable> $tables
     * @return array{open: list<array{table: OnlineTable, seats: list<OnlineTableSeat>, knocks: list<OnlineTableSeat>, visits: list<OnlineTableSeat>, stale: list<OnlineTableSeat>, closesAtMs: int, countdownFromMs: null|int}>, due: list<OnlineTable>}
     */
    public function worked(LoungeDay $day, array $tables): array
    {
        if ($tables === []) {
            return ['open' => [], 'due' => []];
        }

        $now = $this->clock->now();
        $nowMs = RoundClock::milliseconds($now);
        $seatsOf = [];

        foreach ($this->onlineTableRepository->seatsOf(array_map(static fn (OnlineTable $table): string => $table->id->toString(), $tables)) as $seat) {
            $seatsOf[$seat->table->id->toString()][] = $seat;
        }

        $people = [];
        $holders = [];
        $presence = [];

        foreach ($seatsOf as $seats) {
            foreach ($seats as $seat) {
                if ($seat->participant === null) {
                    continue;
                }

                $id = strtolower($seat->participant->id->toString());
                $key = $seat->id->toString();
                $people[$id] = $id;
                $holders[$key] = ['participant' => $id, 'since' => $seat->since];
                $presence[$key] = ['competition' => $day->competitionId, 'participant' => $id, 'device' => null, 'since' => $seat->since];
            }
        }

        $solving = $this->loungeAccess->stillSolvingAmong($day, array_values($people));
        $notFinished = $this->loungeAccess->notFinishedAmong($day, array_values($people));
        $before = $this->loungeAccess->takenBeforeTheirRound($day, $holders);
        $gone = $this->liveVideoVoices->pagesAreGone($presence, $nowMs);
        $roundCallsBackAtMs = $this->roundCallsBackAtMs($day);
        $loungeClosesAtMs = $day->isOpenAt($now) ? RoundClock::milliseconds($day->closesAt()) : $nowMs;
        $open = [];
        $due = [];

        foreach ($tables as $table) {
            $kept = ['seats' => [], 'knocks' => [], 'visits' => [], 'stale' => []];

            foreach ($seatsOf[$table->id->toString()] ?? [] as $seat) {
                if ($seat->isVisiting()) {
                    $kept['visits'][] = $seat;

                    continue;
                }

                $key = $seat->id->toString();
                $counts = $seat->participant !== null
                    && !isset($solving[strtolower($seat->participant->id->toString())])
                    && !isset($notFinished[strtolower($seat->participant->id->toString())])
                    && !isset($before[$key])
                    && ($gone[$key] ?? false) === false
                    && (!$seat->isKnocking() || $nowMs - RoundClock::milliseconds($seat->since) < self::KNOCK_MS);

                $kept[$counts ? ($seat->isKnocking() ? 'knocks' : 'seats') : 'stale'][] = $seat;
            }

            [$closesAtMs, $countdownFromMs] = $this->closingOf($table, $kept['seats'] === [], $nowMs, $roundCallsBackAtMs, $loungeClosesAtMs);

            if ($closesAtMs <= $nowMs) {
                $due[] = $table;

                continue;
            }

            $open[] = ['table' => $table, ...$kept, 'closesAtMs' => $closesAtMs, 'countdownFromMs' => $countdownFromMs];
        }

        return ['open' => $open, 'due' => $due];
    }

    /**
     * When the tables are called back before a round (epoch ms): ROUND_CALLS_BACK_MS before the earliest start of a round of
     * the event that has not started - its scheduled start, else its planned one; null without one ahead
     */
    public function roundCallsBackAtMs(LoungeDay $day): null|int
    {
        $now = $this->clock->now();
        $nowMs = RoundClock::milliseconds($now);
        $starts = [];

        foreach ($day->eventRounds === [] ? $day->rounds : $day->eventRounds as $round) {
            $clock = RoundClock::fromRound($round, $now);
            $startMs = match ($clock->status) {
                RoundClock::SCHEDULED => $clock->startedAtMs,
                RoundClock::WAITING => RoundClock::milliseconds($round->startsAt),
                default => null,
            };

            if ($startMs !== null && $startMs > $nowMs - self::OVERDUE_ROUND_MS) {
                $starts[] = $startMs;
            }
        }

        return $starts === [] ? null : min($starts) - self::ROUND_CALLS_BACK_MS;
    }

    /**
     * Whether a new table may open now: not while the tables are called back for a round (or within a minute of it - a table
     * that closes right away helps nobody)
     */
    public function mayOpenNow(LoungeDay $day): bool
    {
        $callsBackAtMs = $this->roundCallsBackAtMs($day);

        return $callsBackAtMs === null || $callsBackAtMs - RoundClock::milliseconds($this->clock->now()) > 60_000;
    }

    /**
     * The next moment (epoch ms) a page's tables change by the clock alone: a countdown begins, a table closes, a knock runs
     * out - the venue answer's `changesAtMs` takes it in
     *
     * @param list<array{table: OnlineTable, seats: list<OnlineTableSeat>, knocks: list<OnlineTableSeat>, visits: list<OnlineTableSeat>, stale: list<OnlineTableSeat>, closesAtMs: int, countdownFromMs: null|int}> $open
     */
    public function nextChangeAtMs(array $open): null|int
    {
        $nowMs = RoundClock::milliseconds($this->clock->now());
        $moments = [];

        foreach ($open as $table) {
            $moments[] = $table['closesAtMs'];

            if ($table['countdownFromMs'] !== null) {
                $moments[] = $table['countdownFromMs'];
            }

            foreach ($table['knocks'] as $knock) {
                $moments[] = RoundClock::milliseconds($knock->since) + self::KNOCK_MS;
            }
        }

        $ahead = array_filter($moments, static fn (int $moment): bool => $moment > $nowMs);

        return $ahead === [] ? null : min($ahead);
    }

    /**
     * @return array{int, null|int} when it closes, and from when its countdown stands (null: none - nobody sits there)
     */
    private function closingOf(OnlineTable $table, bool $empty, int $nowMs, null|int $roundCallsBackAtMs, int $loungeClosesAtMs): array
    {
        $closing = [[$loungeClosesAtMs, $loungeClosesAtMs - self::CALL_BACK_MS]];

        if ($table->calledBackAt !== null) {
            $calledBackAtMs = RoundClock::milliseconds($table->calledBackAt);
            $closing[] = [$calledBackAtMs + self::CALL_BACK_MS, $calledBackAtMs];
        }

        if ($roundCallsBackAtMs !== null) {
            $closing[] = [$roundCallsBackAtMs, $roundCallsBackAtMs - self::CALL_BACK_MS];
        }

        if ($empty) {
            $emptySinceMs = $table->emptySince === null ? $nowMs : RoundClock::milliseconds($table->emptySince);
            $closing[] = [$emptySinceMs + self::EMPTY_CLOSES_AFTER_MS, null];
        }

        usort($closing, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $closing[0];
    }
}
