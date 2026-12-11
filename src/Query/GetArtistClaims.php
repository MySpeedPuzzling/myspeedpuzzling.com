<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\ArtistClaimOverview;
use SpeedPuzzling\Web\Value\ArtistClaimStatus;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * The claims and requests of artist pages (docs/features/artists/README.md "P6"): the admins' queue
 * `/admin/artist-claims` (everybody - the admin area, like every queue) and a player's own list on For artists.
 */
readonly final class GetArtistClaims
{
    private const string SELECT = <<<SQL
SELECT
    artist_claim.id,
    artist_claim.status,
    artist_claim.player_id,
    claimer.name AS player_name,
    claimer.code AS player_code,
    artist.id AS artist_id,
    artist.name AS artist_name,
    artist.slug AS artist_slug,
    artist_claim.proposed_name,
    artist_claim.note,
    artist_claim.proof_url,
    artist_claim.created_at,
    artist_claim.decided_at,
    COALESCE(decider.name, '#' || decider.code) AS decided_by_name,
    artist_claim.decision_note,
    (SELECT COUNT(*) FROM puzzle_artist WHERE puzzle_artist.artist_id = artist.id) AS artist_puzzles_count,
    (
        SELECT json_agg(COALESCE(maintainer.name, '#' || maintainer.code) ORDER BY artist_maintainer.since)
        FROM artist_maintainer
        INNER JOIN player maintainer ON maintainer.id = artist_maintainer.player_id
        WHERE artist_maintainer.artist_id = artist.id
    ) AS maintainer_names
FROM artist_claim
INNER JOIN player claimer ON claimer.id = artist_claim.player_id
LEFT JOIN artist ON artist.id = artist_claim.artist_id
LEFT JOIN player decider ON decider.id = artist_claim.decided_by_id
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Waiting for an admin, oldest first - for a request, the artist of the same folded name if there is one by now.
     *
     * @return list<ArtistClaimOverview>
     */
    public function pending(): array
    {
        $claims = $this->fetch(self::SELECT . ' WHERE artist_claim.status = :status ORDER BY artist_claim.created_at, artist_claim.id', [
            'status' => ArtistClaimStatus::Pending->value,
        ]);

        return $this->withExistingArtists($claims);
    }

    /**
     * @return list<ArtistClaimOverview>
     */
    public function recentlyDecided(int $limit = 30): array
    {
        return $this->fetch(self::SELECT . ' WHERE artist_claim.status <> :status ORDER BY artist_claim.decided_at DESC, artist_claim.id DESC LIMIT ' . max(1, $limit), [
            'status' => ArtistClaimStatus::Pending->value,
        ]);
    }

    /**
     * The player's own claims and requests, newest first - what waits and how the last ones were decided.
     *
     * @return list<ArtistClaimOverview>
     */
    public function ofPlayer(string $playerId, int $limit = 10): array
    {
        return $this->fetch(self::SELECT . ' WHERE artist_claim.player_id = :playerId ORDER BY artist_claim.created_at DESC, artist_claim.id DESC LIMIT ' . max(1, $limit), [
            'playerId' => $playerId,
        ]);
    }

    public function countPending(): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM artist_claim WHERE status = :status', [
            'status' => ArtistClaimStatus::Pending->value,
        ]);
        assert(is_int($count) || is_string($count));

        return (int) $count;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<ArtistClaimOverview>
     */
    private function fetch(string $query, array $parameters): array
    {
        $rows = $this->database->fetchAllAssociative($query, $parameters);

        return array_map(static function (array $row): ArtistClaimOverview {
            /**
             * @var array{
             *     id: string,
             *     status: string,
             *     player_id: string,
             *     player_name: null|string,
             *     player_code: string,
             *     artist_id: null|string,
             *     artist_name: null|string,
             *     artist_slug: null|string,
             *     proposed_name: null|string,
             *     note: string,
             *     proof_url: null|string,
             *     created_at: string,
             *     decided_at: null|string,
             *     decided_by_name: null|string,
             *     decision_note: null|string,
             *     artist_puzzles_count: int|string,
             *     maintainer_names: null|string,
             * } $row
             */
            $maintainers = $row['maintainer_names'] !== null ? json_decode($row['maintainer_names'], true) : [];

            return new ArtistClaimOverview(
                claimId: $row['id'],
                status: ArtistClaimStatus::from($row['status']),
                playerId: $row['player_id'],
                playerName: $row['player_name'],
                playerCode: $row['player_code'],
                artistId: $row['artist_id'],
                artistName: $row['artist_name'],
                artistSlug: $row['artist_slug'],
                proposedName: $row['proposed_name'],
                note: $row['note'],
                proofUrl: $row['proof_url'],
                createdAt: new DateTimeImmutable($row['created_at']),
                decidedAt: $row['decided_at'] !== null ? new DateTimeImmutable($row['decided_at']) : null,
                decidedByName: $row['decided_by_name'],
                decisionNote: $row['decision_note'],
                artistPuzzlesCount: (int) $row['artist_puzzles_count'],
                maintainerNames: is_array($maintainers) ? array_values(array_filter($maintainers, is_string(...))) : [],
            );
        }, $rows);
    }

    /**
     * @param list<ArtistClaimOverview> $claims
     *
     * @return list<ArtistClaimOverview>
     */
    private function withExistingArtists(array $claims): array
    {
        $keys = [];

        foreach ($claims as $claim) {
            if ($claim->artistId === null && $claim->proposedName !== null) {
                $keys[] = ArtistName::key($claim->proposedName);
            }
        }

        if ($keys === []) {
            return $claims;
        }

        $rows = $this->database->executeQuery(
            // The proposed name may be an artist's other name ("Tom Shifter Wood" of Tom Wood) - that artist exists too
            'SELECT artist.name, artist.slug, artist.name_key, artist.other_name_keys, (SELECT COUNT(*) FROM puzzle_artist WHERE puzzle_artist.artist_id = artist.id) AS puzzles_count FROM artist WHERE artist.name_key IN (:keys) OR artist.other_name_keys LIKE ANY (ARRAY[:lines]) ORDER BY artist.created_at DESC',
            [
                'keys' => array_values(array_unique($keys)),
                'lines' => array_values(array_map(static fn (string $key): string => '%' . addcslashes("\n" . $key . "\n", '%_\\') . '%', array_unique($keys))),
            ],
            ['keys' => ArrayParameterType::STRING, 'lines' => ArrayParameterType::STRING],
        )->fetchAllAssociative();

        /** @var list<array{name: string, slug: string, name_key: string, other_name_keys: string, puzzles_count: int|string}> $rows */
        $byKey = [];

        foreach ($rows as $row) {
            // Oldest last, so it wins a key two artists share; a main name always beats an other name
            foreach (array_filter(explode("\n", $row['other_name_keys'])) as $otherKey) {
                $byKey[$otherKey] = $row;
            }
        }

        foreach ($rows as $row) {
            $byKey[$row['name_key']] = $row;
        }

        return array_map(static function (ArtistClaimOverview $claim) use ($byKey): ArtistClaimOverview {
            $existing = $claim->artistId === null && $claim->proposedName !== null ? ($byKey[ArtistName::key($claim->proposedName)] ?? null) : null;

            if ($existing === null) {
                return $claim;
            }

            return new ArtistClaimOverview(
                claimId: $claim->claimId,
                status: $claim->status,
                playerId: $claim->playerId,
                playerName: $claim->playerName,
                playerCode: $claim->playerCode,
                artistId: $claim->artistId,
                artistName: $claim->artistName,
                artistSlug: $claim->artistSlug,
                proposedName: $claim->proposedName,
                note: $claim->note,
                proofUrl: $claim->proofUrl,
                createdAt: $claim->createdAt,
                decidedAt: $claim->decidedAt,
                decidedByName: $claim->decidedByName,
                decisionNote: $claim->decisionNote,
                artistPuzzlesCount: $claim->artistPuzzlesCount,
                maintainerNames: $claim->maintainerNames,
                existingArtistName: $existing['name'],
                existingArtistSlug: $existing['slug'],
                existingArtistPuzzlesCount: (int) $existing['puzzles_count'],
            );
        }, $claims);
    }
}
