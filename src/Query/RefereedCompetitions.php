<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;

/**
 * The events a player referees, for that player only ("You referee" in "Manage events", live-results.md "Referees"): as soon
 * as the organiser has published them - a draft or a rejected event is the organisers' own business - and until the day after
 * their last one, so one evening of helping is not in the account menu for good.
 */
final readonly class RefereedCompetitions
{
    private const string KEPT_FOR = '-36 hours';

    /**
     * Parameters: `playerId`, `refereedSince` (self::since())
     */
    public const string SQL = <<<'SQL'
SELECT refereed_c.id
FROM competition_referee refereed_r
INNER JOIN competition refereed_c ON refereed_c.id = refereed_r.competition_id
LEFT JOIN competition_series refereed_cs ON refereed_cs.id = refereed_c.series_id
WHERE refereed_r.player_id = :playerId
    AND refereed_c.is_draft = false AND COALESCE(refereed_cs.is_draft, false) = false
    AND refereed_c.rejected_at IS NULL AND refereed_cs.rejected_at IS NULL
    AND COALESCE(GREATEST(
        refereed_c.date_from,
        refereed_c.date_to,
        (SELECT MAX(refereed_round.starts_at) FROM competition_round refereed_round WHERE refereed_round.competition_id = refereed_c.id)
    ) >= :refereedSince, true)
SQL;

    public static function since(DateTimeImmutable $now): string
    {
        return $now->modify(self::KEPT_FOR)->format('Y-m-d H:i:s');
    }
}
