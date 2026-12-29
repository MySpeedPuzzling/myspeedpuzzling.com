<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Message\WithdrawPuzzleChangeRequest;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\WaitingSuggestionWords;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Take it back" on "Suggest a change" - the player's own waiting suggestion, as a whole.
 */
final class TakeBackSuggestionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'take-back-suggestion';

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly GetPendingPuzzleProposals $getPendingPuzzleProposals,
        private readonly WaitingSuggestionWords $waitingSuggestionWords,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/navrhnout-zmenu/{changeRequestId}/vzit-zpet',
            'en' => '/en/puzzle/{puzzleId}/suggest-change/{changeRequestId}/take-back',
            'es' => '/es/puzzle/{puzzleId}/sugerir-cambio/{changeRequestId}/retirar',
            'ja' => '/ja/puzzle/{puzzleId}/suggest-change/{changeRequestId}/take-back',
            'fr' => '/fr/puzzle/{puzzleId}/suggerer-modification/{changeRequestId}/retirer',
            'de' => '/de/puzzle/{puzzleId}/aenderung-vorschlagen/{changeRequestId}/zurueckziehen',
        ],
        name: 'puzzle_suggestion_take_back',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId, string $changeRequestId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);

        $message = 'puzzle_report.waiting.taken_back';
        $type = 'success';

        try {
            $this->messageBus->dispatch(new WithdrawPuzzleChangeRequest($changeRequestId, $puzzleId, $profile->playerId));
        } catch (PuzzleChangeRequestAlreadyReviewed) {
            $message = 'puzzle_report.waiting.decided_meanwhile';
            $type = 'info';
        }

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_taken_back_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'suggestions' => $this->waitingSuggestionWords->forForm($this->getPendingPuzzleProposals->locks($puzzleId), $profile->playerId),
                'message' => $this->translator->trans($message),
                'type' => $type,
            ]);
        }

        $this->addFlash($type, $this->translator->trans($message));

        return $this->redirectToRoute('puzzle_suggest_change', ['puzzleId' => $puzzleId]);
    }
}
