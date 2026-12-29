<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Query\GetPuzzleBoxAnswers;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleImageChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleOriginalImageNotArchived;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\FormData\PuzzleRecordFormData;
use SpeedPuzzling\Web\FormType\PuzzleRecordFormType;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Results\OtherProposal;
use SpeedPuzzling\Web\Results\PendingPuzzleProposal;
use SpeedPuzzling\Web\Results\PuzzleChangeRequestOutcome;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\ModerationReturn;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Value\HintType;

/**
 * The review of a change request. A decided one shows what became of every proposed change (PuzzleChangeRequestOutcome). A pending one is approved through a form holding the whole puzzle
 * (every field editable, the player's proposal prefilled and marked, every name in the names editor), posted back
 * here so a refused form comes back with what the reviewer typed - an uploaded photo included (FormPhotoStash).
 *
 * The reviewer's other names are applied as a diff against the ones the review was loaded with (the puzzle's names
 * now - the record version the form carries refuses the save when they changed since the page was rendered).
 *
 * Several proposals of one puzzle may wait at once, also of one field (OtherProposal, shown beside this one's):
 * the form starts from the puzzle as it is now with only this proposal's changes on it
 * (PuzzleRecordFormData::fromChangeRequest()), so approving it never reverts what another one changed - and a puzzle
 * saved since the page was rendered refuses the save (record version). A field this proposal changes that changed
 * since it was proposed is pointed out above the form (PuzzleChangeRequestOverview::changedSinceProposed()).
 *
 * A request a moderator passed to the team ("Not sure", docs/features/moderation-escalation.md) shows the form to a
 * moderator read-only - only an admin decides it.
 */
final class PuzzleChangeRequestDetailController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleChangeRequests $getPuzzleChangeRequests,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly GetPendingPuzzleProposals $getPendingPuzzleProposals,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly DecidedMeanwhile $decidedMeanwhile,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly IsHintDismissed $isHintDismissed,
        private readonly GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
        private readonly GetPuzzleBoxes $getPuzzleBoxes,
    ) {
    }

    #[Route(
        path: '/admin/puzzle-change-requests/{id}',
        name: 'admin_puzzle_change_request_detail',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $id): Response
    {
        if (!Uuid::isValid($id)) {
            throw new PuzzleChangeRequestNotFound();
        }

        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $changeRequest = $this->getPuzzleChangeRequests->byId($id, includeSecret: $isAdmin) ?? throw new PuzzleChangeRequestNotFound();

        if ($changeRequest->status !== PuzzleReportStatus::Pending) {
            // A review sent after somebody decided it - who, what and when; a 200 answer would be dropped by Turbo
            if ($request->isMethod('POST')) {
                $viewer = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
                $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::ChangeRequest, $id, $viewer->playerId, $isAdmin) . ' Your review was not saved.');

                return $this->redirectToRoute('admin_puzzle_change_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
            }

            $decision = $changeRequest->status === PuzzleReportStatus::Approved
                ? $this->getPuzzleChangeRequests->approvalDecision($changeRequest)
                : null;

            return $this->render('admin/puzzle_change_request_detail.html.twig', [
                'request' => $changeRequest,
                'outcome' => PuzzleChangeRequestOutcome::of($changeRequest, $decision['details'] ?? null),
                'decision_note' => $decision['note'] ?? null,
                'form' => null,
            ]);
        }

        $form = $this->createForm(
            PuzzleRecordFormType::class,
            PuzzleRecordFormData::fromChangeRequest($changeRequest),
            ['picture_answers' => $changeRequest->hasImageChange() ? $changeRequest->pictureAnswers() : [], 'with_artists' => true, 'artists_shown_marker' => true],
        );

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        // Passed to the team ("Not sure") - a moderator sees the review read-only
        $escalation = $this->getModerationEscalations->latestOf(EscalationSubject::ChangeRequest, $id);
        $locked = $escalation?->isOpen() === true && $isAdmin === false;

        if ($locked && $request->isMethod('POST')) {
            $this->addFlash('warning', (new ModerationItemWithTheTeam())->getMessage());

            return $this->redirectToRoute('admin_puzzle_change_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
        }

        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
                    changeRequestId: $id,
                    puzzleId: $changeRequest->puzzleId,
                    reviewerId: $player->playerId,
                    reviewed: $data->toValues(),
                    decisionNote: $data->note,
                    reviewedFrom: $changeRequest->puzzleAlternativeNames,
                ));

                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('success', $this->translator->trans('admin.puzzle_change_request.approved'));

                return $this->redirect(ModerationReturn::fromRequest($request)->url ?? $this->generateUrl('admin_puzzle_change_requests'));
            } catch (PuzzleChangeRequestAlreadyReviewed) {
                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                // Somebody decided it while this page was open - who, what and when (docs/features/moderation-presence.md)
                $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::ChangeRequest, $id, $player->playerId, $isAdmin) . ' Your review was not saved.');

                return $this->redirectToRoute('admin_puzzle_change_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
            } catch (ModerationItemWithTheTeam $exception) {
                // Another moderator passed it to the team while this page was open
                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('warning', $exception->getMessage());

                return $this->redirectToRoute('admin_puzzle_change_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
            } catch (PuzzleIsStillSecret) {
                // A secret competition puzzle is approved, merged and edited only once revealed
                $form->addError(new FormError($this->translator->trans('competition.reveal.puzzle_still_secret')));
            } catch (PuzzleOriginalImageNotArchived) {
                // The picture an image pipeline proposal replaces is archived first - storage refused the copy
                $form->addError(new FormError($this->translator->trans('admin.puzzle_change_request.original_not_archived')));
            } catch (PuzzleImageChangedMeanwhile) {
                // An image pipeline proposal made from a picture the puzzle no longer has
                $form->addError(new FormError($this->translator->trans('admin.puzzle_change_request.proposal_image_outdated')));
            } catch (PuzzleChangedMeanwhile) {
                // The form keeps what was typed - and the version it was loaded with, so it stays refused until reloaded
                $form->addError(new FormError($this->translator->trans('puzzle_names.record_changed_meanwhile')));
            } catch (BoxPictureChangedMeanwhile $exception) {
                // The page names the box picture that goes to the history - it comes back with the one there is now
                $form->addError(new FormError($exception->getMessage()));
                $changeRequest = $this->getPuzzleChangeRequests->byId($id, includeSecret: $isAdmin) ?? $changeRequest;
            } catch (InvalidPuzzleValues $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('admin/puzzle_change_request_detail.html.twig', [
            'request' => $changeRequest,
            'form' => $form,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $player->playerId),
            'escalation' => $escalation,
            'locked' => $locked,
            'can_escalate' => $isAdmin === false && $escalation?->isOpen() !== true,
            // Who else has it open right now (docs/features/moderation-presence.md)
            'present_moderators' => $this->getModerationPresence->othersOn(EscalationSubject::ChangeRequest, $id, $player->playerId),
            // "Always verify" collapsed once the reviewer clicked "Got it"
            'traps_dismissed' => ($this->isHintDismissed)($player->playerId, HintType::ModerationVerifyTraps),
            // A proposed barcode that is a known box's: the puzzle may be one of those inside
            'boxes_of_ean' => $changeRequest->hasEanChange() ? $this->getPuzzleBoxAnswers->boxesWithBarcodes(array_values(array_diff(
                EanList::fromStored($changeRequest->proposedEan)->codes(),
                EanList::fromStored($changeRequest->puzzleEan)->codes(),
            ))) : [],
            // The proposed photo may show the whole box: the box takes a copy (UseProposedPhotoForBoxController)
            'boxes_for_photo' => $changeRequest->hasImageChange() ? $this->getPuzzleBoxes->ofPuzzle($changeRequest->puzzleId) : [],
            // Several proposals of one puzzle may wait at once
            'other_pending_proposals' => array_values(array_filter(
                $this->getPendingPuzzleProposals->forModerators($changeRequest->puzzleId),
                static fn (PendingPuzzleProposal $proposal): bool => $proposal->id !== $changeRequest->id,
            )),
            // ... and for the fields this one changes too, what the others say stands beside it
            'other_proposals' => OtherProposal::besides($changeRequest, $this->getPuzzleChangeRequests->pendingOfPuzzles([$changeRequest->puzzleId], $isAdmin)),
        ]);
    }
}
