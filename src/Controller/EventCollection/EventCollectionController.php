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

    private const int PER_STEP = 60;
    // Nobody scrolls through more - and an address can not ask for everything at once
    private const int MAX_SHOWN = 3000;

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
        $shown = min(self::MAX_SHOWN, max(self::PER_STEP, (int) $request->query->get('show', '0')));

        return $this->render('event_collection/page.html.twig', [
            'collection' => $collection,
            'puzzles' => $this->getEventCollectionPuzzles->newest($collection, $shown),
            'next_shown' => min(self::MAX_SHOWN, $shown + self::PER_STEP),
        ]);
    }
}
