<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which headlines and short messages fit a finished puzzle (docs/features/insights/prediction-feel.md "The texts").
 * The speed picks the set, RecapTextPicker draws from it by chance. Translation keys: recap_prediction.say.<set>.…
 *
 * A set has texts for anybody (`headline`, `message`) and texts speaking to one player (`headline_you`, `message_you` -
 * Czech "ty", French "tu"); a pair or a team gets the first kind together with the teamwork messages (`say.team`).
 * The counts are the same in every language (RecapTextsTest).
 */
enum RecapTextSet: string
{
    case Wow = 'wow';
    case Great = 'great';
    case Pace = 'pace';
    case Within = 'within';
    case Long = 'long';
    // Slower than predicted, yet the player's fastest time on the puzzle
    case PersonalBest = 'personal_best';
    // Slower than predicted after a long break from the puzzle (SolveBreak)
    case AfterBreak = 'after_break';
    // A rough pair/team estimate that was too short: our guess is at fault
    case RoughGuess = 'rough_guess';
    // Solved earlier, added now
    case BackDated = 'back_dated';

    public static function ofZone(PredictionZone $zone): self
    {
        return match ($zone) {
            PredictionZone::Wow => self::Wow,
            PredictionZone::Great => self::Great,
            PredictionZone::Pace => self::Pace,
            PredictionZone::Within => self::Within,
            PredictionZone::Long => self::Long,
        };
    }

    /**
     * @return array{headline: int, headline_you: int, message: int, message_you: int}
     */
    public function counts(): array
    {
        return match ($this) {
            self::Wow => ['headline' => 4, 'headline_you' => 0, 'message' => 12, 'message_you' => 0],
            self::Great => ['headline' => 3, 'headline_you' => 1, 'message' => 10, 'message_you' => 1],
            self::Pace => ['headline' => 2, 'headline_you' => 2, 'message' => 9, 'message_you' => 2],
            self::Within => ['headline' => 3, 'headline_you' => 1, 'message' => 7, 'message_you' => 4],
            self::Long => ['headline' => 4, 'headline_you' => 0, 'message' => 12, 'message_you' => 0],
            self::PersonalBest => ['headline' => 0, 'headline_you' => 3, 'message' => 0, 'message_you' => 11],
            self::AfterBreak => ['headline' => 0, 'headline_you' => 3, 'message' => 0, 'message_you' => 8],
            self::RoughGuess => ['headline' => 3, 'headline_you' => 0, 'message' => 2, 'message_you' => 0],
            self::BackDated => ['headline' => 0, 'headline_you' => 4, 'message' => 0, 'message_you' => 6],
        };
    }
}
