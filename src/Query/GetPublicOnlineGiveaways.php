<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\PublicOnlineGiveaway;
use SpeedPuzzling\Web\Results\PublicOnlineGiveawayWinner;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * "Giveaways" on the event page and the round's results page (docs/features/online-competitions/venue-parts.md §6
 * "Who sees what"), one statement, only for an event that has one (CompetitionEvent::$hasGiveaways rides on the event's
 * statement):
 *
 * - a public event only (IsCompetitionPubliclyVisible - a draft shows nothing, its team included); a removed giveaway
 *   never; a giveaway nobody won yet neither;
 * - the winners not replaced, in the order of their turns: the prize they chose (null = still choosing), the name the
 *   official results show (the organiser's name of the row); a profile link only for a linked player the viewer may see
 *   (PrivateProfileAccess - a private one keeps the organiser's name and nothing of the profile); the player card only
 *   when the link is proven, like in "Who's going" (ParticipantLinkProven);
 * - a winner hidden from the viewer (HiddenPlayers, blocks either way) is left out, the others keep their place;
 * - no prize value, no address, no e-mail.
 */
readonly final class GetPublicOnlineGiveaways
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private GetPublicParticipantNames $getPublicParticipantNames,
    ) {
    }

    /**
     * @return list<PublicOnlineGiveaway>
     */
    public function ofCompetition(string $competitionId): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $hidden = $this->hiddenPlayers->sqlExclude('cp.player_id');
        $isOnline = EventIsOnline::sql('c', 'cs');
        $proven = ParticipantLinkProven::sql('cp');
        $namesShown = GetPublicParticipantNames::sqlColumn('c');
        $nameHidden = GetPublicParticipantNames::sqlIsHidden('cp');
        $query = <<<SQL
SELECT
    g.id::text AS giveaway_id,
    g.title,
    {$namesShown} AS names_shown,
    COALESCE(o.name, so.name) AS organization_name,
    w.id::text AS winner_id,
    cp.name AS winner_name,
    {$nameHidden} AS winner_name_hidden,
    CASE WHEN NOT {$nameHidden} AND p.id IS NOT NULL AND {$isPrivate} = false THEN p.id::text END AS player_id,
    (NOT COALESCE({$isOnline}, false) OR {$proven}) AS opens_player_card,
    prize.label AS prize_label
FROM online_giveaway g
INNER JOIN competition c ON c.id = g.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN organization o ON o.id = c.organization_id
LEFT JOIN organization so ON so.id = cs.organization_id
INNER JOIN online_giveaway_winner w ON w.giveaway_id = g.id AND w.replaced_at IS NULL
INNER JOIN competition_participant cp ON cp.id = w.participant_id
LEFT JOIN player p ON p.id = cp.player_id
LEFT JOIN online_giveaway_prize prize ON prize.id = w.prize_id
WHERE g.competition_id = :competitionId
  AND g.removed_at IS NULL
  AND {$visible}
  {$hidden}
ORDER BY g.created_at, g.id, w.turn, w.draw_order
SQL;

        /** @var list<array{giveaway_id: string, title: string, names_shown: null|string, organization_name: null|string, winner_name: string, winner_name_hidden: bool, player_id: null|string, opens_player_card: bool, prize_label: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative($query, ['competitionId' => strtolower($competitionId)]);
        $giveaways = [];
        $winners = [];
        $heads = [];
        // The names the event shows publicly (participant-names-privacy.md: shortened when it chose so) - one setting per event
        $names = $this->getPublicParticipantNames->forEvent($competitionId, $rows[0]['names_shown'] ?? null);

        foreach ($rows as $row) {
            $id = $row['giveaway_id'];
            $heads[$id] ??= [
                'title' => $row['title'],
                'organization' => is_string($row['organization_name']) ? $row['organization_name'] : null,
            ];
            $winners[$id][] = new PublicOnlineGiveawayWinner(
                name: $names->name($row['winner_name'], $row['winner_name_hidden']),
                playerId: is_string($row['player_id']) ? $row['player_id'] : null,
                opensPlayerCard: is_string($row['player_id']) && $row['opens_player_card'],
                prize: is_string($row['prize_label']) ? $row['prize_label'] : null,
            );
        }

        foreach ($heads as $id => $head) {
            $giveaways[] = new PublicOnlineGiveaway(
                giveawayId: $id,
                title: $head['title'],
                organizationName: $head['organization'],
                winners: $winners[$id] ?? [],
            );
        }

        return $giveaways;
    }
}
