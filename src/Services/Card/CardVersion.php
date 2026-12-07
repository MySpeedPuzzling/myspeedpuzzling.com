<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Card;

/**
 * What a preview card shows, as a short hash (the ResultImageVersion pattern, docs/features/galleries.md §5.3): the
 * card is kept (CardCache) and linked (the page's og:image) under it, so a reset link, a rename, other photos or other
 * counts get a card - and a URL - of their own at once, never the one kept from before. Nothing in it depends on who
 * looks: the card is the same for everybody.
 */
final class CardVersion
{
    /**
     * Bump when the cards are drawn differently - every card is then drawn again
     */
    public const int DRAWING = 1;

    public const int LENGTH = 16;

    /**
     * @param string $subject what the card is the card of, as it is shared: a gallery's share token (a reset link is a
     *        new card), an event's id
     * @param null|string $ownerName the display name drawn ("by …", PlayerDisplayName::of())
     * @param null|string $locale the language the card is drawn in (the owner's, English when null)
     * @param list<string> $photoPaths the photos drawn, cover first - only the first PhotoCollageCard::MAX_PHOTOS count
     * @param list<int> $counts the figures drawn (photos, puzzles, pieces…)
     */
    public static function of(string $subject, null|string $title, null|string $ownerName, null|string $locale, array $photoPaths, array $counts): string
    {
        $shown = [
            self::DRAWING,
            $subject,
            $title,
            $ownerName,
            $locale,
            array_slice($photoPaths, 0, PhotoCollageCard::MAX_PHOTOS),
            $counts,
        ];

        return substr(hash('xxh128', json_encode($shown, JSON_THROW_ON_ERROR)), 0, self::LENGTH);
    }

    /**
     * The shape of(): a URL's `{version}` that is not one is no card
     */
    public static function looksValid(string $version): bool
    {
        return preg_match('/^[0-9a-f]{' . self::LENGTH . '}$/D', $version) === 1;
    }
}
