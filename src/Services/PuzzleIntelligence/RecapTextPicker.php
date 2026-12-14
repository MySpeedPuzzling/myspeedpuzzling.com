<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use Random\Randomizer;
use SpeedPuzzling\Web\Value\RecapTextSet;

/**
 * Draws the headline and the short message of the recap's prediction card anew every time the card opens (Jan
 * 2026-12-14: "rotated randomly based on a speed, not one static message"). Only the words change - the numbers and the
 * zone never do.
 */
readonly final class RecapTextPicker
{
    public const string PREFIX = 'recap_prediction.say.';

    /** Teamwork messages for every pair and team, and those that only fit two people */
    public const int TEAM_MESSAGES = 8;
    public const int PAIR_MESSAGES = 2;

    private Randomizer $randomizer;

    public function __construct(null|Randomizer $randomizer = null)
    {
        $this->randomizer = $randomizer ?? new Randomizer();
    }

    /**
     * @return array{headline: string, message: string} translation keys
     */
    public function forPlayer(RecapTextSet $set): array
    {
        return [
            'headline' => $this->draw([...self::keys($set, 'headline'), ...self::keys($set, 'headline_you')]),
            'message' => $this->draw([...self::keys($set, 'message'), ...self::keys($set, 'message_you')]),
        ];
    }

    /**
     * @return array{headline: string, message: string} translation keys
     */
    public function forGroup(RecapTextSet $set, bool $pair): array
    {
        return [
            'headline' => $this->draw(self::keys($set, 'headline')),
            'message' => $this->draw([...self::keys($set, 'message'), ...self::teamMessages($pair)]),
        ];
    }

    /**
     * @param 'headline'|'headline_you'|'message'|'message_you' $kind
     *
     * @return list<string>
     */
    public static function keys(RecapTextSet $set, string $kind): array
    {
        return self::numbered($set->value . '.' . $kind, $set->counts()[$kind]);
    }

    /**
     * @return list<string>
     */
    public static function teamMessages(bool $pair): array
    {
        return [
            ...self::numbered('team.message', self::TEAM_MESSAGES),
            ...($pair ? self::numbered('team.message_pair', self::PAIR_MESSAGES) : []),
        ];
    }

    /**
     * @return list<string>
     */
    private static function numbered(string $path, int $count): array
    {
        $keys = [];

        for ($number = 1; $number <= $count; $number++) {
            $keys[] = self::PREFIX . $path . '.' . $number;
        }

        return $keys;
    }

    /**
     * @param list<string> $keys
     */
    private function draw(array $keys): string
    {
        return $keys[$this->randomizer->getInt(0, count($keys) - 1)];
    }
}
