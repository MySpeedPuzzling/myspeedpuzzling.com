<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\SplitPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxForEditing;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BoxNamesForm;
use SpeedPuzzling\Web\Services\PuzzleBoxes\SubmittedBoxPicture;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SubmittedPuzzleBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A box that exists: its name, barcodes and puzzles, a part of it moved to a box of its own, or the box undone.
 */
final class EditPuzzleBoxController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleBoxForEditing $getPuzzleBoxForEditing,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly SubmittedBoxPicture $submittedBoxPicture,
        private readonly BoxNamesForm $boxNamesForm,
    ) {
    }

    #[Route(path: '/admin/puzzle-boxes/box/{boxId}', name: 'admin_puzzle_box_edit', methods: ['GET', 'POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $boxId): Response
    {
        $moderatorId = ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId;

        try {
            $editor = $this->getPuzzleBoxForEditing->box($boxId);
        } catch (PuzzleIsStillSecret) {
            $this->addFlash('warning', 'A competition keeps a puzzle of that box secret - it waits for the reveal.');

            return $this->redirectToRoute('admin_puzzle_boxes', status: Response::HTTP_SEE_OTHER);
        }

        $error = null;
        $namesForm = $this->boxNamesForm->of($editor);

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid('puzzle-box-edit', $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $submitted = SubmittedPuzzleBox::fromRequest($request);

            try {
                switch ($request->request->getString('answer')) {
                    case 'undo':
                        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, $moderatorId));
                        $this->addFlash('success', 'The box is undone. The puzzles and everything recorded on them stay.');

                        $return = (string) ReturnUrl::tryFrom($request->query->getString('return'));

                        // From the box's own page: that is gone with it
                        return $this->redirect($return === '' || stripos($return, $boxId) !== false ? $this->generateUrl('admin_puzzle_boxes') : $return, Response::HTTP_SEE_OTHER);

                    case 'split':
                        $newBoxId = Uuid::uuid7();
                        $this->messageBus->dispatch(new SplitPuzzleBox(
                            boxId: $boxId,
                            moderatorId: $moderatorId,
                            newBoxId: $newBoxId,
                            newName: $request->request->getString('split_name'),
                            puzzleIds: SubmittedPuzzleBox::puzzleIds($request),
                        ));
                        $this->addFlash('success', 'Split - this is the new box.');

                        return $this->redirectToRoute('admin_puzzle_box_edit', ['boxId' => $newBoxId->toString()], Response::HTTP_SEE_OTHER);

                    default:
                        $namesForm = $this->boxNamesForm->sent($request);

                        if ($namesForm->isValid() === false) {
                            throw new InvalidPuzzleBox('The box is not saved: check its names.');
                        }

                        $names = $namesForm->getData();
                        $eans = $request->request->getString('eans');
                        $this->messageBus->dispatch(new EditPuzzleBox(
                            boxId: $boxId,
                            moderatorId: $moderatorId,
                            name: $names->mainTitle(),
                            places: $submitted->places,
                            puzzlesCount: $submitted->puzzlesCount ?? $editor->puzzlesCount,
                            eans: preg_split('/[\s,;]+/', $eans, flags: PREG_SPLIT_NO_EMPTY) ?: [],
                            shownPuzzleIds: SubmittedPuzzleBox::shownPuzzleIds($request),
                            alternativeNames: $names->toPuzzleNames(),
                            nameLanguage: $names->nameLanguage,
                        ));
                        $problem = $this->submittedBoxPicture->save($request, $boxId, $moderatorId);
                        $this->addFlash($problem === null ? 'success' : 'warning', $problem ?? 'The box is saved.');

                        return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
                }
            } catch (PuzzleBoxChangedMeanwhile $exception) {
                $this->addFlash('warning', $exception->getMessage());

                return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
            } catch (InvalidPuzzleBox | ModerationItemWithTheTeam $exception) {
                $error = $exception->getMessage();
            } catch (PuzzleNotFound) {
                $error = 'One of the puzzles no longer exists - look again.';
            } catch (PuzzleIsStillSecret) {
                $error = 'A competition keeps one of the puzzles secret - it waits for the reveal.';
            }

            $editor = $this->getPuzzleBoxForEditing->resubmitted($editor, $editor->name, $submitted->puzzlesCount, $submitted->places);
        }

        return $this->render('admin/puzzle_box_edit.html.twig', [
            'editor' => $editor,
            'names' => $namesForm->createView(),
            'error' => $error,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
