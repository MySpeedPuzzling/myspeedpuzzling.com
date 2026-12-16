<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/**
 * What a player answered to the month recap's cards (docs/features/month-recap.md "The card")
 */
readonly final class GetMonthRecapCardAnswers
{
    /** Hidden this many times in a row: left in peace */
    public const int HIDDEN_IN_A_ROW = 3;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Whether this month's card was hidden or has done its work - or the player is left in peace
     */
    public function isCardOver(string $playerId, DateTimeImmutable $month): bool
    {
        $answers = $this->newest($playerId);

        return isset($answers[$month->format('Y-m')]) || self::allHidden($answers);
    }

    /**
     * The newest answered cards were all hidden. Cards, not calendar months: somebody who puzzles every other month is left
     * in peace as well
     */
    public function isLeftInPeace(string $playerId): bool
    {
        return self::allHidden($this->newest($playerId));
    }

    /**
     * @param array<string, bool> $answers
     */
    private static function allHidden(array $answers): bool
    {
        return count($answers) === self::HIDDEN_IN_A_ROW && in_array(false, $answers, true) === false;
    }

    /**
     * @return array<string, bool> 'Y-m' => hidden and never shared
     */
    private function newest(string $playerId): array
    {
        $limit = self::HIDDEN_IN_A_ROW;

        /** @var array<string, bool> $answers */
        $answers = $this->database->fetchAllKeyValue(<<<SQL
SELECT to_char(month, 'YYYY-MM') AS month, shared_at IS NULL AS hidden
FROM month_recap_card
WHERE player_id = :playerId AND (hidden_at IS NOT NULL OR shared_at IS NOT NULL)
ORDER BY month_recap_card.month DESC
LIMIT {$limit}
SQL, ['playerId' => $playerId]);

        return $answers;
    }
}
