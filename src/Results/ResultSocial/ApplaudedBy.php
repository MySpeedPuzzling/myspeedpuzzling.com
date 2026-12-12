<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * The result detail's "Applauded by Anna, Petr and 3 others" (docs/features/home-feed/phase-3-reactions-share.md
 * "Applauded by"): the first rows of "who applauded" as one viewer sees them (GetResultReactions::countsFor() with names,
 * the same fragments and order as applauders()) - the viewer first as "you", then the people they follow, then newest.
 * Only players the viewer may see by name are named; players the viewer blocks are neither named nor counted (the
 * list's rule, one way); private players hidden from the viewer are counted in "others", never named. So the named
 * people + "others" = the list's rows + its "and N private puzzlers" line.
 */
readonly final class ApplaudedBy
{
    // "you" takes one of the two slots
    public const int MAX_NAMED = 2;

    /**
     * @param list<array{name: null|string, code: string}> $named the first nameable applauders other than the viewer, in
     *     the list's order (at most MAX_NAMED) - a name and a code only, never a player id
     */
    public function __construct(
        public bool $viewerApplauded,
        public array $named,
        // Nameable applauders other than the viewer (all of them, not only the named ones)
        public int $nameableOthers,
        // Applauders private to the viewer (the list's closing line)
        public int $masked,
    ) {
    }

    /**
     * Shown only when somebody other than the viewer can be named: "Applauded by you" alone says what the filled hands
     * say, and so the viewer's own tap never makes the line appear or go (no layout jump) - it only adds or takes "you".
     */
    public function isShown(): bool
    {
        return $this->named !== [];
    }

    /**
     * @return list<null|array{name: null|string, code: string}> null = the viewer ("you"), always first
     */
    public function people(): array
    {
        $people = $this->viewerApplauded ? [null] : [];

        foreach ($this->named as $person) {
            if (count($people) >= self::MAX_NAMED) {
                break;
            }

            $people[] = $person;
        }

        return $people;
    }

    public function othersCount(): int
    {
        return max(0, ($this->viewerApplauded ? 1 : 0) + $this->nameableOthers + $this->masked - count($this->people()));
    }
}
