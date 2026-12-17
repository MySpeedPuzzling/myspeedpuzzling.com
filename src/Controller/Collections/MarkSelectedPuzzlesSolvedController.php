<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Collections;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Message\SettleToDoPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Services\CollectionSelectionResponder;
use SpeedPuzzling\Web\Services\MarkSelectedPuzzlesSolved;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use SpeedPuzzling\Web\Value\CollectionSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Mark as solved…" for the puzzles selected on one of the owner's collection pages (members, like the selection bar -
 * docs/features/collections/bulk-actions.md "Mark as solved"): a relax result each, one shared "When?", puzzles already
 * solved left as they are. The cards' solved state changes, so the answer loads the page again with the message.
 */
final class MarkSelectedPuzzlesSolvedController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private MarkSelectedPuzzlesSolved $markSelectedPuzzlesSolved,
        readonly private CollectionSelectionResponder $responder,
        readonly private TranslatorInterface $translator,
        readonly private MessageBusInterface $messageBus,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/vybrane/oznacit-slozene',
            'en' => '/en/collections/{collectionId}/selected/mark-solved',
            'es' => '/es/colecciones/{collectionId}/seleccionados/marcar-resueltos',
            'ja' => '/ja/collections/{collectionId}/selected/mark-solved',
            'fr' => '/fr/collections/{collectionId}/selection/marquer-resolus',
            'de' => '/de/sammlungen/{collectionId}/auswahl/als-geloest',
        ],
        name: 'collection_selected_mark_solved',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        if ($player->activeMembership === false) {
            throw $this->createAccessDeniedException();
        }

        $selection = CollectionSelection::fromRequest(
            $request,
            $collectionId,
            $this->getPlayerCollections->byPlayerId($player->playerId, true),
            $this->translator->trans('collections.system_name'),
        );

        if ($selection === null) {
            throw new CollectionNotFound();
        }

        $attempt = $this->markSelectedPuzzlesSolved->attempt($request, $player, $selection->puzzleIds);

        if ($attempt->isDone() && $attempt->outcome !== null && $attempt->toast !== null) {
            $this->finishOnThisList($player->playerId, $selection);

            return $this->responder->respond(
                request: $request,
                selection: $selection,
                playerId: $player->playerId,
                // The toast already says what was already solved - the responder adds nothing
                outcome: new SelectedPuzzlesOutcome(changed: $attempt->outcome->changed),
                toast: $attempt->toast,
                removeCards: false,
                refreshPage: true,
            );
        }

        $response = $this->render('puzzle_selection/mark_solved_modal.html.twig', [
            'selection' => $selection,
            'attempt' => $attempt,
            'action_url' => $this->generateUrl('collection_selected_mark_solved', ['collectionId' => $selection->routeCollectionId()]),
        ]);

        if ($attempt->error !== null) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $response;
    }

    /**
     * The page of a To do list loads again right away: what was just solved must be in its Done section by then, not when
     * the queued SettleToDoItems comes to it. The results are saved already - a failure here is only logged, the queued
     * message does the same work a moment later.
     */
    private function finishOnThisList(string $playerId, CollectionSelection $selection): void
    {
        if ($selection->type?->finishesWhenSolved() !== true) {
            return;
        }

        try {
            $this->messageBus->dispatch(new SettleToDoPuzzles($playerId, $selection->puzzleIds));
        } catch (\Throwable $exception) {
            $this->logger->warning('The puzzles just marked as solved could not be finished on the To do list at once', [
                'exception' => $exception,
                'collectionId' => $selection->collectionId,
            ]);
        }
    }
}
