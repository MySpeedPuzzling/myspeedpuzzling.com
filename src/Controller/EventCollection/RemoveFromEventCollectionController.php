<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventCollection;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\EventCollectionEntryNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Message\RemoveEventCollectionEntry;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Takes a puzzle off an event's collection by its entry - one's own, or any of them for the event's team
 * (RemoveEventCollectionEntryHandler decides; everything else is a 404). The adding page gets its one row back as a stream.
 */
final class RemoveFromEventCollectionController extends AbstractController
{
    public function __construct(
        private readonly EventCollectionAccess $eventCollectionAccess,
        private readonly GetEventCollectionPuzzles $getEventCollectionPuzzles,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/event-puzzle/{entryId}/remove',
        name: 'event_collection_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'entryId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $entryId): Response
    {
        if ($this->isCsrfTokenValid(EventCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $collectionId = $this->getEventCollectionPuzzles->collectionIdOf($entryId) ?? throw new EventCollectionEntryNotFound();

        $this->messageBus->dispatch(new RemoveEventCollectionEntry($player->playerId, $entryId));

        try {
            $collection = $this->eventCollectionAccess->get($collectionId, $player->playerId);
        } catch (EventCollectionNotFound) {
            // One's own puzzle comes off also a list that is not theirs to see any more
            $collection = null;
        }

        $puzzleId = $request->request->getString('row');

        if ($collection !== null && $puzzleId !== '' && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('event_collection/_row_stream.html.twig', [
                'collection' => $collection,
                'puzzle_id' => strtolower($puzzleId),
                'entry_id' => null,
                'own_count' => count($this->getEventCollectionPuzzles->ownPuzzles($collection)),
                'refusal' => null,
                'search' => '',
            ]);
        }

        $this->addFlash('success', $this->translator->trans('event_collection.removed'));
        $return = ReturnUrl::tryFrom($request->request->getString('return'));

        return $this->redirect(
            $return !== null && $collection !== null ? (string) $return : ($collection !== null ? $this->generateUrl('event_collection', ['collectionId' => $collectionId]) : $this->generateUrl('events')),
            Response::HTTP_SEE_OTHER,
        );
    }
}
