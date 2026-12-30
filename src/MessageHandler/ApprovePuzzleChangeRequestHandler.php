<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\ArtistProposals;
use SpeedPuzzling\Web\Services\ChangeRequestCreatedBrandSettler;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzleOriginalImageArchive;
use SpeedPuzzling\Web\Exceptions\PuzzleImageChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleOriginalImageNotArchived;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Services\PuzzlePictures\PuzzleBoxPicture;
use SpeedPuzzling\Web\Value\PictureAnswer;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Services\PuzzleRecordUpdater;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\BoxPictureChoice;
use SpeedPuzzling\Web\Value\PuzzleImageChoice;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Services\OutdatedPuzzleRequests;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Approves a puzzle change request. The admin review sends the whole puzzle as the reviewer wants it
 * (proposed fields or not, image kept, proposed or uploaded); the internal API names the proposed fields
 * to apply as proposed. Both end up as PuzzleRecordValues, saved by PuzzleRecordUpdater. The other names are
 * always applied as a diff (docs/features/puzzle-names/README.md, "Writing names and codes"): the review's list
 * against the list it was loaded with, the proposal against the list when it was proposed.
 *
 * Everything is validated before the first change: a handler that throws after
 * mutating still has its changes flushed by a later flush in the same request.
 */
#[AsMessageHandler]
readonly final class ApprovePuzzleChangeRequestHandler
{
    public function __construct(
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private PuzzleRecordUpdater $puzzleRecordUpdater,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ChangeRequestCreatedBrandSettler $changeRequestCreatedBrandSettler,
        private OutdatedPuzzleRequests $outdatedPuzzleRequests,
        private MessageBusInterface $messageBus,
        private PuzzleOriginalImageArchive $puzzleOriginalImageArchive,
        private ArtistProposals $artistProposals,
        private PuzzleBoxPicture $puzzleBoxPicture,
    ) {
    }

    /**
     * @throws PuzzleChangeRequestNotFound
     * @throws PuzzleChangeRequestAlreadyReviewed
     * @throws ModerationItemWithTheTeam
     * @throws PuzzleNotFound
     * @throws PlayerNotFound
     * @throws ManufacturerNotFound
     * @throws InvalidPuzzleValues
     * @throws PuzzleImageChangedMeanwhile an image pipeline proposal of a picture the puzzle no longer has
     * @throws PuzzleOriginalImageNotArchived
     * @throws PuzzleIsStillSecret
     * @throws BoxPictureChangedMeanwhile
     */
    public function __invoke(ApprovePuzzleChangeRequest $message): void
    {
        $changeRequest = $this->puzzleChangeRequestRepository->get($message->changeRequestId);

        // The message was locked on this puzzle - another one would not keep concurrent saves apart
        if ($changeRequest->puzzle->id->toString() !== strtolower($message->puzzleId)) {
            throw new PuzzleChangeRequestNotFound();
        }

        if ($changeRequest->status !== PuzzleReportStatus::Pending) {
            throw new PuzzleChangeRequestAlreadyReviewed();
        }

        $puzzle = $this->puzzleRepository->get($changeRequest->puzzle->id->toString());
        $reviewer = $this->playerRepository->get($message->reviewerId);
        // Passed to the team by a moderator ("Not sure") - only an admin decides it now
        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::ChangeRequest, $message->changeRequestId, $reviewer, $message->decisionSource);

        // The internal API answers by the request's own word for its picture
        if ($message->reviewed === null && $message->picture === null && $changeRequest->proposedImage !== null) {
            $this->assertPictureTakenAsMeant($changeRequest, $puzzle, $message);
        }

        $values = $message->reviewed !== null
            ? self::reviewedValues($message->reviewed, $message->reviewedFrom, $puzzle)
            : self::proposedValues($changeRequest, $puzzle, $message, $this->artistProposals);

        // "This picture is wrong" approved means that the picture goes, whoever approves it and whatever else is saved. Only
        // the picture it was said about: with another one by now it is refused (BoxPictureChangedMeanwhile)
        if ($changeRequest->wrongBoxPicture !== null) {
            if ($message->reviewed === null && in_array(PuzzleProposalField::BoxImageWrong->value, $message->selectedFields, true) === false) {
                throw new InvalidPuzzleValues('It says that the box picture is wrong - select "boxImageWrong" to take the picture away, or reject it.');
            }

            $values = $values->withBoxPicture(BoxPictureChange::remove($changeRequest->wrongBoxPicture));
        }

        // As they will be saved: what the player reads and the log keeps depends on it
        $values = $values->withBoxPhotoAsOnlyPicture($puzzle);
        $proposedIsBoxPicture = $values->boxPicture?->choice === BoxPictureChoice::FromProposal;

        $brandBefore = $puzzle->manufacturer;

        $archivePath = null;
        $newMainPicture = $values->image !== PuzzleImageChoice::Keep;
        $pipelinePictureChange = $changeRequest->source === PuzzleChangeRequestSource::ImagePipeline
            && ($newMainPicture || $proposedIsBoxPicture);

        // The image pipeline's proposal was made from one picture (a crop of it) - a puzzle with another picture by now
        // (or none) must not get it: refused before anything changed
        if ($pipelinePictureChange && $changeRequest->sourceImageFingerprint !== null) {
            $currentFingerprint = $puzzle->image !== null ? PuzzleImageFingerprint::of($puzzle->image) : null;

            if ($currentFingerprint !== $changeRequest->sourceImageFingerprint) {
                throw new PuzzleImageChangedMeanwhile($currentFingerprint);
            }
        }

        // An automated proposal replaces a picture only once it is kept in the originals archive - a failed copy refuses
        // the approval before anything changed (a copy left behind by a refusal further on only keeps the same picture)
        if ($pipelinePictureChange && $newMainPicture && $puzzle->image !== null) {
            $archivePath = $this->puzzleOriginalImageArchive->archive($puzzle);
        }

        // Validates every value before it changes anything
        $change = $this->puzzleRecordUpdater->update(
            $puzzle,
            $values,
            $changeRequest->proposedImage,
            $changeRequest->proposedImageRatio,
            // Only an admin corrects a secret competition puzzle before its reveal
            allowSecret: $reviewer->isAdmin,
            proposedImageUploadMetadata: $changeRequest->proposedImageUploadMetadata(),
            // A new artist's name came from the player who proposed it - or, in a request proposing no artists, from
            // the reviewer typing it in the review
            artistsAddedBy: $changeRequest->proposedChanges()->changes(PuzzleProposalField::Artists) ? $changeRequest->reporter : $reviewer,
            // Whose photo it is; the old main picture and a crop of the image pipeline are nobody's
            boxPictureAddedBy: $proposedIsBoxPicture && $changeRequest->source === PuzzleChangeRequestSource::Player
                ? $changeRequest->reporter
                : $reviewer,
        );

        $changeRequest->approve($reviewer, $this->clock->now(), proposedImageUsed: $values->image === PuzzleImageChoice::Proposed);

        if ($archivePath !== null) {
            $changeRequest->originalArchived($archivePath);
        }

        $details = ['image' => $values->image->value]
            + ($values->boxPicture !== null ? ['boxPicture' => $values->boxPicture->choice->value] : [])
            + $change + ($archivePath !== null ? ['originalArchivePath' => $archivePath] : []);

        if ($message->reviewed === null) {
            $overrides = [];

            if ($message->alternativeNamesOverride !== null) {
                $overrides['alternativeNames'] = $message->alternativeNamesOverride->toArray();
            }

            if ($message->nameLanguageOverride !== false) {
                $overrides['nameLanguage'] = $message->nameLanguageOverride;
            }

            $details = ['selectedFields' => $message->selectedFields]
                + ($overrides !== [] ? ['overrides' => $overrides] : [])
                + $details;
        }

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::ChangeRequestApproved,
            decidedBy: $reviewer,
            source: $message->decisionSource,
            puzzleId: $puzzle->id,
            puzzleName: $puzzle->name,
            changeRequestId: $changeRequest->id,
            note: $message->decisionNote,
            details: $details,
        );

        // After the decision above: a brand the proposal created is approved (a rename merges the emptied brand into
        // it) or, unused, deleted
        $this->changeRequestCreatedBrandSettler->settle($changeRequest, $brandBefore, $reviewer, $message->decisionSource);

        // Another pending proposal of the puzzle may ask for nothing more than this one did
        $this->outdatedPuzzleRequests->afterRecordChange($puzzle);

        // Nobody is told about their own decision - the internal API files and approves in one player's name
        if ($changeRequest->reporter->id->equals($reviewer->id) === false) {
            $notification = new Notification(
                id: Uuid::uuid7(),
                player: $changeRequest->reporter,
                // Said only when it is news: who sent a photo of the box knows where it goes
                type: $proposedIsBoxPicture && $changeRequest->proposesBoxPicture() === false ? NotificationType::PuzzleChangeRequestPictureIsBox : NotificationType::PuzzleChangeRequestApproved,
                notifiedAt: $this->clock->now(),
                targetChangeRequest: $changeRequest,
            );
            $this->entityManager->persist($notification);
        }

        // Karma (docs/features/karma.md): the proposer, the moderator - and the puzzle's adder, an EAN may have come
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($changeRequest->reporter, $reviewer, $puzzle->addedByUser));

        // Librarian counts accepted proposals - the proposer sees the tier now, not after the nightly evaluation
        $this->messageBus->dispatch(new RecalculateBadgesForPlayer($changeRequest->reporter->id->toString()));
    }

    /**
     * @throws PuzzleIsStillSecret A hidden puzzle gets no box picture, and its photo must not become the main one instead
     * @throws InvalidPuzzleValues
     */
    private function assertPictureTakenAsMeant(PuzzleChangeRequest $changeRequest, Puzzle $puzzle, ApprovePuzzleChangeRequest $message): void
    {
        if ($changeRequest->proposesBoxPicture()) {
            if (self::takesPicture($message)) {
                $this->puzzleBoxPicture->assertPuzzleShown($puzzle);
            }

            return;
        }

        // Beside "image" it is a caller that selects every field: one the request does not change counts for nothing
        if (
            in_array(PuzzleProposalField::BoxImage->value, $message->selectedFields, true)
            && in_array(PuzzleProposalField::Image->value, $message->selectedFields, true) === false
        ) {
            throw new InvalidPuzzleValues('The proposed picture is meant as the main one - select "image", not "boxImage".');
        }
    }

    private static function takesPicture(ApprovePuzzleChangeRequest $message): bool
    {
        return array_intersect([PuzzleProposalField::Image->value, PuzzleProposalField::BoxImage->value], $message->selectedFields) !== [];
    }

    /**
     * The admin review's values - its other names applied as a diff against the ones it was loaded with.
     */
    private static function reviewedValues(PuzzleRecordValues $reviewed, null|PuzzleNames $reviewedFrom, Puzzle $puzzle): PuzzleRecordValues
    {
        if ($reviewedFrom === null) {
            return $reviewed;
        }

        return new PuzzleRecordValues(
            name: $reviewed->name,
            nameLanguage: $reviewed->nameLanguage,
            alternativeNames: $reviewed->alternativeNames->diff($reviewedFrom)->applyTo($puzzle->alternativeNames()),
            manufacturerId: $reviewed->manufacturerId,
            piecesCount: $reviewed->piecesCount,
            eans: $reviewed->eans,
            brandCodes: $reviewed->brandCodes,
            image: $reviewed->image,
            uploadedImage: $reviewed->uploadedImage,
            recordVersion: $reviewed->recordVersion,
            eanAbsent: $reviewed->eanAbsent,
            // The review's picker - the proposed artists prefilled (PuzzleRecordFormData::fromChangeRequest()); null
            // from a form without the field keeps them as they are
            artists: $reviewed->artists,
            boxPicture: $reviewed->boxPicture,
        );
    }

    /**
     * The internal API's selectedFields: those fields as proposed (or as overridden), everything else as the puzzle
     * has it now. A selected field the proposal does not change (PuzzleProposalChanges - its snapshot holds the puzzle
     * as it was) keeps the puzzle's value too: several proposals of one puzzle may wait at once, each changing other
     * fields, and approving one never reverts what another changed meanwhile. The other names, the EANs and the brand
     * codes are applied as a diff against the list when proposed.
     */
    private static function proposedValues(
        PuzzleChangeRequest $changeRequest,
        Puzzle $puzzle,
        ApprovePuzzleChangeRequest $message,
        ArtistProposals $artistProposals,
    ): PuzzleRecordValues {
        $changes = $changeRequest->proposedChanges();
        $selected = static fn (string $field): bool => in_array($field, $message->selectedFields, true);
        $applied = static fn (PuzzleProposalField $field): bool => $selected($field->value) && $changes->changes($field);

        $manufacturer = $applied(PuzzleProposalField::Manufacturer)
            ? ($changeRequest->proposedManufacturer ?? $puzzle->manufacturer)
            : $puzzle->manufacturer;

        $alternativeNames = $puzzle->alternativeNames();

        if ($selected('alternativeNames')) {
            $proposedNames = $message->alternativeNamesOverride !== null
                ? $message->alternativeNamesOverride->diff(PuzzleNames::fromArray($changeRequest->originalAlternativeNames ?? []))
                : $changeRequest->proposedNamesDiff();

            $alternativeNames = $proposedNames->applyTo($alternativeNames);
        }

        $nameLanguage = $puzzle->nameLanguage;

        if ($selected('nameLanguage') && $message->nameLanguageOverride !== false) {
            $nameLanguage = $message->nameLanguageOverride;
        } elseif ($applied(PuzzleProposalField::NameLanguage)) {
            $nameLanguage = $changeRequest->proposedNameLanguage;
        }

        // The request says which of the two its picture is meant to be: a caller from before the box pictures says "image"
        // for a photo of the box too
        $picture = $changeRequest->proposedImage !== null && self::takesPicture($message)
            ? $message->picture ?? ($changeRequest->proposesBoxPicture() ? PictureAnswer::NewIsBox : PictureAnswer::NewMain)
            : PictureAnswer::Keep;

        return new PuzzleRecordValues(
            name: $applied(PuzzleProposalField::Name) ? ($changeRequest->proposedName ?? $puzzle->name) : $puzzle->name,
            nameLanguage: $nameLanguage,
            alternativeNames: $alternativeNames,
            manufacturerId: $manufacturer?->id->toString(),
            piecesCount: $applied(PuzzleProposalField::PiecesCount) ? ($changeRequest->proposedPiecesCount ?? $puzzle->piecesCount) : $puzzle->piecesCount,
            // What it adds and removes - a code that came since stays (a proposed '' removes the codes there were then)
            eans: $applied(PuzzleProposalField::Ean) ? $changeRequest->eansOnApproval() : $puzzle->eans(),
            brandCodes: $applied(PuzzleProposalField::IdentificationNumber)
                ? $changeRequest->brandCodesOnApproval()
                : $puzzle->brandCodes(),
            image: $picture->image(),
            boxPicture: $picture->boxPicture($message->boxPictureShown),
            recordVersion: $message->recordVersion,
            // "No barcode on the box" - refused when the puzzle has an EAN by now (PuzzleRecordUpdater)
            eanAbsent: $applied(PuzzleProposalField::EanAbsent) ? true : null,
            // The proposed artists - a new name is created now (ArtistResolver), an artist deleted since by its name;
            // null keeps the puzzle's
            artists: $applied(PuzzleProposalField::Artists) && $changeRequest->proposedArtists() !== null
                ? $artistProposals->choicesToApply($changeRequest->proposedArtists())
                : null,
        );
    }
}
