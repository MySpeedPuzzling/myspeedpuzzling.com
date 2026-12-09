<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Nette\Utils\Json;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedFinishesFrom;
use SpeedPuzzling\Web\Value\FeedPieceBucket;

/**
 * The player's Customize feed (feed_settings), or every default when they never changed anything. One statement; read
 * once per request through FeedSettingsProvider.
 */
readonly final class GetFeedSettings
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function forPlayer(string $playerId, bool $rankingOptedOut): FeedPreferences
    {
        if (Uuid::isValid($playerId) === false) {
            return new FeedPreferences(rankingOptedOut: $rankingOptedOut);
        }

        /** @var false|array{finishes_from: string, kinds: string, piece_buckets: null|string, hidden_player_ids: string, dismissed_beaten: string, seen_until_at: null|string, settings_version: int|string, last_chip: null|string} $row */
        $row = $this->database->executeQuery(
            'SELECT finishes_from, kinds, piece_buckets, hidden_player_ids, dismissed_beaten, seen_until_at, settings_version, last_chip FROM feed_settings WHERE player_id = :playerId',
            ['playerId' => $playerId],
        )->fetchAssociative();

        if ($row === false) {
            return new FeedPreferences(rankingOptedOut: $rankingOptedOut);
        }

        /** @var array<string, bool> $kinds */
        $kinds = Json::decode($row['kinds'], forceArrays: true);
        /** @var list<string> $hidden */
        $hidden = Json::decode($row['hidden_player_ids'], forceArrays: true);
        /** @var array<string, string> $dismissed */
        $dismissed = Json::decode($row['dismissed_beaten'], forceArrays: true);
        $buckets = null;

        if ($row['piece_buckets'] !== null) {
            /** @var list<string> $values */
            $values = Json::decode($row['piece_buckets'], forceArrays: true);
            $buckets = array_values(array_filter(array_map(FeedPieceBucket::tryFrom(...), $values)));
        }

        return new FeedPreferences(
            finishesFrom: FeedFinishesFrom::tryFrom($row['finishes_from']) ?? FeedFinishesFrom::Everyone,
            kinds: array_filter($kinds, 'is_bool'),
            pieceBuckets: $buckets,
            hiddenPlayerIds: array_values(array_filter($hidden, 'is_string')),
            dismissedBeaten: array_map('strval', array_keys($dismissed)),
            seenUntilAt: $row['seen_until_at'] !== null ? new DateTimeImmutable($row['seen_until_at'], new DateTimeZone('UTC')) : null,
            settingsVersion: (int) $row['settings_version'],
            rankingOptedOut: $rankingOptedOut,
            lastChip: $row['last_chip'] !== null ? FeedChip::tryFrom($row['last_chip']) : null,
        );
    }
}
