<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\WishlistOfferToTell;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Services\WishlistOfferRules;
use SpeedPuzzling\Web\Value\FeedEventKind;
use SpeedPuzzling\Web\Value\OfferedPuzzle;
use SpeedPuzzling\Web\Value\QuietNotice;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use SpeedPuzzling\Web\Value\WishedPuzzle;

/**
 * New offers of puzzles on the wishlists of everybody who wants to hear of them (docs/features/quiet-notices.md).
 *
 * Since when an offer is one says Home's feed: one row per listing ever, so an edit or a listing put back is no news
 * (RecordListingInFeedWhenListed). News only to a wish and a yes older than the offer, and not from a seller whose offer of the
 * same puzzle the reader heard of in the last AGAIN_AFTER_DAYS.
 */
readonly final class GetWishlistOffersToTell
{
    /** The seller may still be adding others, or taking a mistake back */
    public const int QUIET_MINUTES = 10;

    /** Reserved and free again, or a job that stood still: after a week it is no news */
    public const int NEWS_FOR_DAYS = 7;

    public const int AGAIN_AFTER_DAYS = 90;

    public function __construct(
        private Connection $database,
        private WishlistOfferRules $wishlistOfferRules,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * @return array<string, non-empty-list<WishlistOfferToTell>> by the reader's id, the oldest offer first
     */
    public function byReader(DateTimeImmutable $now): array
    {
        // Every five minutes: with nobody to tell, this short question is all it costs
        if ($this->database->fetchOne('SELECT EXISTS (SELECT 1 FROM quiet_notice_answer WHERE notice = :notice AND is_on = true)', ['notice' => QuietNotice::WishlistOffers->value]) !== true) {
            return [];
        }

        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $wishes = WishedPuzzle::pairs();
        $offered = OfferedPuzzle::pairs();
        $foundBy = $this->secretPuzzlesOnLists->sqlFoundBy('offered');
        $isThere = $this->wishlistOfferRules->sqlIsThereFor('ssli', 'answer.player_id');

        /** @var list<array{reader_id: string, timezone: null|string, country: null|string, listing_id: string, puzzle_id: string, seller_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT answer.player_id AS reader_id, reader.timezone, reader.country, ssli.id AS listing_id, wish.puzzle_id, ssli.player_id AS seller_id
FROM quiet_notice_answer answer
INNER JOIN player reader ON reader.id = answer.player_id
INNER JOIN {$wishes} wish ON wish.player_id = answer.player_id
INNER JOIN {$offered} offered ON offered.puzzle_id = wish.puzzle_id{$foundBy}
INNER JOIN sell_swap_list_item ssli ON ssli.id = offered.listing_id
INNER JOIN feed_event listed ON listed.listing_id = ssli.id AND listed.kind = :listed
WHERE answer.notice = :notice
    AND answer.is_on = true
    AND listed.occurred_at BETWEEN :from AND :until
    AND listed.occurred_at > answer.answered_at
    AND {$isThere}
    AND NOT EXISTS (
        SELECT 1 FROM told_wishlist_offer told
        WHERE told.player_id = answer.player_id
            AND told.seller_id = ssli.player_id
            AND told.puzzle_id = wish.puzzle_id
            AND told.told_at > :toldBefore
    )
GROUP BY answer.player_id, reader.timezone, reader.country, ssli.id, wish.puzzle_id, ssli.player_id, listed.occurred_at
-- On two of their lists: the older wish counts
HAVING MIN(wish.wished_at) < listed.occurred_at
ORDER BY answer.player_id, listed.occurred_at, ssli.id, wish.puzzle_id
SQL,
            [
                'listed' => FeedEventKind::Listing->value,
                'notice' => QuietNotice::WishlistOffers->value,
                'from' => $now->modify('-' . self::NEWS_FOR_DAYS . ' days')->format('Y-m-d H:i:s'),
                'until' => $now->modify('-' . self::QUIET_MINUTES . ' minutes')->format('Y-m-d H:i:s'),
                'toldBefore' => $now->modify('-' . self::AGAIN_AFTER_DAYS . ' days')->format('Y-m-d H:i:s'),
            ],
        );

        $offers = [];

        foreach ($rows as $row) {
            $offers[$row['reader_id']][] = new WishlistOfferToTell(
                listingId: $row['listing_id'],
                puzzleId: $row['puzzle_id'],
                sellerId: $row['seller_id'],
                zone: TimezoneIdentifier::daysOf($row['timezone'], $row['country']),
            );
        }

        return $offers;
    }
}
