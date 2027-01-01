<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\PuzzleChess;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameRefused;

/**
 * The taps of a finished game and its limits, as the phone wrote them (docs/features/puzzle-chess.md). Who played is not in it:
 * people leave, are hidden or deleted, and there is one place for that (PuzzleChessPlayer)
 */
readonly final class PuzzleChessRecord
{
    public const int VERSION = 1;
    public const int MAX_ENTRIES = 3000;
    private const int LONGEST_STRETCH_MS = 86_400_000;
    private const int SHORTEST_LIMIT_MS = 60_000;
    private const int LONGEST_LIMIT_MS = 10_800_000;
    /** What the column holds, more than 24 days for one side */
    private const int MOST_USED_MS = 2_147_483_647;

    /**
     * @param array{null|int, null|int} $limits
     * @param list<PuzzleChessEntry> $entries
     */
    private function __construct(
        public array $limits,
        public array $entries,
        public PuzzleChessStanding $standing,
    ) {
    }

    /**
     * A game of one phone that is over
     *
     * @throws PuzzleChessGameRefused
     */
    public static function ofFinishedGame(mixed $version, mixed $firstLimit, mixed $secondLimit, mixed $entries): self
    {
        if ($version !== self::VERSION) {
            throw new PuzzleChessGameRefused('version');
        }

        if (is_array($entries) === false || array_is_list($entries) === false || $entries === [] || count($entries) > self::MAX_ENTRIES) {
            throw new PuzzleChessGameRefused('entries');
        }

        $limits = [self::limit($firstLimit), self::limit($secondLimit)];
        $read = [];

        foreach ($entries as $step => $mixed) {
            $entry = PuzzleChessEntry::fromMixed($mixed, $step) ?? throw new PuzzleChessGameRefused('entry');

            if ($entry->by !== null || in_array($entry->type, [PuzzleChessEntryType::Alone, PuzzleChessEntryType::Drop], true)) {
                throw new PuzzleChessGameRefused('two_phones');
            }

            if ($entry->tookMs > self::LONGEST_STRETCH_MS) {
                throw new PuzzleChessGameRefused('stretch');
            }

            $read[] = $entry;
        }

        $standing = PuzzleChessStanding::after($limits, $read);

        if ($standing === null || $standing->isOver() === false || max($standing->used) > self::MOST_USED_MS) {
            throw new PuzzleChessGameRefused('standing');
        }

        return new self($limits, $read, $standing);
    }

    /**
     * The moment of the first entry, which is always "start"
     */
    public function startedAtMs(): int
    {
        return $this->entries[0]->atMs;
    }

    public function startedAt(): DateTimeImmutable
    {
        return self::moment($this->startedAtMs());
    }

    public function endedAt(): DateTimeImmutable
    {
        return self::moment($this->entries[count($this->entries) - 1]->atMs);
    }

    /**
     * @return array{v: int, limits: array{null|int, null|int}, entries: list<array<string, null|int|string>>}
     */
    public function toArray(): array
    {
        return [
            'v' => self::VERSION,
            'limits' => $this->limits,
            'entries' => array_map(static fn (PuzzleChessEntry $entry, int $step): array => $entry->toArray($step), $this->entries, array_keys($this->entries)),
        ];
    }

    private static function limit(mixed $limit): null|int
    {
        if ($limit !== null && (is_int($limit) === false || $limit < self::SHORTEST_LIMIT_MS || $limit > self::LONGEST_LIMIT_MS)) {
            throw new PuzzleChessGameRefused('limit');
        }

        return $limit;
    }

    private static function moment(int $milliseconds): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . intdiv($milliseconds, 1000));
    }
}
