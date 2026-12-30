<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Messaging;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Query\GetOfferedBoxes;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\ChatOffer;

/**
 * What people write about when it is an offer of a whole box (docs/features/multi-box/README.md "Around an offer of a box"):
 * the box by the name the seller gave it, never its first puzzle. Whoever may not see one of its puzzles reads "Secret
 * puzzle"; the offer's seller always reads their own. Once the offer is gone, a chat knows the name and the first puzzle only.
 *
 * A page without a box asks no statement more than before.
 */
readonly final class OffersInChats
{
    public function __construct(
        private GetOfferedBoxes $getOfferedBoxes,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<ChatOffer> $offers by whatever the caller knows them by
     * @param null|string $readerId null = what not everybody may see
     * @return array<array-key, true> those not to be named to this reader
     */
    public function secretAmong(array $offers, null|string $readerId): array
    {
        $offers = array_filter($offers, static fn (ChatOffer $offer): bool => $offer->puzzleId !== null && $offer->isReaders === false);
        $inBoxes = $this->getOfferedBoxes->otherPuzzleIds(self::idsOfBoxes($offers));
        $puzzles = array_map(
            static fn (ChatOffer $offer): array => array_filter([$offer->puzzleId, ...$inBoxes[$offer->offerId ?? ''] ?? []], is_string(...)),
            $offers,
        );

        if ($puzzles === []) {
            return [];
        }

        $hidden = $this->secretPuzzleAccess->hiddenFromPlayerAmong(array_merge(...array_values($puzzles)), $readerId);

        return array_fill_keys(
            array_keys(array_filter($puzzles, static fn (array $ids): bool => array_any($ids, static fn (string $id): bool => isset($hidden[$id])))),
            true,
        );
    }

    /**
     * @param array<ChatOffer> $offers
     * @return array<array-key, OfferedBox> only those of a whole box, by the same keys
     */
    public function boxesAmong(array $offers): array
    {
        $boxes = $this->getOfferedBoxes->ofOffers(self::idsOfBoxes($offers));
        $ofOffers = [];

        foreach ($offers as $key => $offer) {
            if ($offer->boxName !== null) {
                $ofOffers[$key] = $boxes[$offer->offerId ?? ''] ?? new OfferedBox($offer->boxName, []);
            }
        }

        return $ofOffers;
    }

    /**
     * The box a line from the site is about ("reserved for you"). Both sides and every device read the same line, so nobody
     * gets it while one of its puzzles is not out, as with an offer of one puzzle: the line is then only words.
     */
    public function inLine(ChatOffer $offer): null|OfferedBox
    {
        if ($offer->boxName === null || $this->getOfferedBoxes->hidesOne($offer)) {
            return null;
        }

        return $this->boxesAmong([$offer])[0] ?? null;
    }

    /**
     * The one picture over what its seller can do with an offer, none while it is kept secret
     */
    public function pictureOf(SellSwapListItem $offer): null|string
    {
        if ($offer->boxName !== null) {
            return $this->boxesAmong([new ChatOffer($offer->id->toString(), null, $offer->boxName)])[0]->picture();
        }

        return $offer->puzzle->isImageHiddenAt($this->clock->now()) ? null : $offer->puzzle->image;
    }

    /**
     * @param array<ChatOffer> $offers
     * @return list<string>
     */
    private static function idsOfBoxes(array $offers): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (ChatOffer $offer): null|string => $offer->boxName === null ? null : $offer->offerId, $offers),
            is_string(...),
        )));
    }
}
