<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use SpeedPuzzling\Web\Message\ChangePuzzleBoxPicture;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Value\ModerationReturn;
use SpeedPuzzling\Web\Services\PuzzleBoxes\SubmittedBoxPicture;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A photo proposed for one puzzle shows the whole box: the box gets a copy of it. The proposal itself stays to be decided.
 */
final class UseProposedPhotoForBoxController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly SubmittedBoxPicture $submittedBoxPicture,
    ) {
    }

    #[Route(path: '/admin/puzzle-change-requests/{id}/box-picture', name: 'admin_use_proposed_photo_for_box', methods: ['POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $id): Response
    {
        if ($this->isCsrfTokenValid('puzzle-box-picture', $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $moderator = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $problem = $this->submittedBoxPicture->change(new ChangePuzzleBoxPicture(
            boxId: $request->request->getString('box'),
            moderatorId: $moderator->playerId,
            proposedInChangeRequestId: $id,
        ));

        $this->addFlash(
            $problem === null ? 'success' : 'warning',
            $problem ?? 'The box has this photo now. The puzzle keeps its picture: choose "Keep current" at the image below, or reject the request.',
        );

        return $this->redirectToRoute('admin_puzzle_change_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
    }
}
