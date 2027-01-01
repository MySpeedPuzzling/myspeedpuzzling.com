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
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Whether this month's card was hidden or has done its work - or the player is left in peace
     */
    public function isCardOver(string $playerId, DateTimeImmutable $month): bool
    {
        return $this->database->fetchOne(<<<SQL
SELECT EXISTS (
    SELECT 1
    FROM month_recap_card
    WHERE player_id = :playerId
        AND (left_in_peace_at IS NOT NULL OR (month = :month AND (hidden_at IS NOT NULL OR shared_at IS NOT NULL)))
)
SQL, ['playerId' => $playerId, 'month' => $month->format('Y-m-01')]) === true;
    }

    /**
     * Hidden or shared, this month alone: whoever is left in peace by the card may still have asked for the notice
     */
    public function isMonthOver(string $playerId, DateTimeImmutable $month): bool
    {
        return $this->database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM month_recap_card WHERE player_id = :playerId AND month = :month AND (hidden_at IS NOT NULL OR shared_at IS NOT NULL))',
            ['playerId' => $playerId, 'month' => $month->format('Y-m-01')],
        ) === true;
    }

    /**
     * Three cards in a row were hidden (HideMonthRecapCardHandler) and the player has not asked for them since
     */
    public function isLeftInPeace(string $playerId): bool
    {
        return $this->database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM month_recap_card WHERE player_id = :playerId AND left_in_peace_at IS NOT NULL)',
            ['playerId' => $playerId],
        ) === true;
    }
}
