<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\UseEarlierPictureAsBoxPicture;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Use as the box picture" next to an earlier picture on a puzzle's history (docs/features/puzzle-pictures.md), beside
 * "Restore this picture" (RestorePuzzleImageController): one tap, back to the history with a flash.
 */
final class UseEarlierPictureAsBoxPictureController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'use_as_box_picture';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/admin/puzzles/{puzzleId}/history/{decisionId}/use-as-box-picture',
        name: 'admin_use_as_box_picture',
        methods: ['POST'],
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $puzzleId, string $decisionId): Response
    {
        if (Uuid::isValid($puzzleId) === false || Uuid::isValid($decisionId) === false) {
            throw new PuzzleNotFound();
        }

        // Whoever does not see the history page changes nothing from it (PuzzleHistoryController)
        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        try {
            $this->messageBus->dispatch(new UseEarlierPictureAsBoxPicture(
                puzzleId: $puzzleId,
                decisionId: $decisionId,
                moderatorId: $player->playerId,
                wasBoxPicture: $request->request->getString('was') === 'box',
            ));

            $this->addFlash('success', $this->translator->trans('admin.puzzle_history.used_as_box_picture'));
        } catch (PuzzleImageNotRestorable $exception) {
            $this->addFlash('danger', $this->translator->trans('admin.puzzle_history.' . $exception->reason));
        } catch (PuzzleIsStillSecret) {
            $this->addFlash('danger', $this->translator->trans('competition.reveal.puzzle_still_secret'));
        }

        return $this->redirectToRoute('admin_puzzle_history', ['puzzleId' => $puzzleId], Response::HTTP_SEE_OTHER);
    }
}
