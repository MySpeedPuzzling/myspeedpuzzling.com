<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Message\WithdrawPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\PuzzleBoxes\WaitingBoxChanges;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Take it back" in the window "Suggest a change" of a box - the player's own waiting suggestion, as a whole.
 */
final class TakeBackBoxChangeController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'take-back-box-change';

    public function __construct(
        private readonly GetPuzzleBoxes $getPuzzleBoxes,
        private readonly WaitingBoxChanges $waitingBoxChanges,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/krabice/{boxId}/navrhnout-zmenu/{changeRequestId}/vzit-zpet',
            'en' => '/en/box/{boxId}/suggest-change/{changeRequestId}/take-back',
            'es' => '/es/caja/{boxId}/sugerir-cambio/{changeRequestId}/retirar',
            'ja' => '/ja/box/{boxId}/suggest-change/{changeRequestId}/take-back',
            'fr' => '/fr/boite/{boxId}/suggerer-modification/{changeRequestId}/retirer',
            'de' => '/de/schachtel/{boxId}/aenderung-vorschlagen/{changeRequestId}/zurueckziehen',
        ],
        name: 'puzzle_box_suggestion_take_back',
        requirements: ['boxId' => Requirement::UUID, 'changeRequestId' => Requirement::UUID],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $boxId, string $changeRequestId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        if ($this->getPuzzleBoxes->byId($boxId) === null) {
            throw $this->createNotFoundException();
        }

        $before = $this->waitingBoxChanges->of($boxId, $profile->playerId);
        $message = 'puzzle_report.waiting.taken_back';
        $type = 'success';

        try {
            $this->messageBus->dispatch(new WithdrawPuzzleBoxChangeRequest($changeRequestId, $profile->playerId));
        } catch (PuzzleBoxChangeRequestAlreadyDecided) {
            $message = 'puzzle_report.waiting.decided_meanwhile';
            $type = 'info';
        }

        // Where only the list stood the form comes back: that is a new window, not a changed line
        if ($before->hasRoom && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);
            $waiting = $this->waitingBoxChanges->of($boxId, $profile->playerId);
            $ids = static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId;

            $place = $request->request->getString('place');

            return $this->render('puzzle-report/_taken_back_stream.html.twig', [
                'change_request_id' => $changeRequestId,
                'place' => in_array($place, WaitingBoxChanges::PLACES, true) ? $place : null,
                'places' => WaitingBoxChanges::PLACES,
                'no_longer_suggested' => array_diff(array_map($ids, $before->suggestedPuzzles), array_map($ids, $waiting->suggestedPuzzles)),
                'message' => $this->translator->trans($message),
                'type' => $type,
            ]);
        }

        // Said in the window: a flash would wait there for the next page
        return $this->redirectToRoute('puzzle_box_suggest_change', ['boxId' => $boxId, 'taken_back' => $type === 'success' ? 1 : 0], Response::HTTP_SEE_OTHER);
    }
}
