<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\FeatureRequestOverview;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\FeatureRequestStatus;

readonly final class GetFeatureRequests
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return array<FeatureRequestOverview>
     */
    public function findAll(
        null|FeatureRequestStatus $status = null,
        null|string $authorId = null,
        string $sort = 'most_votes',
    ): array {
        $whereClauses = [];
        $params = [];

        if ($status !== null) {
            $whereClauses[] = 'fr.status = :status';
            $params['status'] = $status->value;
        }

        if ($authorId !== null) {
            $whereClauses[] = 'fr.author_id = :authorId';
            $params['authorId'] = $authorId;
        }

        // The author is named, they wrote in public - the country of a private profile stays theirs
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $notHidden = $this->hiddenPlayers->sqlExclude('p.id');

        if ($whereClauses === [] && $notHidden !== '') {
            $whereClauses[] = '1 = 1';
        }

        $where = ($whereClauses !== [] ? 'WHERE ' . implode(' AND ', $whereClauses) : '') . $notHidden;

        $statusOrder = "CASE fr.status WHEN 'in_progress' THEN 1 WHEN 'open' THEN 2 WHEN 'declined' THEN 3 WHEN 'completed' THEN 4 ELSE 5 END";

        $orderBy = match ($sort) {
            'least_votes' => "{$statusOrder}, vote_count ASC, fr.created_at DESC",
            'newest' => "{$statusOrder}, fr.created_at DESC",
            'oldest' => "{$statusOrder}, fr.created_at ASC",
            // What was shipped lately: completed requests first, newest completion on top (those completed before the
            // date was stored at the end of them), then everything else as by default
            'recently_completed' => "fr.completed_at DESC NULLS LAST, CASE fr.status WHEN 'completed' THEN 0 ELSE 1 END, {$statusOrder}, vote_count DESC, fr.created_at DESC",
            default => "{$statusOrder}, vote_count DESC, fr.created_at DESC",
        };

        $query = <<<SQL
SELECT
    fr.id,
    fr.title,
    fr.description,
    fr.created_at,
    fr.status,
    fr.github_url,
    fr.admin_comment,
    fr.completed_at,
    1 + (SELECT COUNT(*) FROM feature_request_vote fv WHERE fv.feature_request_id = fr.id) AS vote_count,
    (SELECT COUNT(*) FROM feature_request_comment frc WHERE frc.feature_request_id = fr.id) AS comment_count,
    p.id AS author_id,
    COALESCE(p.name, '#' || UPPER(p.code)) AS author_name,
    p.avatar AS author_avatar,
    CASE WHEN {$isPrivate} THEN NULL ELSE p.country END AS author_country
FROM feature_request fr
JOIN player p ON fr.author_id = p.id
{$where}
ORDER BY {$orderBy}
SQL;

        $rows = $this->database->executeQuery($query, $params)->fetchAllAssociative();

        return array_map(static function (array $row): FeatureRequestOverview {
            /** @var array{id: string, title: string, description: string, created_at: string, vote_count: int|string, comment_count: int|string, author_id: string, author_name: string, author_avatar: null|string, author_country: null|string, status: string, github_url: null|string, admin_comment: null|string, completed_at: null|string} $row */
            return FeatureRequestOverview::fromDatabaseRow($row);
        }, $rows);
    }
}
