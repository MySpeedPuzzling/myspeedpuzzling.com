<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\ProfileCardFacts;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The facts of a profile link's preview (docs/features/profile-link.md). Who the player is and whether they are private
 * is read every time; the numbers are kept for a day, so a busy player's card is drawn once a day, not after each result.
 */
readonly final class GetProfileCardFacts
{
    private const int NUMBERS_KEPT_SECONDS = 86400;
    private const int NEWCOMER_KEPT_SECONDS = 600;

    public function __construct(
        private Connection $database,
        private CacheInterface $profileCardNumbersCache,
    ) {
    }

    /**
     * The player who has the code now, else the last one who gave it up: an old link follows its player until somebody
     * else takes the code (freed codes are never blocked).
     *
     * @throws PlayerNotFound
     */
    public function playerIdOfCode(string $code): string
    {
        $playerId = $this->database->fetchOne(
            'SELECT id FROM player WHERE LOWER(code) = :code LIMIT 1',
            ['code' => strtolower($code)],
        );

        if ($playerId === false) {
            $playerId = $this->database->fetchOne(
                'SELECT player_id FROM player_code_change WHERE LOWER(previous_code) = :code ORDER BY changed_at DESC, id DESC LIMIT 1',
                ['code' => strtolower($code)],
            );
        }

        return is_string($playerId) ? $playerId : throw new PlayerNotFound();
    }

    /**
     * @throws PlayerNotFound
     */
    public function byPlayerId(string $playerId): ProfileCardFacts
    {
        /** @var false|array{code: string, name: null|string, country: null|string, avatar: null|string, is_private: bool} $player */
        $player = $this->database->fetchAssociative(
            'SELECT code, name, country, avatar, is_private FROM player WHERE id = :playerId',
            ['playerId' => $playerId],
        );

        if ($player === false) {
            throw new PlayerNotFound();
        }

        return $this->facts($playerId, $player['is_private'], $player['code'], $player['name'], $player['country'], $player['avatar']);
    }

    /**
     * The same facts for a page that has the player's row already - the profile page reads nothing more for its preview
     */
    public function ofProfile(PlayerProfile $player): ProfileCardFacts
    {
        // The player's own setting, never `isPrivate` ("hidden from this viewer")
        return $this->facts($player->playerId, $player->isPrivateProfile, $player->code, $player->playerName, $player->country, $player->avatar);
    }

    private function facts(string $playerId, bool $isPrivate, string $code, null|string $name, null|string $country, null|string $avatar): ProfileCardFacts
    {
        if ($isPrivate) {
            return ProfileCardFacts::ofPrivatePlayer($playerId, $code);
        }

        $numbers = $this->numbers($playerId);

        return new ProfileCardFacts(
            $playerId,
            false,
            $code,
            $name,
            $country,
            $avatar,
            $numbers['puzzles'],
            $numbers['pieces'],
            $numbers['median500'],
        );
    }

    /**
     * @return array{puzzles: int, pieces: int, median500: null|int}
     */
    private function numbers(string $playerId): array
    {
        return $this->profileCardNumbersCache->get('profile-card-numbers-' . $playerId, function (ItemInterface $item) use ($playerId): array {
            $numbers = $this->readNumbers($playerId);
            // "Just started puzzling" goes away soon after the first result, not a day after it
            $item->expiresAfter($numbers['puzzles'] > 0 ? self::NUMBERS_KEPT_SECONDS : self::NEWCOMER_KEPT_SECONDS);

            return $numbers;
        });
    }

    /**
     * @return array{puzzles: int, pieces: int, median500: null|int}
     */
    private function readNumbers(string $playerId): array
    {
        // The median is the precomputed one (the partner finder's); the count only has to pass the threshold
        $is500 = PiecesRange::sqlWithinClasses('puzzle.pieces_count', [500]);
        $query = <<<SQL
SELECT
    stats.solved_total,
    stats.pieces_total,
    CASE WHEN (
        SELECT COUNT(*) FROM (
            SELECT 1
            FROM puzzle_solving_time t
            INNER JOIN puzzle ON puzzle.id = t.puzzle_id AND {$is500}
            WHERE t.player_id = :playerId
                AND t.puzzling_type = 'solo'
                AND t.suspicious = false
                AND t.seconds_to_solve IS NOT NULL
            LIMIT :enough
        ) timed
    ) >= :enough THEN stats.median500_seconds END AS median500_seconds
FROM community_player_stats stats
WHERE stats.player_id = :playerId
SQL;

        /** @var false|array{solved_total: int|string, pieces_total: int|string, median500_seconds: null|int|string} $row */
        $row = $this->database->fetchAssociative($query, [
            'playerId' => $playerId,
            'enough' => ProfileCardFacts::MEDIAN_NEEDS_MORE_THAN + 1,
        ]);

        // Registered since the last run of the statistics: no row yet
        if ($row === false) {
            return ['puzzles' => 0, 'pieces' => 0, 'median500' => null];
        }

        return [
            'puzzles' => (int) $row['solved_total'],
            'pieces' => (int) $row['pieces_total'],
            'median500' => $row['median500_seconds'] === null ? null : (int) $row['median500_seconds'],
        ];
    }
}
