<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\SuggestionWaitsAlready;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingSuggestions;
use SpeedPuzzling\Web\FormData\ProposePuzzleChangesFormData;
use SpeedPuzzling\Web\FormData\ReportDuplicatePuzzleFormData;
use SpeedPuzzling\Web\FormType\ProposePuzzleChangesFormType;
use SpeedPuzzling\Web\FormType\ReportDuplicatePuzzleFormType;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleRecord;
use SpeedPuzzling\Web\Services\ArtistProposals;
use SpeedPuzzling\Web\Results\FiledPuzzleSuggestions;
use SpeedPuzzling\Web\Services\PuzzlePictures\BoxPictureToSuggest;
use SpeedPuzzling\Web\Services\OtherPuzzlesWithBarcode;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WaitingSuggestionWords;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class ProposeChangesController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleOverview $getPuzzleOverview,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly GetPendingPuzzleProposals $getPendingPuzzleProposals,
        private readonly GetPuzzleRecord $getPuzzleRecord,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly ArtistProposals $artistProposals,
        private readonly WaitingSuggestionWords $waitingSuggestionWords,
        private readonly BoxPictureToSuggest $boxPictureToSuggest,
        private readonly OtherPuzzlesWithBarcode $otherPuzzlesWithBarcode,
        private readonly PuzzleChoicesBuilder $puzzleChoicesBuilder,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/navrhnout-zmenu',
            'en' => '/en/puzzle/{puzzleId}/suggest-change',
            'es' => '/es/puzzle/{puzzleId}/sugerir-cambio',
            'ja' => '/ja/puzzle/{puzzleId}/suggest-change',
            'fr' => '/fr/puzzle/{puzzleId}/suggerer-modification',
            'de' => '/de/puzzle/{puzzleId}/aenderung-vorschlagen',
        ],
        name: 'puzzle_suggest_change',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(
        Request $request,
        string $puzzleId,
    ): Response {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        assert($loggedPlayer !== null);

        $puzzle = $this->getPuzzleOverview->byId($puzzleId);

        // What waits for a moderator already is shown under its field, every field stays open; while a duplicate report
        // waits the form says so - a merge takes the suggestion along
        $locks = $this->getPendingPuzzleProposals->locks($puzzleId);
        $answer = null;
        $noRoomForBoth = false;
        $boxPictureChanged = false;

        // Every name with its language - the overview has the names, not the main title's language
        $record = $this->getPuzzleRecord->byId($puzzleId) ?? throw new PuzzleNotFound();

        $proposeFormData = ProposePuzzleChangesFormData::forPuzzle($record, $puzzle);

        $boxPictureNow = $this->boxPictureToSuggest->now($puzzleId);
        $proposeForm = $this->createForm(ProposePuzzleChangesFormType::class, $proposeFormData, ['with_box_photo' => $boxPictureNow !== null]);

        // Create report form for display (handled by ReportDuplicatePuzzleController on POST)
        $activeTab = $request->query->getString('tab', 'propose');
        $picked = null;

        // "Is it the same puzzle?" after a scanned barcode: the other puzzle that has it is picked already
        if ($activeTab === 'report' && $request->query->getString('ean') !== '') {
            $other = strtolower($request->query->getString('other'));
            $picked = array_find(
                $this->otherPuzzlesWithBarcode->than($puzzleId, $request->query->getString('ean')),
                static fn (PuzzleOverview $puzzle): bool => $puzzle->puzzleId === $other,
            );
        }

        $reportFormData = new ReportDuplicatePuzzleFormData();
        $reportFormData->selectedManufacturerId = $picked?->manufacturerId;
        $reportFormData->selectedPuzzleId = $picked?->puzzleId;
        $reportForm = $this->createForm(ReportDuplicatePuzzleFormType::class, $reportFormData);

        // A photo kept from a refused submit comes back as an upload (FormPhotoStash)
        $restoredPhotos = $this->formPhotoStash->restore($request, $proposeForm, $loggedPlayer->playerId);
        $proposeForm->handleRequest($request);
        $this->formPhotoStash->reportLost($proposeForm, $restoredPhotos);

        // The proposal is compared with - and its names applied as a diff against - the puzzle the player saw. When it
        // changed since (a form without a version comes from the release before), the player looks at it again
        if ($proposeForm->isSubmitted() && $proposeForm->isValid() && $proposeFormData->recordVersion !== $record->recordVersion()) {
            $proposeForm->addError(new FormError($this->translator->trans('puzzle_names.record_changed_meanwhile')));
        }

        // Handle propose changes submission
        if ($proposeForm->isSubmitted() && $proposeForm->isValid()) {
            /** @var ProposePuzzleChangesFormData $formData */
            $formData = $proposeForm->getData();

            $proposedName = $formData->names->mainTitle();

            // The other names as the puzzle would keep them next to the proposed main title, and its language
            $namesChanged = $formData->names->nameLanguage !== $record->nameLanguage
                || $formData->names->toPuzzleNames()->cleanedFor($proposedName)->diff($record->alternativeNames)->isEmpty() === false;

            // The artists as the proposal would store them (a typed name an artist has is that artist) - an artist
            // merged or deleted while the form was open comes back as a field error, nothing is filed
            $artistsChanged = false;
            $artistsRefused = false;

            if ($formData->artists !== null) {
                try {
                    $artistsChanged = $this->artistProposals->normalize(ArtistChoices::fromSubmitted($formData->artists))
                        ->equals(ChangeRequestArtists::fromPuzzleArtists($record->artists)) === false;
                } catch (InvalidPuzzleValues) {
                    $artistsRefused = true;
                    $proposeForm->get('artists')->addError(new FormError($this->translator->trans('puzzle_report.form.artists_invalid')));
                }
            }

            // A new photo, or the current picture turned
            $proposesPicture = $formData->photo !== null || ($puzzle->puzzleImage !== null && $formData->turnOfCurrentPicture() !== null);

            // The codes compared in their canonical form - the inputs show them as displayed (a UPC with its 12th digit)
            $otherChanges = $formData->brand !== $puzzle->manufacturerId
                || $formData->piecesCount !== $puzzle->piecesCount
                || $formData->eanList()->toStored() !== EanList::fromStored($puzzle->puzzleEan)->toStored()
                || $formData->brandCodeList()->toStored() !== BrandCodeList::fromStored($puzzle->puzzleIdentificationNumber)->toStored()
                || $proposesPicture
                || $formData->boxPhoto !== null
                || $formData->wrongBoxPicture !== null
                || ($formData->eanAbsent && $record->eanAbsent === false)
                || $artistsChanged;

            // Check if any values actually changed
            $hasChanges = $proposedName !== $record->name || $namesChanged || $otherChanges;

            // A refused artist has its field error already - the form comes back with everything typed
            if ($artistsRefused === false) {
                try {
                    return $this->submit($request, $formData, $puzzleId, $loggedPlayer->playerId, $record, $hasChanges, $namesChanged, $artistsChanged, $restoredPhotos);
                } catch (SuggestionWaitsAlready $exception) {
                    // Nothing to correct - somebody, or they themselves, suggested the same. What they typed stays
                    $answer = $this->translator->trans('puzzle_report.waiting.already', ['%value%' => $this->waitingSuggestionWords->line($exception->values)]);
                } catch (BoxPictureChangedMeanwhile) {
                    // What was called wrong is gone or another one by now: nothing was sent, they look at it again
                    $boxPictureChanged = true;
                } catch (TooManyWaitingSuggestions $exception) {
                    // Room for one of the two only: nothing was sent, said at the picture that is the second one
                    $noRoomForBoth = $exception->room > 0;
                    $answer = $noRoomForBoth ? null : $this->translator->trans('puzzle_report.waiting.too_many', ['%count%' => TooManyWaitingSuggestions::MAX]);
                }
            }
        }

        $keptPhotos = $this->formPhotoStash->keep($proposeForm, $restoredPhotos, $loggedPlayer->playerId);

        // After the photos are kept: nothing is wrong with the photo itself, and one with an error is not
        if ($noRoomForBoth) {
            $aboutPhoto = $proposeFormData->boxPhoto !== null;
            $proposeForm->get($aboutPhoto ? 'boxPhoto' : 'wrongBoxPicture')
                ->addError(new FormError($this->translator->trans($aboutPhoto ? 'puzzle_report.waiting.room_for_one' : 'puzzle_report.waiting.room_for_one_wrong')));
        }

        if ($boxPictureChanged) {
            $proposeForm->addError(new FormError($this->translator->trans('puzzle_report.form.box_changed_meanwhile')));
        }

        $templateParams = [
            'puzzle' => $puzzle,
            'propose_form' => $proposeForm,
            'report_form' => $reportForm,
            'puzzle_id' => $puzzleId,
            'active_tab' => $activeTab,
            // The puzzle page asks for one thing: the form opens at its field
            'opens_at' => in_array($request->query->getString('field'), ['ean', 'photo'], true) ? $request->query->getString('field') : null,
            'selected_duplicate_option' => $picked === null ? null : ($this->puzzleChoicesBuilder->build([$picked], $request->getLocale())[0] ?? null),
            'locks' => $locks,
            'suggestions' => $this->waitingSuggestionWords->forForm($locks, $loggedPlayer->playerId),
            // Not filed, and nothing is wrong with the form
            'answer' => $answer,
            'kept_photos' => $keptPhotos,
            'box_picture_now' => $boxPictureNow,
        ];

        // Determine if form has validation errors (for proper Turbo handling)
        $hasErrors = $answer !== null || ($proposeForm->isSubmitted() && !$proposeForm->isValid());

        $statusCode = $hasErrors ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;

        // Turbo Frame request - return frame content only
        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('puzzle-report/modal.html.twig', $templateParams, new Response('', $statusCode));
        }

        // Non-Turbo request: return full page for progressive enhancement
        return $this->render('puzzle-report/propose_changes.html.twig', $templateParams, new Response('', $statusCode));
    }

    /**
     * A valid proposal: filed - or "nothing changed" when it changes nothing.
     *
     * @throws SuggestionWaitsAlready
     * @throws BoxPictureChangedMeanwhile
     * @throws TooManyWaitingSuggestions
     *
     * @param array<string, null|string> $restoredPhotos
     */
    private function submit(
        Request $request,
        ProposePuzzleChangesFormData $formData,
        string $puzzleId,
        string $playerId,
        PuzzleRecord $record,
        bool $hasChanges,
        bool $namesChanged,
        bool $artistsChanged,
        array $restoredPhotos,
    ): Response {
        if (!$hasChanges) {
            $warningMessage = $this->translator->trans('puzzle_report.flash.no_changes');

            // From the window only: the full page answered with a stream stays on its form (.claude/rules/frontend.md)
            if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->render('puzzle-report/_stream.html.twig', [
                    'puzzle_id' => $puzzleId,
                    'message' => $warningMessage,
                    'type' => 'warning',
                ]);
            }

            $this->addFlash('warning', $warningMessage);

            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
        }

        $envelope = $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: Uuid::uuid7()->toString(),
            puzzleId: $puzzleId,
            reporterId: $playerId,
            proposedName: $formData->names->mainTitle(),
            proposedBrand: $formData->brand,
            proposedPiecesCount: $formData->piecesCount,
            proposedEans: $formData->eanList(),
            proposedBrandCodes: $formData->brandCodeList(),
            proposedPhoto: $formData->photo,
            // What the player saw - the record version checked before equals it
            originalAlternativeNames: $record->alternativeNames,
            originalNameLanguage: $record->nameLanguage,
            proposedAlternativeNames: $namesChanged ? $formData->names->toPuzzleNames() : null,
            proposedNameLanguage: $formData->names->nameLanguage,
            proposedEanAbsent: $formData->eanAbsent,
            proposedArtists: $artistsChanged && $formData->artists !== null ? ArtistChoices::fromSubmitted($formData->artists) : null,
            turnCurrentPicture: $formData->turnOfCurrentPicture(),
            proposedBoxPhoto: $formData->boxPhoto,
            boxChangeRequestId: $formData->boxPhoto !== null || $formData->wrongBoxPicture !== null ? Uuid::uuid7()->toString() : null,
            wrongBoxPictureFingerprint: $formData->wrongBoxPicture,
        ));

        $this->formPhotoStash->forget($restoredPhotos, $playerId);

        $filed = $envelope->last(HandledStamp::class)?->getResult();
        assert($filed instanceof FiledPuzzleSuggestions);
        $message = $this->translator->trans($filed->count > 1 ? 'puzzle_report.flash.changes_submitted_two' : 'puzzle_report.flash.changes_submitted');

        if ($filed->waitedAlready !== []) {
            $message .= ' ' . $this->translator->trans('puzzle_report.waiting.rest_filed', ['%fields%' => $this->waitingSuggestionWords->labels($filed->waitedAlready)]);
        }

        // From the window only: the full page answered with a stream stays on its form (.claude/rules/frontend.md)
        if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'message' => $message,
                'mark_improvement_row' => true,
                'proposed_ean' => $formData->eanList()->isEmpty() === false,
                'proposed_image' => $formData->photo !== null || $formData->turnOfCurrentPicture() !== null,
            ]);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }
}
