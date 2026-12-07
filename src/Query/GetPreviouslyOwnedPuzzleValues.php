<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\CustomValues;

/**
 * THE reader of the owner's own values kept on a "Previously owned" entry (docs/features/collections/home-collection/
 * README.md "Selling and swapping") - only ever for the player who is signed in: every statement is bound to the
 * viewer's id, so another player or a guest can not be handed somebody's values by a caller's mistake. Called by
 * PreviouslyOwnedOfViewer (the entry's read-only sheet) and OwnCustomValuesInExport (the owner's export).
 */
readonly final class GetPreviouslyOwnedPuzzleValues
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The viewer's own values on one of their entries - empty for none and for anybody else's entry
     */
    public function forViewer(string $entryId, string $viewerPlayerId): CustomValues
    {
        if (Uuid::isValid($entryId) === false || Uuid::isValid($viewerPlayerId) === false) {
            return new CustomValues();
        }

        $stored = $this->database
            ->executeQuery(
                'SELECT custom_values FROM previously_owned_puzzle WHERE id = :entryId AND player_id = :viewerPlayerId',
                ['entryId' => $entryId, 'viewerPlayerId' => $viewerPlayerId],
            )
            ->fetchOne();

        return CustomValues::fromStored($stored === false ? null : $stored);
    }

    /**
     * Everything the viewer's entries hold, keyed by entry id - their export: one statement whatever their number
     *
     * @return array<string, CustomValues>
     */
    public function allOfViewer(string $viewerPlayerId): array
    {
        if (Uuid::isValid($viewerPlayerId) === false) {
            return [];
        }

        /** @var list<array{id: string, custom_values: string}> $rows */
        $rows = $this->database
            ->executeQuery(
                'SELECT id, custom_values FROM previously_owned_puzzle WHERE player_id = :viewerPlayerId AND custom_values IS NOT NULL',
                ['viewerPlayerId' => $viewerPlayerId],
            )
            ->fetchAllAssociative();

        $values = [];

        foreach ($rows as $row) {
            $values[$row['id']] = CustomValues::fromStored($row['custom_values']);
        }

        return $values;
    }
}
