<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a pair/team estimate is rough, as one translatable sentence (docs/features/pair-team-predictions/README.md
 * "Why it is rough"): a line-up with a guest says so by the guest's name ("Anna is a guest, so we have no solo times
 * for them yet …") or, with several guests, by their count - the model has no solo pace of a guest and learns them from
 * the results together only (production 2026-12: 96 % of first results with a guest were rough, 2 % after 10+).
 * Every other rough case keeps the generic sentence (a new line-up of registered players, a puzzle without a
 * difficulty, a big team).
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
    ) {
    }

    /**
     * @param list<string> $guestNames the line-up's guests (blank names do not count)
     * @param string $genericKey the sentence of every other rough case
     * @param string $guestKey `<guestKey>.one` (%name%) / `<guestKey>.many` (%count%, 2 and more)
     */
    public static function of(array $guestNames, string $genericKey, string $guestKey): self
    {
        $names = array_values(array_filter(array_map(trim(...), $guestNames), static fn (string $name): bool => $name !== ''));

        return match (count($names)) {
            0 => new self($genericKey, []),
            1 => new self($guestKey . '.one', ['%name%' => $names[0]]),
            default => new self($guestKey . '.many', ['%count%' => count($names)]),
        };
    }

    public function isGuest(): bool
    {
        return $this->params !== [];
    }
}
