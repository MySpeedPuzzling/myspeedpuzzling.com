<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\LineUpEstimate;

/**
 * Why a pair/team estimate is rough, as one translatable sentence (docs/features/pair-team-predictions/README.md
 * "Why it is rough"): a line-up with a guest says so by the guest's name ("Anna is a guest, so we have no solo times
 * for them yet …") or, with several guests, by their count - the model has no solo pace of a guest and learns them from
 * the results together only (production 2026-12: 96 % of first results with a guest were rough, 2 % after 10+).
 * Where the puzzle is the reason - nobody knows how hard it is, which we learn from SOLO times only, however many results
 * the pair has together - it says that; a line-up with few results together says that. Never "this or that" (Jan
 * 2026-12-16: "too few results together or on this puzzle" under "Puzzle number 212 together!"). What is left gives no reason.
 *
 * Guests only: a registered member without a pace is not known at the render points (LineUp, the frozen row), and
 * naming one would be a fact about one member (D6). A guest's name is what the owner typed - plain text, escaped by
 * the template like any other value.
 */
readonly final class RoughEstimateNote
{
    /**
     * @param array<string, int|string> $params
     */
    private function __construct(
        public string $key,
        public array $params,
        // guest / puzzle / together / other
        public string $reason,
    ) {
    }

    /** From this many results together on, the line-up itself is well known (production: 2 % rough) */
    private const int KNOWN_LINE_UP = 10;

    /**
     * @param list<string> $guestNames the line-up's guests (blank names do not count)
     * @param string $prefix `<prefix>.puzzle` / `.together` / `.other`
     * @param string $guestKey `<guestKey>.one` (%name%) / `<guestKey>.many` (%count%, 2 and more)
     */
    public static function of(array $guestNames, LineUpEstimate $estimate, string $prefix, string $guestKey): self
    {
        if ($estimate->roughByPuzzle) {
            return new self($prefix . '.puzzle', [], 'puzzle');
        }

        $names = array_values(array_filter(array_map(trim(...), $guestNames), static fn (string $name): bool => $name !== ''));

        return match (true) {
            count($names) === 1 => new self($guestKey . '.one', ['%name%' => $names[0]], 'guest'),
            $names !== [] => new self($guestKey . '.many', ['%count%' => count($names)], 'guest'),
            $estimate->resultsTogether < self::KNOWN_LINE_UP => new self($prefix . '.together', [], 'together'),
            default => new self($prefix . '.other', [], 'other'),
        };
    }

    public function isGuest(): bool
    {
        return $this->reason === 'guest';
    }
}
