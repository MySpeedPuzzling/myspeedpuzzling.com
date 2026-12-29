<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ApprovePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Query\GetPuzzleBoxForEditing;
use SpeedPuzzling\Web\Results\PuzzleBoxChangeReview;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BoxNamesForm;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeReviews;
use SpeedPuzzling\Web\Services\PuzzleBoxes\SubmittedBoxPicture;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SubmittedPuzzleBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A suggested change of a box (docs/features/multi-box/README.md "part 8"): the "Edit box" form with the suggestion filled in
 * and marked. Saving it approves the suggestion - ApprovePuzzleBoxChangeRequestHandler refuses when nothing of it is in the
 * box, whatever the button says. A decided one shows what came of it.
 */
final class PuzzleBoxChangeController extends AbstractController
{
    public function __construct(
        private readonly PuzzleBoxChangeReviews $reviews,
        private readonly GetPuzzleBoxForEditing $getPuzzleBoxForEditing,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly DecidedMeanwhile $decidedMeanwhile,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly SubmittedBoxPicture $submittedBoxPicture,
        private readonly BoxNamesForm $boxNamesForm,
    ) {
    }

    #[Route(path: '/admin/puzzle-boxes/change/{changeRequestId}', name: 'admin_puzzle_box_change', methods: ['GET', 'POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $changeRequestId): Response
    {
        $moderatorId = ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId;
        $review = $this->reviews->of($changeRequestId);
        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('puzzle-box-change', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            try {
                return $this->save($request, $review, $moderatorId);
            } catch (PuzzleBoxChangedMeanwhile | ModerationItemWithTheTeam $exception) {
                $this->addFlash('warning', $exception->getMessage());

                return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
            } catch (PuzzleBoxChangeRequestAlreadyDecided | PuzzleBoxNotFound) {
                $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::PuzzleBoxChange, $review->id, $moderatorId, false) . ' Your review was not saved.');

                return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
            } catch (PuzzleIsStillSecret) {
                $this->addFlash('warning', 'A competition keeps one of the puzzles secret - it waits for the reveal.');

                return $this->redirectToRoute('admin_puzzle_boxes', status: Response::HTTP_SEE_OTHER);
            } catch (InvalidPuzzleBox $exception) {
                $error = $exception->getMessage();
            } catch (PuzzleNotFound) {
                $error = 'One of the puzzles no longer exists - look again.';
            }
        }

        if ($review->filledIn === null) {
            return $this->render('admin/puzzle_box_change.html.twig', ['review' => $review, 'editor' => null]);
        }

        $editor = $review->filledIn;
        $namesForm = $this->boxNamesForm->of($editor);

        if ($error !== null) {
            $submitted = SubmittedPuzzleBox::fromRequest($request);
            $namesForm = $this->boxNamesForm->sent($request);
            $editor = $this->getPuzzleBoxForEditing->resubmitted($editor, $editor->name, $submitted->puzzlesCount, $submitted->places);
        }

        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $escalation = $this->getModerationEscalations->latestOf(EscalationSubject::PuzzleBoxChange, $review->id);

        return $this->render('admin/puzzle_box_change.html.twig', [
            'review' => $review,
            'editor' => $editor,
            'names' => $namesForm->createView(),
            'error' => $error,
            'escalation' => $escalation,
            'locked' => $escalation?->isOpen() === true && $isAdmin === false,
            'can_escalate' => $isAdmin === false && $escalation?->isOpen() !== true,
            'present_moderators' => $this->getModerationPresence->othersOn(EscalationSubject::PuzzleBoxChange, $review->id, $moderatorId),
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * @throws InvalidPuzzleBox
     * @throws PuzzleNotFound
     * @throws PuzzleBoxNotFound
     * @throws PuzzleBoxChangedMeanwhile
     * @throws PuzzleBoxChangeRequestAlreadyDecided
     * @throws PuzzleIsStillSecret
     * @throws ModerationItemWithTheTeam
     */
    private function save(Request $request, PuzzleBoxChangeReview $review, string $moderatorId): Response
    {
        if ($review->isPending() === false) {
            throw new PuzzleBoxChangeRequestAlreadyDecided();
        }

        $submitted = SubmittedPuzzleBox::fromRequest($request);
        $namesForm = $this->boxNamesForm->sent($request);

        if ($namesForm->isValid() === false) {
            throw new InvalidPuzzleBox('The box is not saved: check its names.');
        }

        if ($submitted->puzzlesCount === null) {
            throw new InvalidPuzzleBox('How many puzzles are inside?');
        }

        $names = $namesForm->getData();
        $this->messageBus->dispatch(new ApprovePuzzleBoxChangeRequest(
            changeRequestId: $review->id,
            moderatorId: $moderatorId,
            name: $names->mainTitle(),
            places: $review->inBoxOrder($submitted->places),
            puzzlesCount: $submitted->puzzlesCount,
            eans: preg_split('/[\s,;]+/', $request->request->getString('eans'), flags: PREG_SPLIT_NO_EMPTY) ?: [],
            shownPuzzleIds: SubmittedPuzzleBox::shownPuzzleIds($request),
            alternativeNames: $names->toPuzzleNames(),
            nameLanguage: $names->nameLanguage,
        ));
        $this->addFlash('success', sprintf('"%s" is saved with the suggestion.', $names->mainTitle()));
        $problem = $this->submittedBoxPicture->save($request, $review->boxId, $moderatorId);

        if ($problem !== null) {
            $this->addFlash('warning', $problem);
        }

        return $this->redirect((string) (ReturnUrl::tryFrom($request->query->getString('return')) ?? $this->generateUrl('admin_puzzle_boxes')), Response::HTTP_SEE_OTHER);
    }
}
