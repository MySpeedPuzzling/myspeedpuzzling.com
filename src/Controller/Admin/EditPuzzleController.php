<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\FormData\PuzzleRecordFormData;
use SpeedPuzzling\Web\FormType\PuzzleRecordFormType;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzlePictures;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\PuzzlePictures\SharedBoxPicture;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A moderator's direct edit of a puzzle - the change request review's form without a proposal, saved at once
 * and recorded in the puzzle's history. Every name in the names editor. A refused form comes back with what was
 * typed, an uploaded photo included (FormPhotoStash) - also when somebody else saved the puzzle after the form was
 * loaded (PuzzleRecordVersion): then nothing is saved until the page is loaded again. The box picture is the exception:
 * somebody else's new one is shown in the form that comes back, and saving again is a decision about that one.
 */
final class EditPuzzleController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleRecord $getPuzzleRecord,
        private readonly GetPendingPuzzleProposals $getPendingPuzzleProposals,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly GetPuzzlePictures $getPuzzlePictures,
        private readonly GetPuzzleBoxes $getPuzzleBoxes,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/admin/puzzles/{puzzleId}/edit',
        name: 'admin_edit_puzzle',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);

        $puzzle = $this->getPuzzleRecord->byId($puzzleId) ?? throw new PuzzleNotFound();
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        // Its organisers edit a secret puzzle too - a box picture waits for the reveal
        $withBoxPicture = $puzzle->isPictureHiddenAt($this->clock->now()) === false;

        $form = $this->createForm(PuzzleRecordFormType::class, PuzzleRecordFormData::fromPuzzle($puzzle), [
            'with_artists' => true,
            'with_box_picture' => $withBoxPicture,
        ]);

        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                $this->messageBus->dispatch(new EditPuzzle(
                    puzzleId: $puzzle->puzzleId,
                    editorId: $player->playerId,
                    values: $data->toValues(),
                    note: $data->note,
                ));

                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('success', $this->translator->trans('admin.puzzle_edit.saved'));

                $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));

                return $returnUrl !== null
                    ? $this->redirect($returnUrl->path)
                    : $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzle->puzzleId]);
            } catch (PuzzleIsStillSecret) {
                // A secret competition puzzle is approved, merged and edited only once revealed
                $form->addError(new FormError($this->translator->trans('competition.reveal.puzzle_still_secret')));
            } catch (PuzzleChangedMeanwhile) {
                // The form keeps what was typed - and the version it was loaded with, so it stays refused until reloaded
                $form->addError(new FormError($this->translator->trans('puzzle_names.record_changed_meanwhile')));
            } catch (BoxPictureChangedMeanwhile | InvalidPuzzleValues $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('admin/puzzle_edit.html.twig', [
            'puzzle' => $puzzle,
            'form' => $form,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $player->playerId),
            'pending_proposals' => $this->getPendingPuzzleProposals->forModerators($puzzle->puzzleId),
            // Read after the submit: a refused form shows the one there is now
            'box_picture' => $withBoxPicture ? $this->getPuzzlePictures->boxPictureForModerators($puzzle->puzzleId) : null,
            // What the puzzle's page shows while it has none of its own
            'shared_box' => $withBoxPicture ? SharedBoxPicture::boxOf($this->getPuzzleBoxes->ofPuzzle($puzzle->puzzleId)) : null,
        ]);
    }
}
