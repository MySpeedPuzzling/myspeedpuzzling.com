<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\BorrowRequest;

use SpeedPuzzling\Web\Query\EventCollectionSql;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * What the team of an organization reads of an ask of theirs beside the ask itself
 * (docs/features/collections/organization-collections.md O25) - on the request's page and on the page "Lending".
 */
readonly final class ClubsAskSql
{
    public function __construct(
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * Boolean SQL: whoever answered (`$answerer`, a `player` alias) is not named to this reader - private to them, or a block
     * stands between the two, as with "Added by". Oneself always is.
     */
    public function isAnswererMasked(string $viewerId, string $answerer): string
    {
        $viewer = EventCollectionSql::viewer($viewerId);
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate($answerer);
        $isBlocked = EventCollectionSql::isBlocked($viewer, "{$answerer}.id");

        return "({$answerer}.id <> {$viewer} AND ({$isPrivate} OR {$isBlocked}))";
    }

    /**
     * When it was answered (`$item`, a `borrow_request_item` alias). Lent without an answer before: recording the loan was it.
     */
    public static function answeredAt(string $item): string
    {
        return "COALESCE({$item}.answered_at, CASE WHEN {$item}.answered_by_id IS NOT NULL THEN {$item}.closed_at END)";
    }

    /**
     * The collection a yes is lent from: the one it was asked from while it still holds the puzzle, else the organization's
     * first that does - NULL when none does, or while it is no yes.
     */
    public static function lendFrom(string $item): string
    {
        return <<<SQL
CASE WHEN {$item}.organization_id IS NOT NULL AND {$item}.status = 'yes' THEN (
                SELECT shelf.id
                FROM collection shelf
                JOIN collection_item ci ON ci.collection_id = shelf.id AND ci.puzzle_id = {$item}.puzzle_id
                WHERE shelf.organization_id = {$item}.organization_id
                ORDER BY shelf.id = {$item}.collection_id DESC NULLS LAST, shelf.id
                LIMIT 1
            ) END
SQL;
    }

    /**
     * Boolean SQL: the organization has lent the puzzle to somebody right now - before the next loan it comes back.
     */
    public static function isOut(string $item): string
    {
        return "EXISTS (SELECT 1 FROM lent_puzzle lp WHERE lp.organization_id = {$item}.organization_id AND lp.puzzle_id = {$item}.puzzle_id)";
    }
}
