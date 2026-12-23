<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\ParticipantLinkMethod;

/**
 * CompetitionParticipant::isProvenToBeThePlayers() in SQL: somebody or something besides the player says the row is the
 * connected player - how it was linked (ParticipantLinkMethod::isConfirmed()), or they held its personal link. A name
 * picked from the organiser's list and a link from before it was recorded prove nothing. Never NULL.
 */
final class ParticipantLinkProven
{
    public static function sql(string $alias): string
    {
        $confirmed = implode(', ', array_map(
            static fn (ParticipantLinkMethod $method): string => "'" . $method->value . "'",
            array_values(array_filter(ParticipantLinkMethod::cases(), static fn (ParticipantLinkMethod $method): bool => $method->isConfirmed())),
        ));

        return "({$alias}.player_id IS NOT NULL AND (COALESCE({$alias}.connected_via IN ({$confirmed}), false) OR COALESCE({$alias}.online_link_confirmed_at >= {$alias}.connected_at, false)))";
    }
}
