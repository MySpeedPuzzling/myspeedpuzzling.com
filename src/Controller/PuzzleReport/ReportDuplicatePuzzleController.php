<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Query\GetPuzzleBoxAnswers;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\FormData\ReportDuplicatePuzzleFormData;
use SpeedPuzzling\Web\FormType\ReportDuplicatePuzzleFormType;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\PuzzlePictures\BoxPictureToSuggest;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WaitingSuggestionWords;
use SpeedPuzzling\Web\Query\GetPuzzleRecord;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzlesReportedAsTheSameAlready;
use SpeedPuzzling\Web\FormData\ProposePuzzleChangesFormData;
use SpeedPuzzling\Web\FormType\ProposePuzzleChangesFormType;
use Symfony\Component\Form\FormError;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

final class ReportDuplicatePuzzleController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleOverview $getPuzzleOverview,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly GetPendingPuzzleProposals $getPendingPuzzleProposals,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly GetPuzzleRecord $getPuzzleRecord,
        private readonly PuzzleChoicesBuilder $puzzleChoicesBuilder,
        private readonly GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
        private readonly WaitingSuggestionWords $waitingSuggestionWords,
        private readonly BoxPictureToSuggest $boxPictureToSuggest,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/nahlasit-duplikat',
            'en' => '/en/puzzle/{puzzleId}/report-duplicate',
            'es' => '/es/puzzle/{puzzleId}/reportar-duplicado',
            'ja' => '/ja/puzzle/{puzzleId}/report-duplicate',
            'fr' => '/fr/puzzle/{puzzleId}/signaler-doublon',
            'de' => '/de/puzzle/{puzzleId}/duplikat-melden',
        ],
        name: 'puzzle_report_duplicate',
        methods: ['POST'],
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

        $reportForm = $this->createForm(ReportDuplicatePuzzleFormType::class, new ReportDuplicatePuzzleFormData());
        $reportForm->handleRequest($request);

        if ($reportForm->isSubmitted() && $reportForm->isValid()) {
            /** @var ReportDuplicatePuzzleFormData $formData */
            $formData = $reportForm->getData();

            // Parse URLs to extract puzzle IDs and filter out self-duplicates
            $duplicateIds = $this->parseDuplicatePuzzleIds($formData, $puzzleId);

            // One barcode on two puzzles is a duplicate as often as a box with several inside - only the pictures tell
            $sameBarcode = $request->request->has('same_picture') ? [] : $this->othersWithTheSameBarcode($puzzle, $duplicateIds);

            if ($request->request->get('same_picture') === 'no') {
                $activeTab = 'same-box';
                $sameBoxPicked = $duplicateIds;
            } elseif ($sameBarcode !== []) {
                $askSamePicture = $sameBarcode;
            } elseif ($duplicateIds === []) {
                $reportForm->addError(new FormError($this->translator->trans('puzzle_report.flash.no_valid_duplicates')));
            } else {
                try {
                    // A secret competition puzzle on either side is refused (404 for whoever may not see it)
                    $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
                        mergeRequestId: Uuid::uuid7()->toString(),
                        sourcePuzzleId: $puzzleId,
                        reporterId: $loggedPlayer->playerId,
                        duplicatePuzzleIds: $duplicateIds,
                        reportedNameLanguages: self::reportedNameLanguages($formData, $puzzleId, $duplicateIds),
                    ));

                    return $this->reported($request, $puzzleId);
                } catch (PuzzlesReportedAsTheSameAlready) {
                    // Somebody was first - nothing to correct, so the same way out as a filed one
                    return $this->reported($request, $puzzleId, 'puzzle_report.flash.duplicate_reported_already');
                } catch (PuzzleIsStillSecret) {
                    // Either side - "this puzzle" would point at the page's own puzzle
                    $reportForm->addError(new FormError($this->translator->trans('puzzle_report.flash.secret_puzzle_involved')));
                }
            }
        }

        // Refused: the form comes back with everything chosen and the reason - never a redirect, which would lose it
        $record = $this->getPuzzleRecord->byId($puzzleId) ?? throw new PuzzleNotFound();
        $locks = $this->getPendingPuzzleProposals->locks($puzzleId);
        $boxPictureNow = $this->boxPictureToSuggest->now($puzzleId);
        $templateParams = [
            'puzzle' => $puzzle,
            'propose_form' => $this->createForm(ProposePuzzleChangesFormType::class, ProposePuzzleChangesFormData::forPuzzle($record, $puzzle), ['with_box_photo' => $boxPictureNow !== null]),
            'box_picture_now' => $boxPictureNow,
            'report_form' => $reportForm,
            'puzzle_id' => $puzzleId,
            'active_tab' => $activeTab ?? 'report',
            'same_box_picked' => $sameBoxPicked ?? [],
            'ask_same_picture' => $askSamePicture ?? [],
            'same_picture_box' => isset($askSamePicture) ? $this->getPuzzleBoxAnswers->boxOfAll([$puzzle->puzzleId, ...array_keys($askSamePicture)]) : null,
            'locks' => $locks,
            'suggestions' => $this->waitingSuggestionWords->forForm($locks, $loggedPlayer->playerId),
            'selected_duplicate_option' => $this->selectedDuplicateOption($reportForm->getData(), $request->getLocale()),
        ];
        $response = new Response('', Response::HTTP_UNPROCESSABLE_ENTITY);

        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            return $this->render('puzzle-report/modal.html.twig', $templateParams, $response);
        }

        return $this->render('puzzle-report/propose_changes.html.twig', $templateParams, $response);
    }

    /**
     * @param list<string> $duplicateIds
     * @return array<string, PuzzleOverview>
     */
    private function othersWithTheSameBarcode(PuzzleOverview $puzzle, array $duplicateIds): array
    {
        $eans = EanList::fromStored($puzzle->puzzleEan)->codes();
        $hidden = $this->secretPuzzleAccess->hiddenFromPlayerAmong($duplicateIds, $this->retrieveLoggedUserProfile->getProfile()?->playerId, alsoWhileImageHidden: true);
        $visible = array_values(array_filter($duplicateIds, static fn (string $id): bool => isset($hidden[strtolower($id)]) === false));

        return array_filter(
            $this->getPuzzleOverview->byIds($visible),
            static fn (PuzzleOverview $other): bool => array_intersect($eans, EanList::fromStored($other->puzzleEan)->codes()) !== [],
        );
    }

    /**
     * The picked duplicate as an option of the puzzle picker - its list is loaded by script, so the choice comes back
     * only with its own option.
     *
     * @return null|array{value: string, text: string, name: string, names: string, codes: string, loose: string, piecesCount: int}
     */
    private function selectedDuplicateOption(ReportDuplicatePuzzleFormData $formData, string $locale): null|array
    {
        if ($formData->selectedPuzzleId === null || Uuid::isValid($formData->selectedPuzzleId) === false || $this->secretPuzzleAccess->isHiddenFromViewer($formData->selectedPuzzleId, alsoWhileImageHidden: true)) {
            return null;
        }

        try {
            $puzzle = $this->getPuzzleOverview->byId($formData->selectedPuzzleId);
        } catch (PuzzleNotFound) {
            return null;
        }

        return $this->puzzleChoicesBuilder->build([$puzzle], $locale)[0] ?? null;
    }

    private function reported(Request $request, string $puzzleId, string $message = 'puzzle_report.flash.duplicate_reported'): Response
    {
        // From the window only: the full page answered with a stream stays on its form (.claude/rules/frontend.md)
        if ($request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'message' => $this->translator->trans($message),
                'reported_same' => true,
            ]);
        }

        $this->addFlash('success', $this->translator->trans($message));

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId]);
    }

    /**
     * The languages the reporter gave - the duplicate's only when the report names one duplicate (the picker and an
     * address may name two).
     *
     * @param list<string> $duplicateIds
     *
     * @return array<string, string>
     */
    private static function reportedNameLanguages(ReportDuplicatePuzzleFormData $formData, string $sourcePuzzleId, array $duplicateIds): array
    {
        $languages = [];

        if ($formData->sourceNameLanguage !== null) {
            $languages[$sourcePuzzleId] = $formData->sourceNameLanguage;
        }

        if ($formData->duplicateNameLanguage !== null && count($duplicateIds) === 1) {
            $languages[$duplicateIds[0]] = $formData->duplicateNameLanguage;
        }

        return $languages;
    }

    /**
     * Parse duplicate puzzle IDs from form data and filter out self-duplicates.
     *
     * @return list<string>
     */
    private function parseDuplicatePuzzleIds(ReportDuplicatePuzzleFormData $formData, string $sourcePuzzleId): array
    {
        $ids = $formData->duplicatePuzzleIds;

        // Add puzzle ID from dropdown selection
        if ($formData->selectedPuzzleId !== null && $formData->selectedPuzzleId !== '') {
            if (Uuid::isValid($formData->selectedPuzzleId)) {
                $ids[] = $formData->selectedPuzzleId;
            }
        }

        // Parse URL from single text input
        if ($formData->duplicatePuzzleUrl !== null && $formData->duplicatePuzzleUrl !== '') {
            $line = trim($formData->duplicatePuzzleUrl);

            // Try to extract puzzle ID from URL
            if (preg_match('/puzzle\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $line, $matches)) {
                $ids[] = $matches[1];
            } elseif (Uuid::isValid($line)) {
                // Direct UUID
                $ids[] = $line;
            }
        }

        // Remove source puzzle ID (prevent self-duplicate)
        $ids = array_filter($ids, static fn(string $id): bool => $id !== $sourcePuzzleId);

        return array_values(array_unique($ids));
    }
}
