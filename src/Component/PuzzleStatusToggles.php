<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Query\GetSolveXpDisplayInfo;
use SpeedPuzzling\Web\Results\PuzzleCollectionOverview;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeBox;
use SpeedPuzzling\Web\Value\BareCollectionItem;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * The puzzle page's four round switches - solved, wishlist, collection, sell or lend (docs/features/puzzle-page.md "The four
 * switches"). The page hands over what it has read; a Turbo Stream that draws them anew knows the statuses only and lets the
 * component read the rest. Nothing for a guest: their page is the same for everybody.
 */
#[AsTwigComponent]
final class PuzzleStatusToggles
{
    public string $puzzleId = '';

    /** For the question before it leaves a list */
    public null|string $puzzleName = null;

    public null|UserPuzzleStatuses $statuses = null;

    /** @var null|list<PuzzleCollectionOverview> */
    public null|array $collections = null;

    public null|int $solveCount = null;

    /** Its box holds other puzzles too: "Just this / the whole box" stays a question (WholeBox) */
    public null|bool $isInSharedBox = null;

    public bool $visible = false;

    public bool $isMember = false;

    /** One tap takes it out of the collection: nothing is lost with it (BareCollectionItem) */
    public bool $goesAtOnce = false;

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleCollections $getPuzzleCollections,
        readonly private GetSolveXpDisplayInfo $getSolveXpDisplayInfo,
        readonly private WholeBox $wholeBox,
    ) {
    }

    #[PostMount]
    public function load(): void
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $this->statuses === null || $this->puzzleId === '') {
            return;
        }

        $this->visible = true;
        $this->isMember = $player->activeMembership;
        $this->collections ??= $this->getPuzzleCollections->byPlayerAndPuzzle($player->playerId, $this->puzzleId);
        $this->solveCount ??= $this->getSolveXpDisplayInfo->countPlayerSolvesOfPuzzle($player->playerId, $this->puzzleId);
        $this->isInSharedBox ??= $this->wholeBox->offeredWith($this->puzzleId) !== [];

        $owned = array_find($this->collections, static fn (PuzzleCollectionOverview $item): bool => $item->isOwned);
        $this->goesAtOnce = $owned !== null && BareCollectionItem::goesAtOnce(
            openItems: count($this->collections),
            isOwned: true,
            isBare: $owned->isBare,
            isForSale: in_array($this->puzzleId, $this->statuses->sellSwap, true),
            isLent: $this->statuses->isLent($this->puzzleId),
        );
    }
}
