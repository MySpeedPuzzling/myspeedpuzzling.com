<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Unlisted;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UnlistedPuzzle;
use SpeedPuzzling\Web\FormData\UnlistedCatalogueProposalFormData;
use SpeedPuzzling\Web\Query\GetImportPuzzleScreen;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\ImportCataloguePuzzle;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EanList;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * What the pages of "Only a puzzle" ask and remember (docs/features/data-import/unlisted-puzzles.md "Added by hand"). Like
 * UnlistedPuzzlePage it takes no player id: the signed-in player is resolved inside.
 *
 * The typed name goes from the search to the form in the session, never in an address: it may be the name of a private puzzle.
 */
readonly final class OnlyAPuzzlePage
{
    public const string CSRF_TOKEN_ID = 'only_a_puzzle';
    /** `?who=me`, the rare answer to "Who can see it?": anything else in the address is Everybody */
    public const string ONLY_ME = 'me';
    /** `?for=offer`, "Offer a puzzle": the same search and the same form for everybody, on the way to the offer of the puzzle */
    public const string OFFER = 'offer';
    /** The puzzle just kept for the player alone: the list shows it first and says so, once */
    public const string SAVED_FLASH = 'only_a_puzzle.saved';
    /** What the page is called when Back asks for its search again (RequestedKeptRows) */
    public const string KEPT_AS = 'only-a-puzzle';
    private const string TYPED_KEY = 'only_a_puzzle.typed';

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetImportPuzzleScreen $getImportPuzzleScreen,
        private UnlistedPuzzleMatcher $matcher,
        private PlayerRepository $playerRepository,
        private RequestStack $requestStack,
        private ClockInterface $clock,
    ) {
    }

    public function signedInId(): string
    {
        return $this->retrieveLoggedUserProfile->getProfile()->playerId ?? throw new AccessDeniedException();
    }

    public function isOnlyForMe(): bool
    {
        // An offer is for others: a puzzle only its player sees cannot have one
        return $this->isForAnOffer() === false && $this->requestStack->getCurrentRequest()?->query->getString('who') === self::ONLY_ME;
    }

    public function isForAnOffer(): bool
    {
        return $this->requestStack->getCurrentRequest()?->query->getString('for') === self::OFFER;
    }

    /**
     * Offers are for members
     */
    public function mayOffer(): bool
    {
        return $this->retrieveLoggedUserProfile->getProfile()->activeMembership ?? false;
    }

    /**
     * @return list<ImportCataloguePuzzle>
     */
    public function search(string $typed): array
    {
        return GetImportPuzzleScreen::isSearchable($typed) ? $this->getImportPuzzleScreen->search($this->signedInId(), $typed, null) : [];
    }

    /**
     * "Is it one of these?" once more, before a new puzzle for everybody is made: the brand, the pieces and the barcode are
     * known only now. The exact rules alone - puzzles with a similar name were on the search page a moment ago.
     *
     * @return list<ImportCataloguePuzzle>
     */
    public function alreadyThere(UnlistedCatalogueProposalFormData $data): array
    {
        $signedInId = $this->signedInId();
        // Only what the rules read of it: never saved
        $asTyped = new UnlistedPuzzle(Uuid::uuid7(), $this->playerRepository->get($signedInId), '', trim((string) $data->name), $this->clock->now());
        $asTyped->brandText = trim((string) $data->brand);
        $asTyped->piecesCount = $data->piecesCount;
        $asTyped->eans = EanList::fromInputs([$data->ean])->codes();

        $said = $this->matcher->exact([$asTyped], $signedInId, $this->clock->now())[$asTyped->id->toString()];
        $puzzles = [];

        foreach ($said['candidates'] as $candidate) {
            $offered = $this->getImportPuzzleScreen->offered($signedInId, $candidate['puzzleId'], $data->piecesCount, $said['manufacturerId']);

            if ($offered !== null) {
                $puzzles[] = $offered;
            }
        }

        return $puzzles;
    }

    public function rememberTyped(string $typed): void
    {
        $this->requestStack->getSession()->set(self::TYPED_KEY, $typed);
    }

    public function typed(): string
    {
        $typed = $this->requestStack->getSession()->get(self::TYPED_KEY);

        return is_string($typed) ? $typed : '';
    }

    public function forgetTyped(): void
    {
        $this->requestStack->getSession()->remove(self::TYPED_KEY);
    }
}
