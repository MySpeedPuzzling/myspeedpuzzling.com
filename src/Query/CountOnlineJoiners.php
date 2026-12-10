<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;

/**
 * "N joined" of the organiser's Join link card (docs/features/online-competitions/join-link.md §3.4): the event's
 * participants on the list who came through the join link - guests and their typed partners (`source = join_link`) and
 * signed-in joiners, whose own row is `self_joined` but whose link was made by the join link
 * (`connected_via = join_link`). A count for the organiser - nobody is named.
 */
readonly final class CountOnlineJoiners
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function of(string $competitionId): int
    {
        $count = $this->database->fetchOne(
            <<<SQL
SELECT COUNT(*)
FROM competition_participant cp
WHERE cp.competition_id = :competitionId
    AND cp.deleted_at IS NULL
    AND (cp.source = :source OR cp.connected_via = :via)
SQL,
            [
                'competitionId' => $competitionId,
                'source' => ParticipantSource::JoinLink->value,
                'via' => ParticipantLinkMethod::JoinLink->value,
            ],
        );

        return is_numeric($count) ? (int) $count : 0;
    }
}
