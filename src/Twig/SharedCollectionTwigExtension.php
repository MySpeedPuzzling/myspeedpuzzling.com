<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetWhoAddedPuzzles;
use SpeedPuzzling\Web\Results\WhoAddedPuzzle;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `who_added_own_puzzle(item_id)` - "Added by …" of a single card the owner's action put on the page again (lending,
 * the wishlist, a listing…): a dozen streams render one, and the page's own list is not at hand there. Asked only for a
 * puzzle somebody else added (templates/_puzzle_library_item.html.twig); null for anybody else's item.
 */
final class SharedCollectionTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private GetWhoAddedPuzzles $getWhoAddedPuzzles,
        readonly private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('who_added_own_puzzle', function (string $itemId): null|WhoAddedPuzzle {
                $viewerId = $this->collectionAccess->viewerId();

                return $viewerId === null ? null : $this->getWhoAddedPuzzles->ofOwnItem($itemId, $viewerId);
            }),
        ];
    }
}
