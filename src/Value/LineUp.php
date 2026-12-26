<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use DateTimeImmutable;

/**
 * The exact set of people a pair/team estimate is for (docs/features/pair-team-predictions/README.md, "Contract between
 * the forward path and the UI"; a team is the exact set of people - docs/features/pairs-and-teams/README.md D1). Always
 * a line-up the viewer belongs to: one they puzzled in (`teamId`), or one built in "Choose people…" from co-puzzlers
 * they may see (`teamId` null - it never solved together).
 *
 * `playerIds` are for the forward path's SQL only (sorted, the viewer included) - a template never prints them: a
 * masked member's id would re-identify them. What a page shows is `members` (already masked, never the viewer).
 *
 * `resultsTogether` is THE "N together" of the line-up everywhere it is printed (Query\ResultsTogether: completed, not
 * waiting for verification) - the estimate card, the sheet, the chooser, the add form's picker and Insights say the
 * same number; the model's own count (its experience at the last daily fit) is never printed.
 */
readonly final class LineUp
{
    /**
     * @param list<string> $playerIds sorted, the viewer included
     * @param list<LineUpMember> $members everybody but the viewer, in the team's order
     */
    public function __construct(
        public null|string $teamId,
        public array $playerIds,
        public int $guestCount,
        public int $size,
        public null|string $name,
        public array $members,
        public int $resultsTogether,
        public null|DateTimeImmutable $lastTogetherAt,
        // Kept out of the viewer's shortcuts: never offered, only found again when they pick its people themselves
        public bool $archived = false,
    ) {
    }

    /**
     * @param list<string> $playerIds the viewer included
     * @param list<LineUpMember> $members
     */
    public static function create(
        null|string $teamId,
        array $playerIds,
        int $guestCount,
        null|string $name,
        array $members,
        int $resultsTogether = 0,
        null|DateTimeImmutable $lastTogetherAt = null,
        bool $archived = false,
    ): self {
        $playerIds = array_values(array_unique(array_map(strtolower(...), $playerIds)));
        sort($playerIds);

        return new self(
            teamId: $teamId,
            playerIds: $playerIds,
            guestCount: $guestCount,
            size: count($playerIds) + $guestCount,
            name: $name,
            members: $members,
            resultsTogether: $resultsTogether,
            lastTogetherAt: $lastTogetherAt,
            archived: $archived,
        );
    }

    public function kind(): LineUpKind
    {
        return LineUpKind::ofSize($this->size);
    }

    public function isNew(): bool
    {
        return $this->teamId === null;
    }

    /**
     * The codes of a new line-up's people ("Choose people…" submits them, a link carries them) - visible players only
     *
     * @return list<string> "#CODE"
     */
    public function memberCodes(): array
    {
        $codes = [];

        foreach ($this->members as $member) {
            if ($member->code !== null) {
                $codes[] = $member->code;
            }
        }

        return $codes;
    }

    /**
     * The names of the line-up's guests (people without an account - no solo times), as the owner typed them
     *
     * @return list<string>
     */
    public function guestNames(): array
    {
        $names = [];

        foreach ($this->members as $member) {
            if ($member->guest) {
                $names[] = $member->label;
            }
        }

        return $names;
    }

    /**
     * Why a rough estimate of this line-up is rough (the card, the list sheet) - RoughEstimateNote
     */
    public function roughNote(LineUpEstimate $estimate): RoughEstimateNote
    {
        return RoughEstimateNote::of($this->guestNames(), $estimate, 'insights.line_up.rough_why', 'insights.line_up.rough_guest');
    }

    /**
     * The people as one short line: "Anna", "Anna, Tomáš", "Anna, Tomáš +2"
     */
    public function membersLabel(int $limit = 2): string
    {
        $labels = array_map(static fn (LineUpMember $member): string => $member->label, $this->members);
        $shown = array_slice($labels, 0, $limit);
        $rest = count($labels) - count($shown);

        return implode(', ', $shown) . ($rest > 0 ? ' +' . $rest : '');
    }
}
