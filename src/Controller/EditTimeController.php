<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\FormData\EditPuzzleSolvingTimeFormData;
use SpeedPuzzling\Web\FormType\EditPuzzleSolvingTimeFormType;
use SpeedPuzzling\Web\FormType\UnfinishedResultFields;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\RecordDuplicatePrevention;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetXpEntriesForSolve;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\AddFormBags;
use SpeedPuzzling\Web\Services\AddFormSameBox;
use SpeedPuzzling\Web\Services\BagQuestionFeature;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BagQuestions;
use SpeedPuzzling\Web\Services\ResultPhotos\PhotoForNewBag;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultBoxPhoto;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosForm;
use SpeedPuzzling\Web\Services\CoPuzzlerPicker;
use SpeedPuzzling\Web\Services\EditedResultInList;
use SpeedPuzzling\Web\Services\FirstTry\FirstTryFormCheck;
use SpeedPuzzling\Web\Services\MoveResultToPuzzle;
use SpeedPuzzling\Web\Services\PhotoStash\EmptyPhotoParts;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleRefusalMessage;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeFormCheck;
use SpeedPuzzling\Web\Services\UnfinishedResults\UnfinishedResultForm;
use SpeedPuzzling\Web\Value\CompetitionPick;
use SpeedPuzzling\Web\Value\DuplicatePreventionKind;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\EditTimeReturnContext;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\ResultEntryCheck;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditTimeController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private TranslatorInterface $translator,
        readonly private CoPuzzlerPicker $coPuzzlerPicker,
        readonly private FirstTryFormCheck $firstTryFormCheck,
        readonly private FormPhotoStash $formPhotoStash,
        readonly private ResultPhotosForm $resultPhotosForm,
        readonly private ResultBoxPhoto $resultBoxPhoto,
        readonly private EmptyPhotoParts $emptyPhotoParts,
        readonly private PuzzleChoicesBuilder $puzzleChoicesBuilder,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private SecretPuzzleRefusalMessage $secretPuzzleRefusalMessage,
        readonly private SuspiciousTimeFormCheck $suspiciousTimeFormCheck,
        readonly private GetXpEntriesForSolve $getXpEntriesForSolve,
        readonly private XpFeatureGate $xpFeatureGate,
        readonly private ClockInterface $clock,
        readonly private UnfinishedResultForm $unfinishedResultForm,
        readonly private MoveResultToPuzzle $moveResultToPuzzle,
        readonly private AddFormBags $addFormBags,
        readonly private AddFormSameBox $addFormSameBox,
        readonly private PhotoForNewBag $photoForNewBag,
        readonly private BagQuestions $bagQuestions,
        readonly private BagQuestionFeature $bagQuestionFeature,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/upravit-cas/{timeId}',
            'en' => '/en/edit-time/{timeId}',
            'es' => '/es/editar-tiempo/{timeId}',
            'ja' => '/ja/時間編集/{timeId}',
            'fr' => '/fr/modifier-temps/{timeId}',
            'de' => '/de/zeit-bearbeiten/{timeId}',
        ],
        name: 'edit_time',
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user, string $timeId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $solvedPuzzle = $this->getPlayerSolvedPuzzles->byTimeId($timeId);

        // An imported event result is the event's: nobody edits it, its claimers remove it from their profile instead
        // (docs/features/event-results-import/README.md "Gates") - every edit link of one leads there
        if ($solvedPuzzle->importedFromEvent) {
            return $this->redirectToRoute('event_result_release', ['timeId' => $timeId]);
        }

        if ($solvedPuzzle->isEditableBy($player->playerId) === false) {
            throw $this->createAccessDeniedException();
        }

        $isModalRequest = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $contextValue = $request->isMethod('POST')
            ? $request->request->getString('context')
            : $request->query->getString('context');
        $context = EditTimeReturnContext::tryFrom($contextValue) ?? EditTimeReturnContext::Profile;

        $data = new EditPuzzleSolvingTimeFormData($this->clock->now());

        // Detect initial mode based on whether time exists - an unfinished result (no time, pieces placed -
        // docs/features/competitions-management/unfinished-results-plan.md) is a speed puzzling one with its switch on,
        // its pieces and its total (when they finished afterwards) filled in: never a relax solve
        $isSpeed = $solvedPuzzle->time !== null || $solvedPuzzle->isUnfinished();
        $initialMode = $isSpeed ? 'speed_puzzling' : 'relax';
        $data->mode = $isSpeed ? PuzzleAddMode::SpeedPuzzling : PuzzleAddMode::Relax;

        if ($solvedPuzzle->time !== null) {
            $data->setTimeFromSeconds($solvedPuzzle->time);
        }

        if ($solvedPuzzle->isUnfinished()) {
            $data->unfinished = true;
            $data->piecesPlaced = (string) $solvedPuzzle->piecesPlaced;
            // The limit the player typed for it - shown only while its round has none (Typed time limit); a limit that came
            // from a round is never offered for another one
            $data->timeLimitMinutes = $solvedPuzzle->timeLimitTyped && $solvedPuzzle->timeLimitSeconds !== null ? (string) intdiv($solvedPuzzle->timeLimitSeconds, 60) : null;

            if ($solvedPuzzle->finishedLaterSeconds !== null) {
                $data->setTimeFromSeconds($solvedPuzzle->finishedLaterSeconds);
            }
        }

        // "Fix the time" of a result awaiting verification brings the time its reason suggests - shown on opening only,
        // never over what the player submitted, never for another time than it was made for
        // (docs/features/suspicious-time-review.md, "Where they see it")
        $suggestedSeconds = self::suggestedSeconds($request, $solvedPuzzle->time);

        if ($suggestedSeconds !== null && $solvedPuzzle->time !== null) {
            $data->setTimeFromSeconds($suggestedSeconds);
        }

        $data->comment = $solvedPuzzle->comment;
        $data->finishedAt = $solvedPuzzle->finishedAt;
        $data->puzzle = $solvedPuzzle->puzzleId;
        $data->brand = $solvedPuzzle->manufacturerId;
        $data->firstAttempt = $solvedPuzzle->firstAttempt;
        $data->unboxed = $solvedPuzzle->unboxed;

        // Its link as the picker shows it: a series pick as the series (the edition MySpeedPuzzling found is only named
        // by the preview), an explicit edition as `edition:<uuid>`, a one-time event as itself
        // (docs/features/events-page/high-frequency-series.md "Validation, submit, prefill")
        $currentCompetitionPick = CompetitionPick::ofTime($solvedPuzzle->competitionId, $solvedPuzzle->seriesPickId, $solvedPuzzle->competitionIsEdition);
        $data->competition = $currentCompetitionPick?->fieldValue();

        $groupPlayers = [];
        foreach ($solvedPuzzle->players ?? [] as $groupPlayer) {
            $groupPlayers[] = $groupPlayer->playerCode ? "#$groupPlayer->playerCode" : $groupPlayer->playerName ?? '';
        }

        // Solo sends no `group_players[]` at all, so a sent form is told by its own fields: nobody named = nobody, never the
        // stored partners again (the edit said "saved" and stayed a pair)
        if ($request->request->has('edit_puzzle_solving_time_form')) {
            /** @var array<string> $groupPlayers */
            $groupPlayers = $request->request->all('group_players');
        }

        $isGroupPuzzlersValid = true;
        foreach ($groupPlayers as $groupPlayer) {
            if (trim($groupPlayer) === '') {
                $isGroupPuzzlersValid = false;
                break;
            }
        }

        // Only whoever tracked the result may move it to another puzzle (docs/features/duplicate-results.md, Layer 4)
        $canChangePuzzle = $solvedPuzzle->playerId === $player->playerId;
        $storedPuzzle = $this->getPuzzleOverview->byId($solvedPuzzle->puzzleId);

        // The other puzzle of the box, added a moment ago for this result: chosen, and saved by the player (MoveResultToPuzzle)
        $addedPuzzle = $canChangePuzzle && $request->isMethod('GET') ? $this->moveResultToPuzzle->addedFor($request, $solvedPuzzle->timeId, $storedPuzzle->puzzleId) : null;

        if ($addedPuzzle !== null) {
            $data->puzzle = $addedPuzzle->puzzleId;
            $data->brand = $addedPuzzle->manufacturerId;
        }

        // "What did you solve?" answered with one bag (docs/features/bag-question.md): the result moves to it. A bag nobody
        // added yet gets its puzzle right before the save, under an id of the form - sent twice, it is added once
        $bagAnswer = $canChangePuzzle ? $this->addFormBags->applyToEditForm($request, 'edit_puzzle_solving_time_form', $player->playerId) : null;
        $newBagId = $request->request->getString(AddFormBags::NEW_ID);
        $newBagId = Uuid::isValid($newBagId) ? Uuid::fromString($newBagId) : Uuid::uuid7();
        // Nothing is known about it yet, and the whole is not what was solved
        $isOtherBag = $bagAnswer?->newBag !== null || $bagAnswer?->isRefused() === true;

        $editTimeForm = $this->createForm(EditPuzzleSolvingTimeFormType::class, $data, [
            // Server-derived from the access-checked row, never from the request: the picker must
            // keep offering the linked competition, series or edition even when it is not publicly selectable
            'current_competition_pick' => $currentCompetitionPick,
            'submitted_competition_pick' => $this->submittedCompetitionPick($request),
            'can_change_puzzle' => $canChangePuzzle,
            'bag_answer' => $bagAnswer,
        ]);
        // A photo part without a single byte counts as no photo at all - never throws (EmptyPhotoParts)
        $this->emptyPhotoParts->leaveOut($request, $editTimeForm);
        // A photo kept from a refused submit goes back into its empty file input first (FormPhotoStash)
        $restoredPhotos = $this->formPhotoStash->restore($request, $editTimeForm, $player->playerId);
        $editTimeForm->handleRequest($request);
        $this->formPhotoStash->reportLost($editTimeForm, $restoredPhotos, alsoAtTheTop: true);
        // What the browser read from the photo before it shrank it (docs/features/upload-image-metadata.md)
        $browserPhotoMetadata = $this->formPhotoStash->browserMetadata($request, $restoredPhotos, $player->playerId);
        $data->finishedPuzzlesPhotoBrowserMetadata = $browserPhotoMetadata['finishedPuzzlesPhoto'] ?? null;

        // The puzzle the result is saved on: another one picked by the tracker, once it is known to exist
        $activePuzzle = $addedPuzzle ?? $storedPuzzle;
        $pickedPuzzleId = $editTimeForm->get('puzzle')->getData();

        if ($editTimeForm->isSubmitted() && is_string($pickedPuzzleId) && Uuid::isValid($pickedPuzzleId) && strtolower($pickedPuzzleId) !== $solvedPuzzle->puzzleId) {
            try {
                // A puzzle a competition keeps secret: not found for anybody else (its name must not show on the
                // re-rendered form), and nothing personal before its reveal for its organisers (SecretPuzzleAccess)
                $this->secretPuzzleAccess->assertWritableByViewer($pickedPuzzleId);
                $activePuzzle = $this->getPuzzleOverview->byId($pickedPuzzleId);
            } catch (PuzzleNotFound) {
                $editTimeForm->get('puzzle')->addError(new FormError($this->translator->trans('edit_time_puzzle.choose_from_list')));
            } catch (PuzzleNotRevealedYet $refusal) {
                $editTimeForm->get('puzzle')->addError(new FormError($this->secretPuzzleRefusalMessage->notRevealedYet($refusal)));
            }
        }

        // "I didn't finish within the time limit" (docs/features/competitions-management/unfinished-results-plan.md): the
        // round with a limit of the form's competition + puzzle + solo/pair/team - the switch is offered only then (an
        // unfinished result always shows it). An unfinished submit is checked here first, errors on their fields
        $typedSeconds = SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds;
        $unfinishedState = $this->unfinishedResultForm->state(
            $data->mode,
            $data->competition,
            $isOtherBag ? null : $activePuzzle->puzzleId,
            $groupPlayers,
            $data->finishedAt,
            $data->isUnfinished(),
            $typedSeconds,
            // The result's own round: a puzzle several rounds share keeps it (shared-puzzles-and-divisions.md S3)
            $solvedPuzzle->roundId,
        );

        if ($editTimeForm->isSubmitted() && $data->isUnfinished()) {
            $this->unfinishedResultForm->check($editTimeForm, $unfinishedState, $data->piecesPlacedCount(), $typedSeconds, $data->timeLimitMinutesCount());
        }

        // The co-puzzler inputs live outside the Symfony form, so an empty one has to invalidate the form
        // explicitly - that is what makes render() answer 422 instead of a 200 Turbo Drive discards
        if ($isGroupPuzzlersValid === false && $editTimeForm->isSubmitted()) {
            $editTimeForm->addError(new FormError($this->translator->trans('forms.empty_group_player')));
        }

        if ($editTimeForm->isSubmitted() && PuzzlersGrouping::hasTooLongName($groupPlayers)) {
            $editTimeForm->addError(new FormError($this->translator->trans('forms.puzzler_name_too_long', ['%max%' => TeamComposition::LONGEST_GUEST_NAME])));
        }

        // docs/features/first-try-integrity.md + docs/features/duplicate-results.md (Layer 2)
        $firstTryResolution = FirstTryResolution::tryFrom($request->request->getString('first_try_resolution')) ?? FirstTryResolution::None;
        $duplicateConfirmed = $request->request->getString('duplicate_confirmed') === '1';
        $check = ResultEntryCheck::nothing();

        // Also when the form opens with the tag: an old duplicate gets its pointer to the conflicts page right away
        if ($isOtherBag === false && ($editTimeForm->isSubmitted() || $data->firstAttempt)) {
            $check = $this->firstTryFormCheck->forEditedResult(
                $player->playerId,
                $solvedPuzzle,
                $groupPlayers,
                $data->finishedAt,
                $data->firstAttempt,
                // Relax has no time to compare, nor an unfinished result (its total is never ranked)
                $data->mode === PuzzleAddMode::SpeedPuzzling && $data->isUnfinished() === false
                    ? SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds
                    : null,
                $activePuzzle->puzzleId,
            );

            if ($editTimeForm->isSubmitted() && $check->duplicateBlocks($duplicateConfirmed)) {
                $editTimeForm->addError(new FormError($this->translator->trans('duplicate_check.form_error')));

                $this->messageBus->dispatch(new RecordDuplicatePrevention(
                    playerId: $player->playerId,
                    kind: DuplicatePreventionKind::WarningShown,
                    timeId: $solvedPuzzle->timeId,
                    puzzleId: $activePuzzle->puzzleId,
                    via: SolvingTimeSource::Form,
                ));
            } elseif ($editTimeForm->isSubmitted() && $check->firstTryBlocks($firstTryResolution, $duplicateConfirmed)) {
                $editTimeForm->addError(new FormError($this->translator->trans('first_try.form_error')));
            }
        }

        // Time verification, the form's question (docs/features/suspicious-time-review.md, "Catch it while typing"): a
        // changed time, puzzle or group far off the tracker's own times is saved only after "Yes, it's right" - asked
        // of the tracker only; an entry left as it is was judged when it was saved, a failed check judges nothing.
        // pace_confirmed = the key of the values "Yes, it's right" was chosen for - stale once the form holds others
        $paceAnswer = $request->request->getString('pace_confirmed');
        $paceConfirmed = false;
        $paceCheck = null;

        if ($isOtherBag === false && $editTimeForm->isSubmitted() && $data->mode === PuzzleAddMode::SpeedPuzzling && $data->isUnfinished() === false) {
            $paceCheck = $this->suspiciousTimeFormCheck->forEditedResult(
                $player->playerId,
                $player->code,
                $solvedPuzzle,
                $groupPlayers,
                $data->finishedAt,
                SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds,
                $activePuzzle->puzzleId,
                groupViewer: $player,
                unboxed: $data->unboxed,
            );

            $paceConfirmed = $paceCheck?->isConfirmedBy($paceAnswer) === true;

            if ($paceCheck?->isRaised() === true && $paceConfirmed === false) {
                $editTimeForm->addError(new FormError($this->translator->trans('suspicious_time.form.error')));
            }
        }

        // An impossible time of a new bag, asked before the bag is made - like the add form for a new puzzle
        if (
            $editTimeForm->isSubmitted()
            && $bagAnswer?->newBag !== null
            && $data->mode === PuzzleAddMode::SpeedPuzzling
            && new SolvingTime($typedSeconds)->isTooFastFor($bagAnswer->newBag->piecesCount, PuzzlersGrouping::atMostPeople($groupPlayers))
        ) {
            $editTimeForm->addError(new FormError($this->translator->trans('forms.too_high_ppm')));
        }

        $firstTry = $check->firstTry;
        $newBagPhoto = null;

        if ($editTimeForm->isSubmitted() && $bagAnswer?->isRefused() === true) {
            $editTimeForm->addError(new FormError($this->translator->trans('puzzle_box.bags.tap')));
        } elseif ($editTimeForm->isSubmitted() && $bagAnswer?->newBag !== null) {
            $newBagPhoto = $this->photoForNewBag->of($request, $data->finishedPuzzlesPhoto, $solvedPuzzle, $player->playerId);

            if ($newBagPhoto === null) {
                $editTimeForm->get('finishedPuzzlesPhoto')->addError(new FormError($this->translator->trans('puzzle_box.bags.photo_missing')));
            }
        }

        if ($editTimeForm->isSubmitted() && $editTimeForm->isValid()) {
            if ($data->mode === PuzzleAddMode::Relax && $request->request->has('no_remember_date')) {
                $data->finishedAt = null;
            }

            // The cover as it is before the save - a photo of the row may keep it as another photo (result-photos.md)
            $coverBefore = $this->resultPhotosForm->coverBeforeEdit($request, $timeId);

            try {
                if ($bagAnswer?->newBag !== null && $newBagPhoto !== null) {
                    try {
                        $newBagId = $this->addFormBags->addNewBag($bagAnswer->newBag, $newBagId, $player->playerId, $user->getUserIdentifier(), $newBagPhoto, $data->finishedPuzzlesPhotoBrowserMetadata);
                    } finally {
                        // A file of its own, which a worker process would keep for good
                        unlink($newBagPhoto->getPathname());
                    }

                    $data->puzzle = $newBagId->toString();
                }

                // Didn't finish within the time limit: saved (or turned) unfinished through its own message; an
                // unfinished result switched off becomes a finished (or relax) one - the stored row says which, never
                // the request (docs/features/competitions-management/unfinished-results-plan.md, step 3 transitions)
                $this->messageBus->dispatch($data->isUnfinished()
                    ? $this->unfinishedEdit($user->getUserIdentifier(), $timeId, $groupPlayers, $data, $request->request->getString('team_name'), $firstTryResolution)
                    : EditPuzzleSolvingTime::fromFormData(
                        $user->getUserIdentifier(),
                        $timeId,
                        $groupPlayers,
                        $data,
                        $request->request->getString('team_name'),
                        $firstTryResolution,
                        // Only an answer to a same-day twin the check found counts as "saved anyway"
                        $duplicateConfirmed && $check->duplicates?->needsConfirmation() === true,
                        // Only an answer to a time the check raised is a confirmation
                        $paceCheck !== null && $paceConfirmed ? SuspiciousTimeFormCheck::confirmedExpectation($paceCheck->assessment) : null,
                        endsUnfinishedResult: $solvedPuzzle->isUnfinished(),
                    ),);

                // The photos stay until they expire: the same form sent again (the answer got lost) must find them
                // (docs/features/photo-uploads/README.md)

                $this->addFlash('success', $this->translator->trans('flashes.time_edited'));
                $this->moveResultToPuzzle->forget($request, $solvedPuzzle->timeId);

                // The result's other photos - a step of its own after the save, one that never throws
                $this->resultPhotosForm->saveSubmitted(
                    $request,
                    $timeId,
                    $player->playerId,
                    newResult: false,
                    coverBefore: $coverBefore,
                    // Photos nobody decided about yet (before the switch existed): the switch opened off for that
                    // reason only - left off, they stay undecided for Edit profile's "Show all older photos"
                    offLeavesUndecided: $solvedPuzzle->photosPublic === null && $solvedPuzzle->finishedPuzzlePhoto !== null,
                );

                // The photo of the box, for the moderators - the last step, one that never throws either
                $this->resultBoxPhoto->saveSubmitted($request, $bagAnswer?->whole->puzzleId ?? $activePuzzle->puzzleId, $player->playerId);

                // A new bag and the whole are one box: a suggestion for the moderators, it never throws
                $this->addFormSameBox->saveSubmitted($request, $bagAnswer?->newBag !== null ? $newBagId->toString() : null, []);

                if ($isModalRequest && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);
                    $this->addFlash(EditedResultInList::FLASH, $timeId);

                    return $this->render('edit-time_success_stream.html.twig');
                }

                return $this->redirect($this->resolveReturnUrl($context, $solvedPuzzle, $player));
            } catch (HandlerFailedException $exception) {
                $realException = $exception->getPrevious();

                if ($realException !== null && UnfinishedResultFields::refused($realException, $editTimeForm, $this->translator)) {
                    // Didn't finish within the time limit: a refusal of the unfinished result is on its field
                } elseif ($realException instanceof FirstTryAlreadyTaken) {
                    // Somebody saved a first try in the meantime - the notice explains what the handler saw
                    $editTimeForm->addError(new FormError($this->translator->trans('first_try.form_error')));
                    $firstTry = $realException->assessment;
                } elseif ($realException instanceof CanNotAssembleEmptyGroup) {
                    $editTimeForm->addError(new FormError($this->translator->trans('forms.empty_group_error')));
                } elseif ($realException instanceof SuspiciousPpm) {
                    $editTimeForm->addError(new FormError($this->translator->trans('forms.too_high_ppm')));
                } else {
                    throw $exception;
                }
            }
        }

        // Refused before it was used
        if ($newBagPhoto !== null && is_file($newBagPhoto->getPathname())) {
            unlink($newBagPhoto->getPathname());
        }

        $keptPhotos = $this->formPhotoStash->keep($editTimeForm, $restoredPhotos, $player->playerId, $browserPhotoMetadata);

        $templateParams = [
            'active_puzzle' => $bagAnswer->whole ?? $activePuzzle,
            // "What did you solve?" of a puzzle that comes in bags - null for every other one, and for who cannot move the result
            'bag_question' => $bagAnswer->question ?? ($canChangePuzzle ? $this->bagQuestions->forForm($activePuzzle, $player->playerId, editing: true) : null),
            'asks_for_bags' => $canChangePuzzle && $this->bagQuestionFeature->isOn(),
            'new_bag_id' => $newBagId->toString(),
            'can_change_puzzle' => $canChangePuzzle,
            'added_puzzle' => $addedPuzzle,
            'open_puzzle_picker' => $addedPuzzle === null && $this->moveResultToPuzzle->opensPicker($request),
            'add_missing_puzzle_url' => $canChangePuzzle ? $this->moveResultToPuzzle->addMissingUrl($request, $solvedPuzzle->timeId, $storedPuzzle->puzzleId) : null,
            // The picker lists no secret puzzle - a result already on one keeps it selectable
            'own_puzzle' => $canChangePuzzle ? [
                'brand' => $storedPuzzle->manufacturerId,
                'option' => $this->puzzleChoicesBuilder->build([$storedPuzzle], $request->getLocale())[0],
            ] : null,
            'chosen_puzzle_option' => $addedPuzzle !== null ? $this->puzzleChoicesBuilder->build([$addedPuzzle], $request->getLocale())[0] : null,
            'solved_puzzle' => $solvedPuzzle,
            'solving_time_form' => $editTimeForm,
            'suggested_seconds' => $solvedPuzzle->time !== null ? $suggestedSeconds : null,
            'selected_add_puzzle' => false,
            'selected_add_manufacturer' => false,
            'active_stopwatch' => null,
            // Somebody else's time: whoever tracked it stays in the group, shown as a chip that cannot be removed
            'copuzzler_picker' => $this->coPuzzlerPicker->formState(
                $groupPlayers,
                $solvedPuzzle->playerId === $player->playerId ? null : $solvedPuzzle->playerId,
                $player->playerId,
            ),
            'filled_team_name' => $request->request->getString('team_name'),
            'initial_mode' => $initialMode,
            'return_context' => $context->value,
            'return_url' => $this->resolveReturnUrl($context, $solvedPuzzle, $player),
            'return_title' => $this->resolveReturnTitle($context, $solvedPuzzle),
            'first_try' => $firstTry,
            'first_try_resolution' => $firstTryResolution->value,
            'duplicates' => $check->duplicates,
            'duplicate_confirmed' => $duplicateConfirmed,
            'pace_check' => $paceCheck,
            'pace_confirmed' => $paceConfirmed,
            'kept_photos' => $keptPhotos,
            // The photo row (up to 5 photos) - null while switched off: the single photo field, as before
            'result_photos' => $this->resultPhotosForm->forForm(
                $request,
                $player->playerId,
                $keptPhotos,
                editing: true,
                coverPath: $solvedPuzzle->finishedPuzzlePhoto,
                extraPaths: $solvedPuzzle->extraPhotos,
                // "Show to others" is the switch of whoever added the result: as decided, or - never decided - off for
                // photos it has (uploaded before the switch existed) and the player's default for its first photo
                public: $solvedPuzzle->playerId === $player->playerId
                    ? ($solvedPuzzle->photosPublic ?? ($solvedPuzzle->finishedPuzzlePhoto === null && $player->showNewResultPhotos))
                    : null,
            ),
            // "The box" beside it - null while switched off: the photo row as it is without
            'box_photo' => $this->resultBoxPhoto->forForm($request, $player->playerId, $bagAnswer?->whole->puzzleId ?? $activePuzzle->puzzleId),
            // Delete dialog warning: how much XP disappears with this solve (0 = hide line). Only the tracker gets the
            // dialog (docs/features/group-time-editing.md), so a group member editing the time costs no query
            'xp_delete_warning' => $solvedPuzzle->playerId === $player->playerId && $this->xpFeatureGate->isVisibleFor($player)
                ? max($this->getXpEntriesForSolve->totalForPlayerAndSolvingTime($player->playerId, $timeId), 0)
                : 0,
            // "I didn't finish within the time limit" - null when the form never asks it (unfinished-results-plan.md)
            'unfinished' => $unfinishedState,
        ];

        if ($isModalRequest) {
            return $this->render('edit-time_modal.html.twig', $templateParams);
        }

        return $this->render('edit-time.html.twig', $templateParams);
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function unfinishedEdit(
        string $userId,
        string $timeId,
        array $groupPlayers,
        EditPuzzleSolvingTimeFormData $data,
        string $teamName,
        FirstTryResolution $firstTryResolution,
    ): EditUnfinishedPuzzleSolvingTime {
        $piecesPlaced = $data->piecesPlacedCount();
        // The form refuses an unfinished submit without pieces placed (UnfinishedResultFields::validate())
        assert($piecesPlaced !== null);

        // `<uuid>` / `edition:<uuid>` link the competition explicitly, `series:<uuid>` is a series pick
        $competitionPick = CompetitionPick::tryFrom($data->competition);

        return new EditUnfinishedPuzzleSolvingTime(
            currentUserId: $userId,
            puzzleSolvingTimeId: $timeId,
            competitionId: $competitionPick?->competitionId(),
            piecesPlaced: $piecesPlaced,
            totalTime: $data->getTimeAsString(),
            comment: $data->comment,
            groupPlayers: $groupPlayers,
            finishedAt: $data->finishedAt,
            finishedPuzzlesPhoto: $data->finishedPuzzlesPhoto,
            firstAttempt: $data->firstAttempt,
            unboxed: $data->unboxed,
            teamName: $teamName,
            firstTryResolution: $firstTryResolution,
            puzzleId: $data->puzzle,
            seriesId: $competitionPick?->seriesId(),
            finishedPuzzlesPhotoBrowserMetadata: $data->finishedPuzzlesPhotoBrowserMetadata,
            // Used only while the round has no time limit (unfinished-results-plan.md "Typed time limit") - never with the
            // kill switch off (a page opened before the flip, a crafted POST)
            timeLimitMinutes: $this->unfinishedResultForm->isEnabled() ? $data->timeLimitMinutesCount() : null,
        );
    }

    /**
     * The "Competition / event" value a submit holds, read before the form is built: an edition picked by typing or
     * from the short list is offered again on a refused submit (only while publicly visible - GetSelectableCompetitions)
     */
    private function submittedCompetitionPick(Request $request): null|CompetitionPick
    {
        if ($request->isMethod('POST') === false) {
            return null;
        }

        $form = $request->request->all()['edit_puzzle_solving_time_form'] ?? null;
        $submitted = is_array($form) ? ($form['competition'] ?? null) : null;

        return is_string($submitted) ? CompetitionPick::tryFrom($submitted) : null;
    }

    private function resolveReturnUrl(EditTimeReturnContext $context, SolvedPuzzleDetail $solvedPuzzle, PlayerProfile $viewer): string
    {
        return match ($context) {
            EditTimeReturnContext::PuzzleDetail => $this->generateUrl('puzzle_detail', ['puzzleId' => $solvedPuzzle->puzzleId]),
            EditTimeReturnContext::TimeRecap => $this->generateUrl('added_time_recap', ['timeId' => $solvedPuzzle->timeId]),
            EditTimeReturnContext::Profile => $this->generateUrl('player_results', ['playerId' => $viewer->playerId]),
            EditTimeReturnContext::ReviewResults => $this->generateUrl('review_results') . '#awaiting-verification',
            EditTimeReturnContext::FirstTry => $this->generateUrl('review_results') . '#first-try',
        };
    }

    private function resolveReturnTitle(EditTimeReturnContext $context, SolvedPuzzleDetail $solvedPuzzle): string
    {
        return match ($context) {
            EditTimeReturnContext::PuzzleDetail => $solvedPuzzle->puzzleName,
            EditTimeReturnContext::TimeRecap => $this->translator->trans('added_time_recap.meta.title'),
            EditTimeReturnContext::Profile => $this->translator->trans('player_header.tabs.results'),
            EditTimeReturnContext::ReviewResults, EditTimeReturnContext::FirstTry => $this->translator->trans('review_results.page.title'),
        };
    }

    /**
     * `?suggested_seconds=` of a GET - a positive whole number of seconds, anything else is ignored - made for the
     * time `?suggested_for=`: only while the result still holds that time (a review page opened before an edit links
     * a suggestion for the time before it).
     */
    private static function suggestedSeconds(Request $request, null|int $currentSeconds): null|int
    {
        $value = $request->isMethod('GET') ? $request->query->getString('suggested_seconds') : '';
        $for = $request->isMethod('GET') ? $request->query->getString('suggested_for') : '';

        if (preg_match('/^[1-9][0-9]{0,6}$/', $value) !== 1 || $currentSeconds === null || $for !== (string) $currentSeconds) {
            return null;
        }

        return (int) $value;
    }
}
