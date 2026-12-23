<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleApproval;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleAlreadyApproved;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\FormData\ApprovePuzzleFormData;
use SpeedPuzzling\Web\FormType\ApprovePuzzleFormType;
use SpeedPuzzling\Web\Message\ApprovePuzzle;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Query\GetPuzzleApprovals;
use SpeedPuzzling\Web\Results\BrandSuggestion;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\PuzzleBoxes\NewPuzzleJoinsItsBox;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ModerationReturn;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One newly added puzzle in the approval queue: the similar puzzles in the catalogue to compare it with (merge it
 * if it is one of them), and the approval - its record with the moderator's corrections, a new photo included, and
 * its brand settled. The form posts back here, so a refused one comes back with what was typed (FormPhotoStash
 * keeps the photo).
 *
 * A puzzle a moderator passed to the team ("Not sure", docs/features/moderation-escalation.md) shows a moderator
 * everything read-only - only an admin approves or merges it.
 */
final class PuzzleApprovalDetailController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleApprovals $getPuzzleApprovals,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly DecidedMeanwhile $decidedMeanwhile,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly NewPuzzleJoinsItsBox $newPuzzleJoinsItsBox,
    ) {
    }

    #[Route(
        path: '/admin/puzzle-approvals/{puzzleId}',
        name: 'admin_puzzle_approval_detail',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        if (!Uuid::isValid($puzzleId)) {
            throw new PuzzleNotFound();
        }

        $puzzle = $this->getPuzzleApprovals->byPuzzleId($puzzleId) ?? throw new PuzzleNotFound();

        $brandSuggestions = [];

        if ($puzzle->manufacturerId !== null && $puzzle->manufacturerApproved === false) {
            $brandSuggestions = $this->getPuzzleApprovals->brandSuggestions($puzzle->manufacturerId, $puzzle->ean);
        }

        $similarPuzzles = $this->getPuzzleApprovals->possibleDuplicates(
            $puzzleId,
            array_map(static fn (BrandSuggestion $suggestion): string => $suggestion->manufacturerId, $brandSuggestions),
        );

        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        // Passed to the team ("Not sure") - a moderator only looks
        $escalation = $puzzle->approved ? null : $this->getModerationEscalations->latestOf(EscalationSubject::PuzzleApproval, $puzzleId);
        $locked = $escalation?->isOpen() === true && $isAdmin === false;

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        $parameters = [
            'puzzle' => $puzzle,
            'similar_puzzles' => $similarPuzzles,
            'brand_suggestions' => $brandSuggestions,
            'form' => null,
            'kept_photos' => [],
            'escalation' => $escalation,
            'locked' => $locked,
            'can_escalate' => $puzzle->approved === false && $isAdmin === false && $escalation?->isOpen() !== true,
            // Who else has it open right now (docs/features/moderation-presence.md)
            'present_moderators' => $puzzle->approved ? [] : $this->getModerationPresence->othersOn(
                EscalationSubject::PuzzleApproval,
                $puzzleId,
                $player->playerId,
            ),
        ];

        if ($locked && $request->isMethod('POST')) {
            $this->addFlash('warning', (new ModerationItemWithTheTeam())->getMessage());

            return $this->redirectToRoute('admin_puzzle_approval_detail', ['puzzleId' => $puzzleId] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
        }

        if ($puzzle->approved) {
            // An approval sent after somebody approved it - who and when; a 200 answer would be dropped by Turbo
            if ($request->isMethod('POST')) {
                $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::PuzzleApproval, $puzzleId, $player->playerId, $isAdmin) . ' Your approval was not saved.');

                return $this->redirect(ModerationReturn::fromRequest($request)->url ?? $this->generateUrl('admin_puzzle_approvals'), Response::HTTP_SEE_OTHER);
            }

            return $this->render('admin/puzzle_approval_detail.html.twig', $parameters);
        }

        $data = ApprovePuzzleFormData::fromPendingPuzzle($puzzle, $brandSuggestions[0]->manufacturerId ?? null);
        $form = $this->createForm(ApprovePuzzleFormType::class, $data, [
            'new_brand' => $data->newBrand,
            'brand_suggestions' => $brandSuggestions,
        ]);

        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            assert($data->piecesCount !== null);

            try {
                $this->messageBus->dispatch(new ApprovePuzzle(
                    puzzleId: $puzzleId,
                    reviewerId: $player->playerId,
                    name: $data->names->mainTitle(),
                    nameLanguage: $data->names->nameLanguage,
                    alternativeNames: $data->names->toPuzzleNames(),
                    piecesCount: $data->piecesCount,
                    eans: $data->eanList(),
                    brandCodes: $data->brandCodeList(),
                    brandChoice: $data->resolvedBrandChoice(),
                    targetManufacturerId: $data->targetManufacturerId,
                    uploadedImage: $data->puzzlePhoto,
                    note: $data->note,
                    recordVersion: $data->recordVersion,
                    eanAbsent: $data->eanAbsent,
                    artists: ArtistChoices::fromSubmitted($data->artists),
                ));

                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('success', $this->translator->trans('admin.puzzle_approval.approved'));
                $cardId = $request->request->getString('add_to_box');

                if ($cardId !== '') {
                    $boxName = $this->newPuzzleJoinsItsBox->join($puzzleId, $cardId, $player->playerId);
                    $this->addFlash(
                        $boxName !== null ? 'success' : 'warning',
                        $boxName !== null ? sprintf('It is in the box "%s" now.', $boxName) : 'It is not in the box yet - the box changed meanwhile, its card waits under Boxes.',
                    );
                }

                return $this->redirect(ModerationReturn::fromRequest($request)->url ?? $this->generateUrl('admin_puzzle_approvals'));
            } catch (PuzzleIsStillSecret) {
                // A secret competition puzzle is approved, merged and edited only once revealed
                $form->addError(new FormError($this->translator->trans('competition.reveal.puzzle_still_secret')));
            } catch (PuzzleChangedMeanwhile) {
                // The form keeps what was typed - and the version it was loaded with, so it stays refused until reloaded
                $form->addError(new FormError($this->translator->trans('puzzle_names.record_changed_meanwhile')));
            } catch (ModerationItemWithTheTeam $exception) {
                // Another moderator passed it to the team while this page was open
                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('warning', $exception->getMessage());

                return $this->redirectToRoute('admin_puzzle_approval_detail', ['puzzleId' => $puzzleId] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
            } catch (InvalidPuzzleValues $exception) {
                $form->addError(new FormError($exception->getMessage()));
            } catch (HandlerFailedException $exception) {
                $previous = $exception->getPrevious();

                if ($previous instanceof PuzzleAlreadyApproved) {
                    $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                    // Somebody approved or merged it while this page was open - who and when (docs/features/moderation-presence.md)
                    $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::PuzzleApproval, $puzzleId, $player->playerId, $isAdmin) . ' Your approval was not saved.');

                    return $this->redirect(ModerationReturn::fromRequest($request)->url ?? $this->generateUrl('admin_puzzle_approvals'));
                }

                if ($previous instanceof InvalidPuzzleApproval === false) {
                    throw $exception;
                }

                $form->addError(new FormError($previous->getMessage()));
            }
        }

        return $this->render('admin/puzzle_approval_detail.html.twig', [
            'form' => $form,
            'box_to_join' => $this->newPuzzleJoinsItsBox->of($puzzleId),
            'box_ticked' => $request->isMethod('GET') || $request->request->has('add_to_box'),
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $player->playerId),
        ] + $parameters);
    }
}
