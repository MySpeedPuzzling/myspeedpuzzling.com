<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CollectionSharing;

use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionViewersLimitReached;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\FormData\ShareCollectionFormData;
use SpeedPuzzling\Web\FormType\ShareCollectionFormType;
use SpeedPuzzling\Web\Message\ShareCollectionWith;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CollectionViewerOverview;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Who can see <collection>": the people a collection "Only people I choose" is shared with
 * (docs/features/collections/home-collection/sharing.md). `{collectionId}` is a custom collection of the signed-in
 * player or `main` for their main collection. Adding people to a custom collection needs a membership, like the
 * collection itself; the main collection is everybody's. Removing never needs one.
 */
final class CollectionSharingController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'collection-sharing';
    public const string MAIN = 'main';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionRepository $collectionRepository,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private GetFavoritePlayers $getFavoritePlayers,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: '/{_locale}/who-can-see-collection/{collectionId}',
        name: 'collection_sharing',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $owner = $this->retrieveLoggedUserProfile->getProfile();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $sharing = $this->sharingOf($owner, $collectionId);

        $data = new ShareCollectionFormData();
        $form = $this->createForm(ShareCollectionFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $sharing['can_add'] === false) {
            $this->addFlash('warning', $this->translator->trans('collection_sharing.members_only'));

            return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                foreach ($data->players as $playerId) {
                    $this->messageBus->dispatch(new ShareCollectionWith($owner->playerId, $sharing['collection_id'], $playerId));
                }

                $this->addFlash('success', $this->translator->trans('collection_sharing.added'));
            } catch (HandlerFailedException $exception) {
                if (!$exception->getPrevious() instanceof CollectionViewersLimitReached) {
                    throw $exception;
                }

                $this->addFlash('warning', $this->translator->trans('collection_sharing.limit_reached', [
                    '%limit%' => CollectionViewer::MAX_PER_COLLECTION,
                ]));
            }

            return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
        }

        $viewers = $this->getCollectionViewers->of($owner->playerId, $sharing['collection_id']);
        $chosenIds = array_map(static fn (CollectionViewerOverview $viewer): string => $viewer->playerId, $viewers);

        return $this->render('collection_sharing/page.html.twig', [
            'page_notice_first' => $owner->isPrivateProfile,
            'owner' => $owner,
            'route_collection_id' => $collectionId,
            'collection_id' => $sharing['collection_id'],
            'collection_name' => $sharing['name'],
            'visibility' => $sharing['visibility'],
            'can_add' => $sharing['can_add'],
            'viewers' => $viewers,
            'limit' => CollectionViewer::MAX_PER_COLLECTION,
            'limit_reached' => count($viewers) >= CollectionViewer::MAX_PER_COLLECTION,
            // Favourites one tap away - only while there is room and the owner may add
            'suggestions' => $sharing['can_add'] && count($viewers) < CollectionViewer::MAX_PER_COLLECTION
                ? array_values(array_filter(
                    $this->getFavoritePlayers->forPlayerId($owner->playerId),
                    static fn (PlayerIdentification $favorite): bool => in_array($favorite->playerId, $chosenIds, true) === false,
                ))
                : [],
            'form' => $form,
        ]);
    }

    /**
     * @return array{collection_id: null|string, name: string, visibility: CollectionVisibility, can_add: bool}
     *
     * @throws CollectionNotFound
     */
    private function sharingOf(PlayerProfile $owner, string $collectionId): array
    {
        if ($collectionId === self::MAIN) {
            return [
                'collection_id' => null,
                'name' => $this->translator->trans('collections.system_name'),
                'visibility' => $owner->puzzleCollectionVisibility,
                'can_add' => true,
            ];
        }

        $collection = $this->collectionRepository->get($collectionId);

        // Somebody else's collection is not there
        if ($collection->player->id->toString() !== $owner->playerId) {
            throw new CollectionNotFound();
        }

        return [
            'collection_id' => $collection->id->toString(),
            'name' => $collection->name,
            'visibility' => $collection->visibility,
            'can_add' => $owner->activeMembership,
        ];
    }
}
