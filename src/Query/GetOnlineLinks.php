<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OnlineLinkRow;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetPlayer;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The personal links of an event's participants (docs/features/online-competitions/README.md §5.4) - organiser tooling
 * behind ONLINE_ROUNDS_MANAGE: every participant who is not removed, by name, waitlisted ones marked. One statement.
 *
 * Privacy like the participants sheet (GetParticipantsSheetState): a participant row is never hidden, but the linked
 * profile's identity is withheld when the viewer blocks that player (HiddenPlayers) or the profile is private to the
 * viewer (PrivateProfileAccess, the allow list included; nobody is private to themselves).
 *
 * Pairs and teams (join-link.md §3.3): the links stay per person - every member of a pair/team the organiser set up has
 * one, a join-link pair/team only its captain (OnlineJoinLinkPartner, `joinLinkPartner` on the partners' rows) - and each
 * row carries the display names of the person's pairs/teams in rounds with online timing (by the rounds' start), so the
 * organiser sees whose links belong together. Organiser names only, like the participants sheet.
 *
 * A reader only: it never gives a missing link (a GET page must not write) - GenerateOnlineTokens does, when online
 * timing is turned on, when the organiser adds people (participants sheet, import) and on "Create the missing links".
 */
readonly final class GetOnlineLinks
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private UrlGeneratorInterface $urlGenerator,
        private ImageThumbnailTwigExtension $imageThumbnail,
    ) {
    }

    /**
     * @return list<OnlineLinkRow>
     */
    public function ofCompetition(string $competitionId, null|string $viewerPlayerId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        $waitlisted = RegistrationStatus::Waitlisted->value;
        $going = CompetitionParticipantGoing::sql('mp');
        $joinLinkPartner = OnlineJoinLinkPartner::sql('cp');

        $proven = ParticipantLinkProven::sql('cp');
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    cp.id,
    cp.name,
    cp.country,
    cp.online_token,
    cp.online_token_created_at,
    cp.registration_status IS NOT DISTINCT FROM '{$waitlisted}' AS waitlisted,
    {$joinLinkPartner} AS join_link_partner,
    p.id AS player_id,
    p.name AS player_name,
    p.code AS player_code,
    p.country AS player_country,
    p.avatar AS player_avatar,
    {$this->privateProfileAccess->sqlIsPrivate('p')} AS player_is_private,
    {$proven} AS link_proven,
    (
        SELECT json_agg(team_names.name ORDER BY team_names.starts_at, team_names.round_id)
        FROM (
            SELECT
                COALESCE(ct.name, (
                    SELECT string_agg(mp.name, ', ' ORDER BY mp.name, mp.id)
                    FROM competition_participant_round m
                    INNER JOIN competition_participant mp ON mp.id = m.participant_id
                    WHERE m.team_id = ct.id
                        AND {$going}
                )) AS name,
                cr.starts_at,
                cr.id AS round_id
            FROM competition_participant_round mine
            INNER JOIN competition_team ct ON ct.id = mine.team_id
            INNER JOIN competition_round cr ON cr.id = ct.round_id
            INNER JOIN online_round o ON o.round_id = cr.id
            WHERE mine.participant_id = cp.id
        ) team_names
    ) AS teams
FROM competition_participant cp
LEFT JOIN player p ON p.id = cp.player_id
WHERE cp.competition_id = :competitionId
    AND cp.deleted_at IS NULL
ORDER BY cp.name, cp.id
SQL,
            ['competitionId' => strtolower($competitionId)],
        );

        $viewerPlayerId = $viewerPlayerId !== null ? strtolower($viewerPlayerId) : null;
        $links = [];

        foreach ($rows as $row) {
            /** @var array{id: string, name: string, country: null|string, online_token: null|string, online_token_created_at: null|string, waitlisted: bool, join_link_partner: bool, player_id: null|string, player_name: null|string, player_code: null|string, player_country: null|string, player_avatar: null|string, player_is_private: null|bool, link_proven: bool, teams: null|string} $row */
            $playerId = $row['player_id'] !== null ? strtolower($row['player_id']) : null;

            $player = $playerId !== null ? $this->player(
                playerId: $playerId,
                name: $row['player_name'],
                code: (string) $row['player_code'],
                country: $row['player_country'],
                avatar: $row['player_avatar'],
                privateToViewer: $row['player_is_private'] === true && $playerId !== $viewerPlayerId,
            ) : null;
            $links[] = new OnlineLinkRow(
                participantId: strtolower($row['id']),
                name: $row['name'],
                country: $row['country'],
                waitlisted: $row['waitlisted'],
                token: $row['online_token'],
                tokenCreatedAt: $row['online_token_created_at'] !== null ? new DateTimeImmutable($row['online_token_created_at']) : null,
                player: $player,
                opensPlayerCard: $player?->visible === true && $row['link_proven'],
                teams: self::teams($row['teams']),
                joinLinkPartner: $row['join_link_partner'],
            );
        }

        return $links;
    }

    /**
     * @return list<string>
     */
    private static function teams(null|string $json): array
    {
        $teams = $json === null ? null : json_decode($json, true);

        return is_array($teams) ? array_values(array_filter($teams, is_string(...))) : [];
    }

    private function player(string $playerId, null|string $name, string $code, null|string $country, null|string $avatar, bool $privateToViewer): ParticipantsSheetPlayer
    {
        if ($privateToViewer || $this->hiddenPlayers->isHidden($playerId)) {
            return ParticipantsSheetPlayer::withheld($playerId);
        }

        return ParticipantsSheetPlayer::visible(
            id: $playerId,
            name: $name,
            code: $code,
            country: $country,
            avatar: $avatar !== null ? $this->imageThumbnail->thumbnailUrl($avatar, 'puzzle_small') : null,
            profileUrl: $this->urlGenerator->generate('player_profile', ['playerId' => $playerId]),
        );
    }
}
