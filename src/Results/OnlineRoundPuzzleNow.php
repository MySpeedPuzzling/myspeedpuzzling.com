<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The puzzle of an online round as a participant's page shows it right now (OnlineRoundPuzzle, docs/features/
 * online-competitions/join-link.md §3.5) - built only from what RoundPuzzlesVisibleNow shows the public, so nothing of
 * a puzzle still kept secret is in here.
 *
 * - `puzzle`: the round's one puzzle once the public sees it by name - `imageUrl` (through the images proxy) only once
 *   its picture is out too; null with several puzzles (or none) and while the name is hidden.
 * - `heldBack`: what of the round's one puzzle a reveal still keeps back - `name` (hidden entirely), `image` (named,
 *   the picture comes at the reveal) or null (nothing: all out, several puzzles, no puzzle, or a picture that waits for
 *   the results of an unboxed round - a reveal never brings that one).
 * - `revealsAtMs`: the next moment something of it comes out - null when none is known (a manual reveal, a stopwatch
 *   reveal before its start). A moment, never a puzzle: the page fetches its state then.
 * - `hiddenPieces`: while the name is held back (`heldBack` = name), the piece count of the hidden puzzle - the one
 *   thing of it a page may show ("Secret puzzle · 500 pieces", Jan 2026-12-21; RoundPuzzleSlot::$piecesWhileHidden).
 *   Null otherwise.
 */
readonly final class OnlineRoundPuzzleNow
{
    public const string HELD_NAME = 'name';
    public const string HELD_IMAGE = 'image';

    /**
     * @param null|array{name: string, brand: null|string, pieces: int, imageUrl: null|string} $puzzle
     * @param null|self::HELD_* $heldBack
     */
    public function __construct(
        public null|array $puzzle,
        public null|string $heldBack,
        public null|int $revealsAtMs,
        public null|int $hiddenPieces = null,
    ) {
    }

    public static function nothing(): self
    {
        return new self(puzzle: null, heldBack: null, revealsAtMs: null);
    }

    /**
     * The state hash a participant's page compares (the state's `round.stateHash`, the heartbeat's `stateHash`): the
     * round clock's own (RoundClock::stateHash()) while the page shows no puzzle and nothing is held back (several
     * puzzles, none). Otherwise a hash of the clock's with what a reveal still keeps back and what the page shows, so every
     * phone fetches its state when that changes (join-link.md §3.5): at a reveal, when an organiser switches "hide
     * entirely" to "picture only", and when the shown puzzle changes (swapped, added, removed, an unboxed round's picture
     * out on publishing). Only what the public sees right now goes in - never anything still held back.
     */
    public function stateHash(string $clockHash): string
    {
        if ($this->heldBack === null && $this->puzzle === null) {
            return $clockHash;
        }

        $parts = [$clockHash, 'puzzle', $this->heldBack];

        // The piece count a hidden puzzle shows - only once there is one, so the hash of a round without stays as it was
        if ($this->hiddenPieces !== null) {
            $parts[] = ['pieces', $this->hiddenPieces];
        }

        if ($this->puzzle !== null) {
            $parts[] = [$this->puzzle['name'], $this->puzzle['brand'], $this->puzzle['pieces'], $this->puzzle['imageUrl']];
        }

        return substr(sha1(json_encode($parts, JSON_THROW_ON_ERROR)), 0, 12);
    }
}
