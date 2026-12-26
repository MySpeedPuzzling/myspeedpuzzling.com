<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpKind;

/**
 * The viewer's line-ups as the puzzle page's estimate card and the choosers offer them (ViewerLineUps,
 * docs/features/pair-team-predictions/README.md D2, D3, D7):
 * - `lineUps` in the co-puzzler picker's order (last 30 days latest first, then how often) - none with a member blocked
 *   either way, none the viewer archived (kept out of their shortcuts like in the picker);
 * - `archived` those the viewer archived: no surface offers them, the people picked in "Choose people…" find theirs again
 *   with its history (ViewerLineUps::newLineUp());
 * - `defaultPair` / `defaultTeam` the first of each kind in that order;
 * - `defaultTab` the kind of most of the viewer's last 30 days' results - solo on a tie or without results, and solo
 *   when that kind has no line-up to show;
 * - `kinds` the kinds the viewer is in at all, the ones left out above counted too - empty when nothing is left to read
 *   it from (every line-up of theirs is left out).
 */
readonly final class ViewerLineUpChoices
{
    /**
     * @param list<LineUp> $lineUps
     * @param list<LineUpKind> $kinds
     * @param list<LineUp> $archived
     */
    public function __construct(
        public array $lineUps,
        public null|LineUp $defaultPair,
        public null|LineUp $defaultTeam,
        public string $defaultTab,
        public array $kinds = [],
        public array $archived = [],
    ) {
    }

    public static function none(): self
    {
        return new self([], null, null, LineUpKind::Solo->value);
    }

    /**
     * @return list<LineUp>
     */
    public function ofKind(LineUpKind $kind): array
    {
        return array_values(array_filter($this->lineUps, static fn (LineUp $lineUp): bool => $lineUp->kind() === $kind));
    }

    public function defaultOf(LineUpKind $kind): null|LineUp
    {
        return match ($kind) {
            LineUpKind::Pair => $this->defaultPair,
            LineUpKind::Team => $this->defaultTeam,
            LineUpKind::Solo => null,
        };
    }

    /**
     * A line-up of the viewer by its team id - the only way a team id from a request becomes a line-up (an id the
     * viewer is not in, or one with a blocked member, is simply not found)
     */
    public function byTeamId(null|string $teamId): null|LineUp
    {
        return self::find($this->lineUps, $teamId);
    }

    /**
     * An archived line-up by the team id its row in "Choose people…" carries - for what the viewer just picked, never for
     * a stored setting or a default
     */
    public function archivedByTeamId(null|string $teamId): null|LineUp
    {
        return self::find($this->archived, $teamId);
    }

    /**
     * @param list<LineUp> $lineUps
     */
    private static function find(array $lineUps, null|string $teamId): null|LineUp
    {
        if ($teamId === null || $teamId === '') {
            return null;
        }

        foreach ($lineUps as $lineUp) {
            if ($lineUp->teamId !== null && strtolower($lineUp->teamId) === strtolower($teamId)) {
                return $lineUp;
            }
        }

        return null;
    }

    public function defaultTabKind(): LineUpKind
    {
        return LineUpKind::from($this->defaultTab);
    }

    public function isEmpty(): bool
    {
        return $this->lineUps === [];
    }
}
