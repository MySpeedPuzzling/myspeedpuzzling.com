<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ConfirmPuzzlePicture;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzlePictureCheck;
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
 * "Picture is fine" on a "Check the picture" / "Low resolution" / "Small in the photo" row of "Puzzles needing
 * improvement" (docs/features/puzzles-needing-improvement.md "Picture is fine") - admins and community moderators; the
 * field `check` (PuzzlePictureCheck) says which of the marks. Turbo gets a
 * stream that marks the row in place (the list keeps its scroll position); without Turbo back to the list.
 */
final class ConfirmPuzzlePictureController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'confirm_puzzle_picture';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/admin/puzzles/{puzzleId}/picture-is-fine',
        name: 'admin_confirm_puzzle_picture',
        methods: ['POST'],
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        // A list opened before the field existed knows only the first one
        $check = PuzzlePictureCheck::tryFrom($request->request->getString('check')) ?? PuzzlePictureCheck::ShowsPuzzle;

        // A puzzle whose picture is hidden now answers 404 (PuzzleNotFound) - nothing is remembered
        $this->messageBus->dispatch(new ConfirmPuzzlePicture(
            puzzleId: $puzzleId,
            moderatorId: $player->playerId,
            check: $check,
        ));

        $message = $this->translator->trans('puzzles_needing_improvement.picture_confirmed');

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_picture_confirmed_stream.html.twig', [
                'puzzle_id' => strtolower($puzzleId),
                'check' => $check,
                'message' => $message,
            ]);
        }

        $this->addFlash('success', $message);
        $return = ReturnUrl::tryFrom($request->request->getString('return'));

        return $return !== null
            ? $this->redirect((string) $return, Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('puzzles_needing_improvement', [], Response::HTTP_SEE_OTHER);
    }
}
