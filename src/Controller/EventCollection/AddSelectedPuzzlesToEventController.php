<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventCollection;

use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Exceptions\EventCollectionEntriesLimitReached;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotOpen;
use SpeedPuzzling\Web\Message\AddPuzzlesToEventCollection;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Add to event…" for the puzzles ticked on a page of the player's own collection
 * (docs/features/collections/event-collections.md "Adding", docs/features/collections/bulk-actions.md): pick the event, one
 * batch. Free for everybody. The collection itself does not change - the puzzles are only named at the event.
 */
final class AddSelectedPuzzlesToEventController extends AbstractController
{
    public function __construct(
        private readonly EventCollectionAccess $eventCollectionAccess,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly CollectionRepository $collectionRepository,
    ) {
    }

    #[Route(
        path: '/{_locale}/selected-puzzles/add-to-event',
        name: 'selected_puzzles_add_to_event',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        // The page it comes from: a list of puzzles the player wishes for, waits for or gave away takes no part in an
        // event (CollectionType::mayBeAtHand()) - the bar does not offer it there
        $from = $request->query->getString('from');

        if (Uuid::isValid($from)) {
            try {
                $source = $this->collectionRepository->get($from);

                if ($source->player->id->toString() === $player->playerId && $source->type->mayBeAtHand() === false) {
                    throw $this->createAccessDeniedException();
                }
            } catch (CollectionNotFound) {
                // Deleted meanwhile - nothing to refuse
            }
        }
        $selection = PuzzleSelection::fromRequest($request);
        // The event the player came from (the adding page's "From my collection"), picked for them
        $preselected = $request->request->getString('eventCollection', $request->query->getString('event_collection'));
        $collections = $this->eventCollectionAccess->addableBy($player->playerId, $preselected !== '' ? $preselected : null);
        $chosen = array_find($collections, static fn (EventCollectionView $collection): bool => $collection->collectionId === strtolower($preselected));
        $error = null;

        if ($request->request->getBoolean('confirmed') && $selection->puzzleIds !== []) {
            if ($this->isCsrfTokenValid(PuzzleSelection::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            if ($chosen === null) {
                $error = $this->translator->trans('event_collection.selected.choose');
            } else {
                try {
                    $outcome = $this->messageBus
                        ->dispatch(new AddPuzzlesToEventCollection($player->playerId, $chosen->collectionId, $selection->puzzleIds))
                        ->last(HandledStamp::class)
                        ?->getResult();
                    assert($outcome instanceof SelectedPuzzlesOutcome);

                    return $this->done($request, $chosen, $outcome);
                } catch (HandlerFailedException $exception) {
                    $error = match (true) {
                        $exception->getPrevious() instanceof EventCollectionEntriesLimitReached => $this->translator->trans('event_collection.add.limit', ['%count%' => EventCollectionEntry::MAX_PER_PERSON]),
                        $exception->getPrevious() instanceof EventCollectionNotOpen => $this->translator->trans('event_collection.add.closed'),
                        default => throw $exception,
                    };
                }
            }
        }

        return $this->render('event_collection/selected_modal.html.twig', [
            'selection' => $selection,
            'collections' => $collections,
            'chosen_id' => $chosen->collectionId ?? (count($collections) === 1 ? $collections[0]->collectionId : null),
            'error' => $error,
            'is_private' => $player->isPrivateProfile,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function done(Request $request, EventCollectionView $collection, SelectedPuzzlesOutcome $outcome): Response
    {
        $message = $this->translator->trans('event_collection.selected.added', [
            '%count%' => $outcome->changed,
            '%event%' => $collection->home->displayName(),
        ]);

        if ($outcome->alreadyThere > 0) {
            $message .= ' ' . $this->translator->trans('event_collection.selected.already', ['%count%' => $outcome->alreadyThere]);
        }

        // A secret puzzle and one that is gone are the same line
        if ($outcome->skipped > 0) {
            $message .= ' ' . $this->translator->trans('event_collection.selected.skipped', ['%count%' => $outcome->skipped]);
        }

        $url = $this->generateUrl('event_collection', ['collectionId' => $collection->collectionId]);

        if ($request->headers->get('Turbo-Frame') !== 'modal-frame') {
            $this->addFlash('success', $message);

            return $this->redirect($url, Response::HTTP_SEE_OTHER);
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return $this->render('event_collection/_selected_stream.html.twig', ['message' => $message, 'url' => $url]);
    }
}
