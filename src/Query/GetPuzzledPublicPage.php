<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledPublicPage;

/**
 * The opt-in Puzzled public page of a player (docs/features/puzzled-2026.md "The public page"), one statement: the owner
 * by their code (case-insensitive, like every code lookup) or id, whether the page is open - turned on
 * (`player_year_recap.public_page_enabled`) and the owner public or confirmed the warning as a private player
 * (`public_page_confirmed_while_private`) - and whether a block stands between the owner and the viewer, either way
 * (like a gallery shared by link: whoever blocks whom, the page is not theirs to see). Null for an unknown player. Reads
 * no payload - only GetYearRecap does.
 */
readonly final class GetPuzzledPublicPage
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function byCode(string $code, int $year, null|string $viewerId): null|PuzzledPublicPage
    {
        $code = trim($code);

        if ($code === '') {
            return null;
        }

        return $this->fetch('LOWER(owner.code) = LOWER(:owner)', $code, $year, $viewerId);
    }

    public function byPlayerId(string $playerId, int $year, null|string $viewerId): null|PuzzledPublicPage
    {
        if (Uuid::isValid($playerId) === false) {
            return null;
        }

        return $this->fetch('owner.id = :owner', strtolower($playerId), $year, $viewerId);
    }

    private function fetch(string $condition, string $owner, int $year, null|string $viewerId): null|PuzzledPublicPage
    {
        $viewerId = $viewerId !== null && Uuid::isValid($viewerId) ? strtolower($viewerId) : null;

        /** @var false|array{id: string, is_open: null|bool, blocked: bool} $row */
        $row = $this->database->executeQuery(
            "SELECT owner.id,
                (recap.public_page_enabled AND (owner.is_private = false OR recap.public_page_confirmed_while_private)) AS is_open,
                (CAST(:viewerId AS uuid) IS NOT NULL AND EXISTS (
                    SELECT 1 FROM user_block
                    WHERE (user_block.blocker_id = owner.id AND user_block.blocked_id = CAST(:viewerId AS uuid))
                        OR (user_block.blocker_id = CAST(:viewerId AS uuid) AND user_block.blocked_id = owner.id)
                )) AS blocked
            FROM player owner
            LEFT JOIN player_year_recap recap ON recap.player_id = owner.id AND recap.year = :year
            WHERE {$condition}
            LIMIT 1",
            ['owner' => $owner, 'year' => $year, 'viewerId' => $viewerId],
        )->fetchAssociative();

        if ($row === false) {
            return null;
        }

        return new PuzzledPublicPage(
            ownerId: strtolower($row['id']),
            isOpen: $row['is_open'] === true,
            blockedWithViewer: $row['blocked'],
        );
    }
}
