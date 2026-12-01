<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\ArtistPageMaintainer;
use SpeedPuzzling\Web\Results\MaintainedArtistPage;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\ArtistClaimStatus;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PuzzleArtists;

/**
 * Who looks after the artist pages (docs/features/artists/README.md "P6", `artist_maintainer`). The artist page names
 * its maintainers only where their profile is public to the viewer and the viewer does not block them
 * (PrivateProfileAccess, HiddenPlayers - PrivateProfileCanaryTest, BlocklistCanaryTest); the player header's link the
 * other way rides on GetPlayerProfile::byId() through sqlPagesOf().
 */
readonly final class GetArtistMaintainers
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    public function isMaintainer(string $artistId, string $playerId): bool
    {
        if (Uuid::isValid($artistId) === false || Uuid::isValid($playerId) === false) {
            return false;
        }

        return $this->database->fetchOne(
            'SELECT 1 FROM artist_maintainer WHERE artist_id = :artistId AND player_id = :playerId',
            ['artistId' => $artistId, 'playerId' => $playerId],
        ) !== false;
    }

    /**
     * The viewer and the page, in one statement: do they look after it, do they wait for a decision on a claim of it.
     *
     * @return array{maintainer: bool, pendingClaim: bool}
     */
    public function viewerState(string $artistId, string $playerId): array
    {
        /** @var array{maintainer: bool, pending_claim: bool} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    EXISTS (SELECT 1 FROM artist_maintainer WHERE artist_id = :artistId AND player_id = :playerId) AS maintainer,
    EXISTS (SELECT 1 FROM artist_claim WHERE artist_id = :artistId AND player_id = :playerId AND status = :pending) AS pending_claim
SQL, [
            'artistId' => $artistId,
            'playerId' => $playerId,
            'pending' => ArtistClaimStatus::Pending->value,
        ]);

        return ['maintainer' => (bool) $row['maintainer'], 'pendingClaim' => (bool) $row['pending_claim']];
    }

    /**
     * "On MySpeedPuzzling: …" - the page's maintainers the viewer may see, longest-standing first: a private profile is
     * left out unless it lets the viewer see it, a player the viewer blocks (or is blocked by) is left out.
     *
     * @return list<ArtistPageMaintainer>
     */
    public function onPage(string $artistId): array
    {
        $isPublic = $this->privateProfileAccess->sqlIsPublic('player');
        $notHidden = $this->hiddenPlayers->sqlExclude('player.id');

        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT player.id, player.name, player.code, player.avatar, player.country
FROM artist_maintainer
INNER JOIN player ON player.id = artist_maintainer.player_id
WHERE artist_maintainer.artist_id = :artistId
    AND {$isPublic}
    {$notHidden}
ORDER BY artist_maintainer.since, player.id
SQL, ['artistId' => $artistId]);

        return array_map(static function (array $row): ArtistPageMaintainer {
            /** @var array{id: string, name: null|string, code: string, avatar: null|string, country: null|string} $row */
            return new ArtistPageMaintainer(
                playerId: $row['id'],
                name: $row['name'],
                code: $row['code'],
                avatar: $row['avatar'],
                country: CountryCode::fromCode($row['country']),
            );
        }, $rows);
    }

    /**
     * Every maintainer of every artist page, by artist - the admins' list (`/admin/artist-claims`, the admin area sees
     * everybody) with "Remove".
     *
     * @return list<array{artistId: string, artistName: string, artistSlug: string, playerId: string, playerName: null|string, playerCode: string, since: string}>
     */
    public function allForAdmin(): array
    {
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    artist.id AS artist_id,
    artist.name AS artist_name,
    artist.slug AS artist_slug,
    player.id AS player_id,
    player.name AS player_name,
    player.code AS player_code,
    artist_maintainer.since
FROM artist_maintainer
INNER JOIN artist ON artist.id = artist_maintainer.artist_id
INNER JOIN player ON player.id = artist_maintainer.player_id
ORDER BY artist.name, artist_maintainer.since
SQL);

        return array_map(static function (array $row): array {
            /** @var array{artist_id: string, artist_name: string, artist_slug: string, player_id: string, player_name: null|string, player_code: string, since: string} $row */
            return [
                'artistId' => $row['artist_id'],
                'artistName' => $row['artist_name'],
                'artistSlug' => $row['artist_slug'],
                'playerId' => $row['player_id'],
                'playerName' => $row['player_name'],
                'playerCode' => $row['player_code'],
                'since' => $row['since'],
            ];
        }, $rows);
    }

    /**
     * The pages a player looks after - "Your artist pages" on For artists.
     *
     * @return list<MaintainedArtistPage>
     */
    public function pagesOf(string $playerId): array
    {
        $pages = self::sqlPagesOf(':playerId');

        return MaintainedArtistPage::listFromJson($this->database->fetchOne("SELECT {$pages}", [
            'playerId' => $playerId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]));
    }

    /**
     * A json_agg of `{id, name, slug}` of the artist pages the player (a uuid SQL expression) looks after, by name -
     * only pages that exist: an artist only secret puzzles have has none (GetArtistPages::bySlug()). Bind :now.
     */
    public static function sqlPagesOf(string $playerIdExpression): string
    {
        $hidden = PuzzleArtists::sqlHidden('maintained_puzzle');

        return <<<SQL
(
    SELECT json_agg(json_build_object('id', maintained_artist.id, 'name', maintained_artist.name, 'slug', maintained_artist.slug) ORDER BY maintained_artist.name)
    FROM artist_maintainer
    INNER JOIN artist maintained_artist ON maintained_artist.id = artist_maintainer.artist_id
    WHERE artist_maintainer.player_id = {$playerIdExpression}
        AND (
            NOT EXISTS (SELECT 1 FROM puzzle_artist WHERE puzzle_artist.artist_id = maintained_artist.id)
            OR EXISTS (
                SELECT 1 FROM puzzle_artist
                INNER JOIN puzzle maintained_puzzle ON maintained_puzzle.id = puzzle_artist.puzzle_id
                WHERE puzzle_artist.artist_id = maintained_artist.id AND NOT {$hidden}
            )
        )
)
SQL;
    }
}
