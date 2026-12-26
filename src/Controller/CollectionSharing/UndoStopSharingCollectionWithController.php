<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CollectionSharing;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\PutCollectionViewerBack;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Results\CollectionViewerOverview;
use SpeedPuzzling\Web\Services\PeopleListResponder;
use SpeedPuzzling\Web\Services\PeopleWords;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CollectionLevel;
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
 * Undo in the message after somebody left "Who can see <collection>" (docs/features/undo.md).
 */
final class UndoStopSharingCollectionWithController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetCollectionViewers $getCollectionViewers,
        readonly private MessageBusInterface $messageBus,
        readonly private PeopleWords $words,
        readonly private PeopleListResponder $responder,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CollectionNotFound
     * @throws PlayerNotFound
     */
    #[Route(
        path: '/{_locale}/who-can-see-collection/{collectionId}/{playerId}/remove/undo',
        name: 'collection_sharing_remove_undo',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId, string $playerId): Response
    {
        if ($this->isCsrfTokenValid(CollectionSharingController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $owner = $this->retrieveLoggedUserProfile->getProfile();

        if ($owner === null || UndoOffer::isFor($request, $owner->playerId) === false) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $sharedCollectionId = $collectionId === CollectionSharingController::MAIN ? null : $collectionId;

        try {
            $this->messageBus->dispatch(new PutCollectionViewerBack(
                ownerId: $owner->playerId,
                collectionId: $sharedCollectionId,
                viewerId: $playerId,
                level: CollectionLevel::tryFrom($request->request->getString('level')) ?? CollectionLevel::See,
                addedAt: UndoneAt::tryFrom($request->request->getString('addedAt')) ?? $this->clock->now(),
            ));
        } catch (CanNotBePutBack) {
            return new Response(status: Response::HTTP_CONFLICT);
        }

        $viewers = $this->getCollectionViewers->of($owner->playerId, $sharedCollectionId);
        $person = array_find($viewers, static fn (CollectionViewerOverview $viewer): bool => $viewer->playerId === strtolower($playerId));
        $message = $this->words->backOnList($person === null ? null : $this->words->onList($person->playerName, $person->playerCode, $person->isPrivate));

        if ($this->responder->isAskedFor($request)) {
            return $this->responder->answer(PeopleList::Collection, $playerId, true, count($viewers), $message);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('collection_sharing', ['collectionId' => $collectionId]);
    }
}
