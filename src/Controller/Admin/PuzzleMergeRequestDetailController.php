<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Query\GetPuzzleBoxAnswers;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestNotFound;
use SpeedPuzzling\Web\FormData\PuzzleMergeReviewFormData;
use SpeedPuzzling\Web\FormData\PuzzleNamesFormData;
use SpeedPuzzling\Web\FormType\PuzzleMergeReviewFormType;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Query\GetPuzzleMergeRequests;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzlePictures;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Results\PuzzleMergeRequestOverview;
use SpeedPuzzling\Web\Results\MergeBoxPictures;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleRecord;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\PuzzleMergeOverlap;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\MergeRequestPuzzles;
use SpeedPuzzling\Web\Value\NamedPuzzle;
use SpeedPuzzling\Web\Value\PuzzleMergeNames;
use SpeedPuzzling\Web\Value\PuzzleNameLanguageChoices;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\ModerationReturn;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-type MergedData array{
 *     eans: EanList,
 *     brand_codes: BrandCodeList,
 *     pieces_counts: list<int>,
 *     images: array<string, string>,
 *     manufacturers: array<string, string>,
 *     survivor_puzzle_id: null|string,
 *     total_solved_times: int,
 *     differs: array{name: bool, brand: bool, pieces: bool, ean: bool, code: bool},
 * }
 *
 * The review of a merge request: the reported puzzles side by side, which one keeps its address, and the merged
 * puzzle's record - every name of all of them in the names editor, started from the union with the languages the
 * reporter gave (PuzzleMergeNames), one of their images or a new photo. The form posts back here, so a refused one
 * comes back with what was typed - an uploaded photo included (FormPhotoStash); it carries every puzzle's record
 * version, so a puzzle saved in between refuses the merge.
 *
 * A request a moderator passed to the team ("Not sure", docs/features/moderation-escalation.md) shows a moderator the
 * reported puzzles without the review form - only an admin decides it.
 */
final class PuzzleMergeRequestDetailController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleMergeRequests $getPuzzleMergeRequests,
        private readonly GetPuzzleOverview $getPuzzleOverview,
        private readonly GetPuzzleRecord $getPuzzleRecord,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private readonly GetPuzzleHistory $getPuzzleHistory,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly DecidedMeanwhile $decidedMeanwhile,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly PuzzleMergeOverlap $puzzleMergeOverlap,
        private readonly IsHintDismissed $isHintDismissed,
        private readonly GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
        private readonly GetPuzzleChangeRequests $getPuzzleChangeRequests,
        private readonly GetPuzzlePictures $getPuzzlePictures,
    ) {
    }

    #[Route(
        path: '/admin/puzzle-merge-requests/{id}',
        name: 'admin_puzzle_merge_request_detail',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $id): Response
    {
        $mergeRequest = $this->getPuzzleMergeRequests->byId($id) ?? throw new PuzzleMergeRequestNotFound();

        // The reported puzzles as they are now: one merged into another puzzle meanwhile is that puzzle, one deleted
        // without a merge is left out (MergeRequestPuzzles). One statement each for every puzzle's overview and its
        // stored record (the image of a puzzle under embargo included - the record version)
        $reportedPuzzles = MergeRequestPuzzles::resolve(
            $mergeRequest->reportedDuplicatePuzzleIds,
            $this->getCurrentPuzzleIds->of($mergeRequest->reportedDuplicatePuzzleIds),
        );
        $currentPuzzleIds = $reportedPuzzles->currentIds();
        $overviews = $this->getPuzzleOverview->byIds($currentPuzzleIds);
        $storedRecords = $this->getPuzzleRecord->byIds($currentPuzzleIds);
        $puzzles = [];
        $records = [];

        foreach ($currentPuzzleIds as $puzzleId) {
            $puzzle = $overviews[$puzzleId] ?? null;
            $record = $storedRecords[$puzzleId] ?? null;

            if ($puzzle !== null && $record !== null) {
                $puzzles[] = $puzzle;
                $records[$puzzle->puzzleId] = $record;
            }
        }

        $mergedData = $this->collectMergedData($puzzles);
        $pending = $mergeRequest->status === PuzzleReportStatus::Pending;
        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        // Passed to the team ("Not sure") - a moderator only looks
        $escalation = $pending ? $this->getModerationEscalations->latestOf(EscalationSubject::MergeRequest, $mergeRequest->id) : null;
        $locked = $escalation?->isOpen() === true && $isAdmin === false;

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        $parameters = [
            'request' => $mergeRequest,
            'puzzles' => $puzzles,
            'records' => $records,
            'merged_data' => $mergedData,
            'reported_languages' => $this->reportedLanguageLabels($mergeRequest),
            // What happened to reported puzzles meanwhile - the decided request's own merge is no news
            'merged_meanwhile' => $pending ? $this->mergedMeanwhile($reportedPuzzles) : [],
            // Known as different puzzles that come in one box - merging them stays possible, with a warning
            'shared_box' => $pending && count($puzzles) > 1 ? $this->getPuzzleBoxAnswers->boxOfAll(array_keys($records)) : null,
            // They move along with a merge, so the moderator knows about them before deciding
            'waiting_changes' => $pending ? $this->getPuzzleChangeRequests->pendingOfPuzzles(array_keys($records), includeSecret: $isAdmin) : [],
            'gone_count' => $pending ? count($reportedPuzzles->gone()) : 0,
            'form' => null,
            'escalation' => $escalation,
            'locked' => $locked,
            'can_escalate' => $pending && $isAdmin === false && $escalation?->isOpen() !== true,
            // Who else has it open right now (docs/features/moderation-presence.md)
            'present_moderators' => $pending ? $this->getModerationPresence->othersOn(
                EscalationSubject::MergeRequest,
                $mergeRequest->id,
                $player->playerId,
            ) : [],
            // Who has results on more than one of the puzzles, and what the merge will do with them - whoever reviews
            // "Always verify" collapsed once the reviewer clicked "Got it"
            'traps_dismissed' => $pending && $this->trapsDismissed(),
            'overlap' => $pending && count($puzzles) > 1
                ? $this->puzzleMergeOverlap->of(array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $puzzles))
                : null,
        ];

        if ($locked) {
            if ($request->isMethod('POST')) {
                $this->addFlash('warning', (new ModerationItemWithTheTeam())->getMessage());

                return $this->redirectToRoute('admin_puzzle_merge_request_detail', ['id' => $mergeRequest->id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
            }

            return $this->render('admin/puzzle_merge_request_detail.html.twig', $parameters);
        }

        // A merge sent after somebody decided it - who, what and when; a 200 answer would be dropped by Turbo
        if ($pending === false && $request->isMethod('POST')) {
            $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::MergeRequest, $mergeRequest->id, $player->playerId, $isAdmin) . ' Your merge was not saved.');

            return $this->redirectToRoute('admin_puzzle_merge_request_detail', ['id' => $mergeRequest->id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
        }

        // Nothing to merge with fewer than two puzzles - such a request is closed as outdated (OutdatedPuzzleRequests),
        // until then it can be rejected
        if ($pending === false || count($puzzles) < 2) {
            return $this->render('admin/puzzle_merge_request_detail.html.twig', $parameters);
        }

        $survivorId = $mergedData['survivor_puzzle_id'];
        assert($survivorId !== null);

        // Not while a picture is hidden: the overview has none then, the record does
        $pictureHidden = array_any($puzzles, static fn (PuzzleOverview $puzzle): bool => $puzzle->puzzleImage === null && $records[$puzzle->puzzleId]->image !== null);
        $offersBoxPicture = $mergedData['images'] !== [] && $pictureHidden === false;
        $boxPictures = $offersBoxPicture
            ? new MergeBoxPictures(array_keys($records), $this->getPuzzlePictures->boxPicturePathsForModerators(array_keys($records)))
            : null;
        $review = $this->prefilledReview($mergeRequest, $records, $survivorId, $mergedData);
        $review->boxPicturesShown = $boxPictures?->shown() ?? [];

        $form = $this->createForm(PuzzleMergeReviewFormType::class, $review, [
            'puzzle_ids' => array_keys($records),
            'image_puzzle_ids' => array_keys($mergedData['images']),
            'offers_box_picture' => $offersBoxPicture,
        ]);

        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            assert($data->survivorPuzzleId !== null && $data->piecesCount !== null);

            try {
                $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
                    mergeRequestId: $mergeRequest->id,
                    reviewerId: $player->playerId,
                    survivorPuzzleId: $data->survivorPuzzleId,
                    mergedName: $data->names->mainTitle(),
                    mergedEans: EanList::fromInputs($data->eans),
                    mergedBrandCodes: BrandCodeList::fromInputs($data->brandCodes),
                    mergedPiecesCount: $data->piecesCount,
                    mergedManufacturerId: $data->manufacturerId,
                    selectedImagePuzzleId: $data->selectedImagePuzzleId,
                    decisionSource: MergeDecisionSource::AdminUi,
                    decisionNote: $data->decisionNote !== null && trim($data->decisionNote) !== '' ? trim($data->decisionNote) : null,
                    mergedNameLanguage: $data->names->nameLanguage,
                    mergedAlternativeNames: $data->names->toPuzzleNames(),
                    recordVersions: $data->recordVersions,
                    uploadedImage: $data->puzzlePhoto,
                    mergedArtists: $data->artists !== null ? ArtistChoices::fromSubmitted($data->artists) : null,
                    keptAsBoxPuzzleId: $data->keptAsBoxPuzzleId,
                    boxPicturesShown: array_map(static fn (null|string $path): string => $path ?? '', $data->boxPicturesShown),
                ));

                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('success', $this->translator->trans('admin.puzzle_merge_request.approved'));

                // Back to the list as it was filtered; a merge started from the approval queue goes back there
                return $this->redirect(ModerationReturn::fromRequest($request)->url ?? $this->generateUrl('admin_puzzle_merge_requests'));
            } catch (PuzzleMergeRequestAlreadyReviewed) {
                // Somebody decided it while this page was open - who, what and when (docs/features/moderation-presence.md)
                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::MergeRequest, $id, $player->playerId, $isAdmin) . ' Your merge was not saved.');

                return $this->redirectToRoute('admin_puzzle_merge_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
            } catch (PuzzleIsStillSecret) {
                // A secret competition puzzle is approved, merged and edited only once revealed
                $form->addError(new FormError($this->translator->trans('competition.reveal.puzzle_still_secret')));
            } catch (PuzzleChangedMeanwhile) {
                $form->addError(new FormError($this->translator->trans('puzzle_names.record_changed_meanwhile')));
            } catch (ModerationItemWithTheTeam $exception) {
                // Passed to the team while this page was open - or a new puzzle of it was, in the approval queue
                $form->addError(new FormError($exception->getMessage()));
            } catch (BoxPictureChangedMeanwhile | InvalidPuzzleValues $exception) {
                $form->addError(new FormError($exception->getMessage()));
            }
        }

        return $this->render('admin/puzzle_merge_request_detail.html.twig', [
            'form' => $form,
            'box_pictures' => $boxPictures,
            'picture_hidden' => $pictureHidden,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $player->playerId),
        ] + $parameters);
    }

    /**
     * The merged puzzle as the review starts: the survivor's record with every name of all the puzzles, and the
     * codes of all of them.
     *
     * @param array<string, PuzzleRecord> $records
     * @param MergedData $mergedData
     */
    private function prefilledReview(
        PuzzleMergeRequestOverview $mergeRequest,
        array $records,
        string $survivorId,
        array $mergedData,
    ): PuzzleMergeReviewFormData {
        $survivor = $records[$survivorId];

        $mergeNames = new PuzzleMergeNames(
            self::namedPuzzle($survivor),
            array_values(array_map(
                self::namedPuzzle(...),
                array_filter($records, static fn (PuzzleRecord $record): bool => $record->puzzleId !== $survivorId),
            )),
            $mergeRequest->reportedNameLanguages,
        );
        $names = $mergeNames->forReview();

        $data = new PuzzleMergeReviewFormData(
            PuzzleNamesFormData::fromNames($names->name, $names->nameLanguage, $names->alternativeNames),
        );
        $data->survivorPuzzleId = $survivorId;
        $data->piecesCount = $survivor->piecesCount;
        $data->manufacturerId = $survivor->manufacturerId;

        $data->eans = $mergedData['eans']->display();
        $data->brandCodes = $mergedData['brand_codes']->display();
        $data->knownEans = $mergedData['eans']->toStored();
        $data->knownBrandCodes = $mergedData['brand_codes']->toStored();
        $data->selectedImagePuzzleId = array_key_exists($survivorId, $mergedData['images']) ? $survivorId : array_key_first($mergedData['images']);

        // Every artist of the puzzles, the survivor's first, each once - what the merge keeps without a choice
        $artistIds = [];

        foreach ([$survivor, ...array_filter($records, static fn (PuzzleRecord $record): bool => $record->puzzleId !== $survivorId)] as $record) {
            foreach ($record->artists->ids() as $artistId) {
                $artistIds[strtolower($artistId)] ??= $artistId;
            }
        }

        $data->artists = array_slice(array_values($artistIds), 0, Puzzle::MAX_ARTISTS);

        $data->recordVersions = array_map(static fn (PuzzleRecord $record): string => $record->recordVersion(), $records);

        return $data;
    }

    /**
     * @return list<array{reportedId: string, reportedName: null|string, currentId: string, currentName: null|string}>
     */
    private function mergedMeanwhile(MergeRequestPuzzles $reportedPuzzles): array
    {
        $merged = $reportedPuzzles->mergedMeanwhile();

        if ($merged === []) {
            return [];
        }

        // A merged puzzle no longer exists - its name is the one the decision log last saw
        $names = $this->getPuzzleHistory->knownNames([...array_keys($merged), ...array_values($merged)]);
        $lines = [];

        foreach ($merged as $reportedId => $currentId) {
            $lines[] = [
                'reportedId' => $reportedId,
                'reportedName' => $names[$reportedId] ?? null,
                'currentId' => $currentId,
                'currentName' => $names[$currentId] ?? null,
            ];
        }

        return $lines;
    }

    private function trapsDismissed(): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $profile !== null && ($this->isHintDismissed)($profile->playerId, HintType::ModerationVerifyTraps);
    }

    private static function namedPuzzle(PuzzleRecord $record): NamedPuzzle
    {
        return new NamedPuzzle($record->puzzleId, $record->name, $record->nameLanguage, $record->alternativeNames);
    }

    /**
     * @return array<string, string> Puzzle id => "Czech"
     */
    private function reportedLanguageLabels(PuzzleMergeRequestOverview $mergeRequest): array
    {
        return array_map(
            static fn (string $language): string => PuzzleNameLanguageChoices::label($language, 'en'),
            $mergeRequest->reportedNameLanguages,
        );
    }

    /**
     * @param array<PuzzleOverview> $puzzles
     *
     * @return MergedData
     */
    private function collectMergedData(array $puzzles): array
    {
        $eans = EanList::fromStored(null);
        $brandCodes = BrandCodeList::fromStored(null);
        $pieceCounts = [];
        $images = [];
        $manufacturers = [];

        // First pass: find the survivor puzzle (the one with most solving times)
        $survivorPuzzle = null;
        $maxSolvedTimes = -1;

        foreach ($puzzles as $puzzle) {
            if ($puzzle->solvedTimes > $maxSolvedTimes) {
                $maxSolvedTimes = $puzzle->solvedTimes;
                $survivorPuzzle = $puzzle;
            }
        }

        // Second pass: collect all values for merging - the codes of all of them, the survivor's first (as the merge
        // keeps them)
        $survivorFirst = $survivorPuzzle !== null
            ? [$survivorPuzzle, ...array_filter($puzzles, static fn (PuzzleOverview $puzzle): bool => $puzzle !== $survivorPuzzle)]
            : $puzzles;

        foreach ($survivorFirst as $puzzle) {
            $eans = $eans->union(EanList::fromStored($puzzle->puzzleEan));
            $brandCodes = $brandCodes->union(BrandCodeList::fromStored($puzzle->puzzleIdentificationNumber));
        }

        foreach ($puzzles as $puzzle) {
            $pieceCounts[$puzzle->piecesCount] = $puzzle->piecesCount;
            if ($puzzle->puzzleImage !== null) {
                $images[$puzzle->puzzleId] = $puzzle->puzzleImage;
            }
            $manufacturers[$puzzle->manufacturerId] = $puzzle->manufacturerName;
        }

        return [
            'eans' => $eans,
            'brand_codes' => $brandCodes,
            'pieces_counts' => array_values($pieceCounts),
            'images' => $images,
            'manufacturers' => $manufacturers,
            'survivor_puzzle_id' => $survivorPuzzle?->puzzleId,
            'total_solved_times' => array_sum(array_map(static fn (PuzzleOverview $puzzle): int => $puzzle->solvedTimes, $puzzles)),
            // What the review page highlights as different between the reported puzzles
            'differs' => [
                'name' => self::differs($puzzles, static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleName),
                'brand' => self::differs($puzzles, static fn (PuzzleOverview $puzzle): string => $puzzle->manufacturerId),
                'pieces' => self::differs($puzzles, static fn (PuzzleOverview $puzzle): int => $puzzle->piecesCount),
                'ean' => self::differs($puzzles, static fn (PuzzleOverview $puzzle): null|string => EanList::fromStored($puzzle->puzzleEan)->toStored()),
                'code' => self::differs($puzzles, static fn (PuzzleOverview $puzzle): null|string => BrandCodeList::fromStored($puzzle->puzzleIdentificationNumber)->toStored()),
            ],
        ];
    }

    /**
     * @param array<PuzzleOverview> $puzzles
     * @param callable(PuzzleOverview): (null|string|int) $value
     */
    private static function differs(array $puzzles, callable $value): bool
    {
        return count(array_unique(array_map(
            static fn (PuzzleOverview $puzzle): string => (string) $value($puzzle),
            $puzzles,
        ))) > 1;
    }
}
