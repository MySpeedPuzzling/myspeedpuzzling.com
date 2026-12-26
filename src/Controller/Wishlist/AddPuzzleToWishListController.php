<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Wishlist;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\WholeBox;
use SpeedPuzzling\Web\Services\WishlistChangeResponder;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Message\AddPuzzleToWishList;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetWishListItems;
use SpeedPuzzling\Web\Repository\WishListItemRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleToggle;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class AddPuzzleToWishListController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetWishListItems $getWishListItems,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private WishlistChangeResponder $responder,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private WholeBox $wholeBox,
        readonly private WishListItemRepository $wishListItemRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/wishlist/{puzzleId}/pridat',
            'en' => '/en/wishlist/{puzzleId}/add',
            'es' => '/es/wishlist/{puzzleId}/agregar',
            'ja' => '/ja/wishlist/{puzzleId}/add',
            'fr' => '/fr/wishlist/{puzzleId}/ajouter',
            'de' => '/de/wishlist/{puzzleId}/hinzufuegen',
        ],
        name: 'wishlist_add',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $puzzleId,
    ): Response {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        // Handle POST - add to wishlist
        if ($request->isMethod('POST')) {
            $removeOnCollectionAdd = $request->request->getBoolean('removeOnCollectionAdd', false);

            $toggle = PuzzleToggle::sentBy($request);
            // Wished for already (another tab): this tap adds nothing, so there is nothing its Undo could take back
            $isNew = $toggle === PuzzleToggle::Tap && $this->wishOf($loggedPlayer->playerId, $puzzleId) === null;
            $message = $this->translator->trans('wish_list.add.success');
            $boxId = $request->request->getString('box');
            $box = $boxId === '' ? null : WholeBox::chosen($this->wholeBox->offeredWith($puzzleId), $boxId);

            if ($box === null) {
                $this->messageBus->dispatch(new AddPuzzleToWishList(
                    playerId: $loggedPlayer->playerId,
                    puzzleId: $puzzleId,
                    removeOnCollectionAdd: $removeOnCollectionAdd,
                ));
            } else {
                $added = $this->wholeBox->addToWishlist($loggedPlayer->playerId, $box, $removeOnCollectionAdd);
                $message = $this->translator->trans('wish_list.add.box_success', ['%count%' => $added->count()]);
            }

            $context = $request->request->getString('context', 'detail');

            // Check if this is a Turbo request. A page of its own ("page") goes on to the puzzle: with a stream it would stay
            // and offer the same once more
            if ($context !== 'page' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $wish = $isNew ? $this->wishOf($loggedPlayer->playerId, $puzzleId) : null;

                return $this->responder->answer(
                    $request,
                    $loggedPlayer->playerId,
                    $puzzleId,
                    $message,
                    $wish === null ? null : new UndoOffer(
                        $this->generateUrl('remove_puzzle_from_wish_list', ['puzzleId' => $puzzleId]),
                        $loggedPlayer->playerId,
                        ['toggle' => PuzzleToggle::Undo->value, 'wishId' => $wish->id->toString()],
                        toggle: 'wish',
                    ),
                );
            }

            // Non-Turbo request: redirect with flash message
            $this->addFlash('success', $message);

            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
        }

        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $isInWishlist = $this->getWishListItems->isPuzzleInWishList($loggedPlayer->playerId, $puzzleId);
        $boxes = $this->wholeBox->offeredWith($puzzleId);

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('wishlist/modal.html.twig', [
                'puzzle' => $puzzle,
                'is_in_wishlist' => $isInWishlist,
                'boxes' => $boxes,
            ]);
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('wishlist/add_item.html.twig', [
            'puzzle' => $puzzle,
            'is_in_wishlist' => $isInWishlist,
            'boxes' => $boxes,
        ]);
    }

    /**
     * @phpstan-impure asked before the add and after it
     */
    private function wishOf(string $playerId, string $puzzleId): null|WishListItem
    {
        return $this->wishListItemRepository->findByPlayerIdAndPuzzleId($playerId, $puzzleId);
    }
}
