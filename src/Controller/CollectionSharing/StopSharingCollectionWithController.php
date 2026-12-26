<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CollectionSharing;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopSharingCollectionWith;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Results\CollectionViewerOverview;
use SpeedPuzzling\Web\Services\PeopleListResponder;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PeopleList;
use SpeedPuzzling\Web\Value\UndoneAt;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Remove on "Who can see <collection>". Works without a membership too - taking visibility away must never be locked.
 * At once, with Undo where they may come back (docs/features/undo.md).
 */
final class StopSharingCollectionWithController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionRepository $collectionRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private PeopleWhoComeBack $peopleWhoComeBack,
        readonly private PeopleWords $words,
        readonly private PeopleListResponder $responder,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     */
    #[Route(
        path: '/{_locale}/who-can-see-collection/{collectionId}/{playerId}/remove',
        name: 'collection_sharing_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $playerId): Response
    {
        if ($this->isCsrfTokenValid(CollectionSharingController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $owner = $this->retrieveLoggedUserProfile->getProfile();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $sharedCollectionId = null;

        if ($collectionId !== CollectionSharingController::MAIN) {
            $collection = $this->collectionRepository->get($collectionId);

            if ($collection->player->id->toString() !== $owner->playerId) {
                throw new CollectionNotFound();
            }

            $sharedCollectionId = $collection->id->toString();
        }

        $viewers = $this->getCollectionViewers->of($owner->playerId, $sharedCollectionId);
        $person = array_find($viewers, static fn (CollectionViewerOverview $viewer): bool => $viewer->playerId === strtolower($playerId));

        $this->messageBus->dispatch(new StopSharingCollectionWith($owner->playerId, $sharedCollectionId, $playerId));

        $message = $this->words->leftList($person === null ? null : $this->words->onList($person->playerName, $person->playerCode, $person->isPrivate));
        $undo = $person?->addedAt === null || $this->peopleWhoComeBack->toCollection($owner->playerId, $sharedCollectionId, $person->playerId) === false
            ? null
            : new UndoOffer(
                $this->generateUrl('collection_sharing_remove_undo', ['collectionId' => $collectionId, 'playerId' => $person->playerId]),
                $owner->playerId,
                [
                    '_token' => $request->request->getString('_token'),
                    'addedAt' => $person->addedAt->format(UndoneAt::FORMAT),
                    'level' => $person->level->value,
                ],
            );

        // At the limit the page had no form to add anybody: it is opened again, now there is room
        if ($this->responder->isAskedFor($request) && count($viewers) < CollectionViewer::MAX_PER_COLLECTION) {
            return $this->responder->answer(PeopleList::Collection, $playerId, false, count($viewers) - ($person === null ? 0 : 1), $message, $undo);
        }

        $undo === null ? $this->addFlash('success', $message) : $this->addFlash(UndoOffer::FLASH, $undo->flash($message));

        return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
    }
}
