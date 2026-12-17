<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventCollection;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * All the puzzles people bring to an event or a series (docs/features/collections/event-collections.md): "See all" of the
 * section on its page. A collection that is turned off, not for this viewer or not there is the same 404.
 */
final class EventCollectionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'event_collection';

    // Divisible by the 1, 2 and 3 columns of the grid, so a step never leaves a gap
    private const int PER_STEP = 60;
    private const int FURTHEST = 100_000;
    private const string FRAME = 'event-collection-from-';

    public function __construct(
        private readonly EventCollectionAccess $eventCollectionAccess,
        private readonly GetEventCollectionPuzzles $getEventCollectionPuzzles,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-na-akci/{collectionId}',
            'en' => '/en/event-puzzles/{collectionId}',
            'es' => '/es/puzzles-del-evento/{collectionId}',
            'ja' => '/ja/event-puzzles/{collectionId}',
            'fr' => '/fr/puzzles-evenement/{collectionId}',
            'de' => '/de/event-puzzles/{collectionId}',
        ],
        name: 'event_collection',
        requirements: ['collectionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $collection = $this->eventCollectionAccess->get($collectionId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
        $from = min(self::FURTHEST, max(0, $request->query->getInt('from')));
        $puzzles = $this->getEventCollectionPuzzles->newest($collection, self::PER_STEP, offset: $from);
        // "Show more" asks for the next step alone (a Turbo Frame); without JavaScript the same address is a page
        $isStep = $from > 0 && $request->headers->get('Turbo-Frame') === self::FRAME . $from;

        if ($from > 0 && $puzzles->puzzles === [] && $isStep === false) {
            return $this->redirectToRoute('event_collection', ['collectionId' => $collection->collectionId]);
        }

        return $this->render($isStep ? 'event_collection/_step.html.twig' : 'event_collection/page.html.twig', [
            'collection' => $collection,
            'puzzles' => $puzzles,
            'from' => $from,
            'next_from' => $from + self::PER_STEP,
            'frame' => self::FRAME,
        ]);
    }
}
