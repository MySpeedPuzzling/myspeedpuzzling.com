<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Puzzled;

use SpeedPuzzling\Web\Results\Puzzled\YearRecap;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * Which slides a "Puzzled" story shows, in order, and the few numbers its slides derive from the recap
 * (docs/features/puzzled-2026.md "The story page"). A slide is in the list only when its facts exist - a missing fact
 * skips the slide, never an empty slide:
 *
 * - full (5+ solves): every fact slide that has its facts, then the personality reveal ("last piece");
 * - short (2-4): the same fact slides, a warm "see you in 2027" instead of a personality;
 * - single (1): one gentle slide about that puzzle, its hours and people, "see you in 2027";
 * - community (0): the community's year and an invitation to log a puzzle.
 *
 * Every story starts with the intro and ends with the share slide; `community` comes right before the end.
 */
readonly final class StoryPlan
{
    public const string INTRO = 'intro';
    public const string PIECES = 'pieces';
    public const string SINGLE = 'single';
    public const string HOURS = 'hours';
    public const string CALENDAR = 'calendar';
    public const string COLOURS = 'colours';
    public const string FIRST_LAST = 'first_last';
    public const string BIGGEST = 'biggest';
    public const string SPEED = 'speed';
    public const string TOGETHER = 'together';
    public const string LAST_PIECE = 'last_piece';
    public const string SEE_YOU = 'see_you';
    public const string COMMUNITY = 'community';
    public const string INVITE = 'invite';
    public const string SHARE = 'share';

    /** Slides that wait for the player (the timer stops until answered) */
    public const array WAITING = [self::PIECES, self::LAST_PIECE];

    /** Square metres one placed piece covers, about (a 1000-piece puzzle is about 68 × 48 cm) */
    private const float SQUARE_METRES_PER_PIECE = 0.00033;

    /**
     * @param list<string> $slides
     * @param null|list<array{pieces: int, correct: bool, feedback: 'right'|'more'|'less'}> $guess three "about" answers in ascending order, null = no quiz
     */
    public function __construct(
        public PuzzledTier $tier,
        public array $slides,
        public null|array $guess,
        public int $hours,
        public int $hoursDays,
        public int $hoursRest,
        public int $squareMetres,
    ) {
    }

    public static function of(null|YearRecap $recap): self
    {
        if ($recap === null) {
            return new self(PuzzledTier::Community, [self::INTRO, self::INVITE, self::SHARE], null, 0, 0, 0, 0);
        }

        $hours = (int) round($recap->seconds / 3600);
        $slides = [self::INTRO];

        $hasHours = $hours >= 1;
        $hasTogether = $recap->coPuzzlers !== [] || $recap->events !== [];

        switch ($recap->tier) {
            case PuzzledTier::Full:
            case PuzzledTier::Short:
                if ($recap->pieces > 0) {
                    $slides[] = self::PIECES;
                }
                if ($hasHours) {
                    $slides[] = self::HOURS;
                }
                if ($recap->months !== null && $recap->activeDays > 0) {
                    $slides[] = self::CALENDAR;
                }
                if ($recap->colours !== null) {
                    $slides[] = self::COLOURS;
                }
                if (self::hasBookends($recap)) {
                    $slides[] = self::FIRST_LAST;
                }
                if ($recap->biggest !== null && $recap->biggest->piecesCount > 0) {
                    $slides[] = self::BIGGEST;
                }
                if ($recap->speed !== null) {
                    $slides[] = self::SPEED;
                }
                if ($hasTogether) {
                    $slides[] = self::TOGETHER;
                }
                $slides[] = $recap->tier === PuzzledTier::Full && $recap->personality !== null ? self::LAST_PIECE : self::SEE_YOU;
                break;

            case PuzzledTier::Single:
                $slides[] = self::SINGLE;
                if ($hasHours) {
                    $slides[] = self::HOURS;
                }
                if ($hasTogether) {
                    $slides[] = self::TOGETHER;
                }
                $slides[] = self::SEE_YOU;
                break;

            case PuzzledTier::Community:
                break;
        }

        if ($recap->community !== null && $recap->community->pieces > 0) {
            $slides[] = self::COMMUNITY;
        }

        if ($recap->tier === PuzzledTier::Community) {
            $slides[] = self::INVITE;
        }

        $slides[] = self::SHARE;

        return new self(
            tier: $recap->tier,
            slides: $slides,
            guess: self::guess($recap->pieces),
            hours: $hours,
            hoursDays: intdiv($hours, 24),
            hoursRest: $hours % 24,
            squareMetres: (int) round($recap->pieces * self::SQUARE_METRES_PER_PIECE),
        );
    }

    public function has(string $slide): bool
    {
        return in_array($slide, $this->slides, true);
    }

    /**
     * The quiz before the pieces: the truth and two of its halves/doubles, every answer rounded to two significant
     * digits ("about"). Which neighbours depends on the number, so the truth is not always in the middle. Null when the
     * rounded answers would not be three different numbers.
     *
     * `feedback` is what picking the answer says, against the true number: `right` ("Spot on!"), `more` - the truth is
     * more than the answer ("Even more than that!") - or `less` ("A little less than that!"). Never "wrong".
     *
     * @return null|list<array{pieces: int, correct: bool, feedback: 'right'|'more'|'less'}>
     */
    public static function guess(int $pieces): null|array
    {
        if ($pieces < 4) {
            return null;
        }

        $factors = match ($pieces % 3) {
            0 => [0.5, 1, 2],
            1 => [1, 2, 4],
            default => [0.25, 0.5, 1],
        };

        $answers = [];

        foreach ($factors as $factor) {
            $answer = self::roughly($pieces * $factor);
            $answers[] = [
                'pieces' => $answer,
                'correct' => $factor === 1,
                'feedback' => match (true) {
                    $factor === 1 => 'right',
                    $answer < $pieces => 'more',
                    default => 'less',
                },
            ];
        }

        $values = array_column($answers, 'pieces');

        if (count(array_unique($values)) !== 3 || in_array(0, $values, true)) {
            return null;
        }

        return $answers;
    }

    /**
     * Two significant digits: 76,434 → 76,000; 1,234 → 1,200; 87 → 87
     */
    public static function roughly(float $value): int
    {
        if ($value < 100) {
            return (int) round($value);
        }

        $magnitude = 10 ** ((int) floor(log10($value)) - 1);

        return (int) (round($value / $magnitude) * $magnitude);
    }

    private static function hasBookends(YearRecap $recap): bool
    {
        if ($recap->first === null || $recap->last === null) {
            return false;
        }

        // One solve that knows its day is no "began and ended with"
        return $recap->first->puzzle->puzzleId !== $recap->last->puzzle->puzzleId
            || $recap->first->date->format('Y-m-d') !== $recap->last->date->format('Y-m-d');
    }
}
