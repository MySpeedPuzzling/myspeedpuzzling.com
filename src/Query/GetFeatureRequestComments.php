<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\FeatureRequestCommentView;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

readonly final class GetFeatureRequestComments
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return array<FeatureRequestCommentView>
     */
    public function forFeatureRequest(string $featureRequestId): array
    {
        // The author is named, they wrote in public - the country of a private profile stays theirs
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('p');
        $notHidden = $this->hiddenPlayers->sqlExclude('p.id');

        $query = <<<SQL
SELECT
    frc.id,
    frc.content,
    frc.created_at,
    p.id AS author_id,
    COALESCE(p.name, '#' || UPPER(p.code)) AS author_name,
    p.avatar AS author_avatar,
    CASE WHEN {$isPrivate} THEN NULL ELSE p.country END AS author_country
FROM feature_request_comment frc
JOIN player p ON frc.author_id = p.id
WHERE frc.feature_request_id = :featureRequestId
    {$notHidden}
ORDER BY frc.created_at DESC
SQL;

        $rows = $this->database->executeQuery($query, [
            'featureRequestId' => $featureRequestId,
        ])->fetchAllAssociative();

        return array_map(static function (array $row): FeatureRequestCommentView {
            /** @var array{id: string, content: string, created_at: string, author_id: string, author_name: string, author_avatar: null|string, author_country: null|string} $row */
            return FeatureRequestCommentView::fromDatabaseRow($row);
        }, $rows);
    }
}
