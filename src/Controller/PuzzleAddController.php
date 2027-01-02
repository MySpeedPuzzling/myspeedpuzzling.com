<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\SharedStopwatchResult;
use SpeedPuzzling\Web\Services\SharedStopwatchViews;
use SpeedPuzzling\Web\Services\SecretPuzzleRefusalMessage;
use SpeedPuzzling\Web\Value\CollectionOrder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\User\UserInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\EventSubscriber\ResultEntrySubscriber;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CollectionAlreadyExists;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\HiddenResultAlreadySaved;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Exceptions\PuzzleIdTaken;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadySaved;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultBoxPhoto;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosForm;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdReused;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdTaken;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\FormData\PuzzleAddFormData;
use SpeedPuzzling\Web\FormType\PuzzleAddFormType;
use SpeedPuzzling\Web\FormType\UnfinishedResultFields;
use SpeedPuzzling\Web\Message\AddPuzzle;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\CreateCollection;
use SpeedPuzzling\Web\Message\RecordDuplicatePrevention;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetSelectableCompetitions;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchPeople;
use SpeedPuzzling\Web\Results\StopwatchDetail;
use SpeedPuzzling\Web\Results\StopwatchPersonOnList;
use SpeedPuzzling\Web\Query\IsSeriesPubliclyVisible;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Services\CoPuzzlerPicker;
use SpeedPuzzling\Web\Services\UnfinishedResults\UnfinishedResultForm;
use SpeedPuzzling\Web\Services\AddFormArtists;
use SpeedPuzzling\Web\Services\AddFormBags;
use SpeedPuzzling\Web\Services\AddFormSameBox;
use SpeedPuzzling\Web\Services\AddFormSetAside;
use SpeedPuzzling\Web\Services\AddFormWhoSees;
use SpeedPuzzling\Web\Services\BagQuestionFeature;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BagQuestions;
use SpeedPuzzling\Web\Services\CustomFields\AddFormCustomFields;
use SpeedPuzzling\Web\Services\HiddenResults\AddFormHiddenUntil;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\FirstTry\FirstTryFormCheck;
use SpeedPuzzling\Web\Services\MistypedYearNormalizer;
use SpeedPuzzling\Web\Services\MoveResultToPuzzle;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Results\ResultPhotosOutcome;
use SpeedPuzzling\Web\Services\PhotoStash\EmptyPhotoParts;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Query\IsRoundPuzzleUnboxed;
use SpeedPuzzling\Web\Services\RoundResults\OfficialEntryTimePrefill;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeFormCheck;
use SpeedPuzzling\Web\Value\CollectionPreselection;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\CompetitionPick;
use SpeedPuzzling\Web\Value\DuplicatePreventionKind;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\FirstTryAssessment;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\ResultEntryCheck;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\SolveDate;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use SpeedPuzzling\Web\Value\TeamComposition;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PuzzleAddController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetStopwatch $getStopwatch,
        readonly private GetStopwatchPeople $getStopwatchPeople,
        readonly private SharedStopwatchViews $sharedStopwatchViews,
        readonly private SharedStopwatchResult $sharedStopwatchResult,
        readonly private TranslatorInterface $translator,
        readonly private CoPuzzlerPicker $coPuzzlerPicker,
        readonly private LoggerInterface $logger,
        readonly private GetPlayerCollections $getPlayerCollections,
        readonly private GetSelectableCompetitions $getSelectableCompetitions,
        readonly private IsSeriesPubliclyVisible $isSeriesPubliclyVisible,
        readonly private FirstTryFormCheck $firstTryFormCheck,
        readonly private FormPhotoStash $formPhotoStash,
        readonly private EmptyPhotoParts $emptyPhotoParts,
        readonly private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        readonly private MistypedYearNormalizer $mistypedYearNormalizer,
        readonly private ClockInterface $clock,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private SecretPuzzleRefusalMessage $secretPuzzleRefusalMessage,
        readonly private OfficialEntryTimePrefill $officialEntryTimePrefill,
        readonly private IsRoundPuzzleUnboxed $isRoundPuzzleUnboxed,
        readonly private SuspiciousTimeFormCheck $suspiciousTimeFormCheck,
        readonly private AddFormCustomFields $addFormCustomFields,
        readonly private UnfinishedResultForm $unfinishedResultForm,
        readonly private AddFormArtists $addFormArtists,
        readonly private AddFormSameBox $addFormSameBox,
        readonly private ResultPhotosForm $resultPhotosForm,
        readonly private ResultBoxPhoto $resultBoxPhoto,
        readonly private AddFormHiddenUntil $addFormHiddenUntil,
        readonly private HiddenResultRepository $hiddenResultRepository,
        readonly private SearchPuzzle $searchPuzzle,
        readonly private PuzzleChoicesBuilder $puzzleChoicesBuilder,
        readonly private AddFormSetAside $addFormSetAside,
        readonly private PlatformDetector $platformDetector,
        readonly private AddFormWhoSees $addFormWhoSees,
        readonly private MoveResultToPuzzle $moveResultToPuzzle,
        readonly private AddFormBags $addFormBags,
        readonly private BagQuestions $bagQuestions,
        readonly private BagQuestionFeature $bagQuestionFeature,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pridat-puzzle/{puzzleId}',
            'en' => '/en/puzzle-add/{puzzleId}',
            'es' => '/es/agregar-puzzle/{puzzleId}',
            'ja' => '/ja/パズル追加/{puzzleId}',
            'fr' => '/fr/ajouter-puzzle/{puzzleId}',
            'de' => '/de/puzzle-hinzufuegen/{puzzleId}',
        ],
        name: 'puzzle_add',
    )]
    #[Route(
        path: [
            'cs' => '/ulozit-stopky/{stopwatchId}',
            'en' => '/en/save-stopwatch/{stopwatchId}',
            'es' => '/es/guardar-cronometro/{stopwatchId}',
            'ja' => '/ja/ストップウォッチ保存/{stopwatchId}',
            'fr' => '/fr/sauvegarder-chronometre/{stopwatchId}',
            'de' => '/de/stoppuhr-speichern/{stopwatchId}',
        ],
        name: 'finish_stopwatch',
    )]
    public function __invoke(
        Request $request,
        #[CurrentUser] UserInterface $user,
        null|string $puzzleId = null,
        null|string $stopwatchId = null,
    ): Response {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        if ($puzzleId !== null) {
            $this->secretPuzzleAccess->assertVisible($puzzleId);
        }

        $userProfile = $this->retrieveLoggedUserProfile->getProfile();
        assert($userProfile !== null);

        $activePuzzle = null;
        $activeStopwatch = null;
        $sharedGroup = [];
        // The player's today, not the server's; the browser has the last word (`starts_today` below)
        $data = new PuzzleAddFormData(SolveDate::dayOf($this->clock->now(), $userProfile->timezone));

        // The new result's id and a new puzzle's id travel in the form - rendered on GET, kept through a refused
        // submit - so the same form sent twice saves once (docs/features/duplicate-results.md, Layer 1)
        $timeId = $this->submittedIdOrNew($request, 'time_id');
        $newPuzzleId = $this->submittedIdOrNew($request, 'new_puzzle_id');
        $savedWithFormId = $request->isMethod('POST') ? $this->puzzleSolvingTimeRepository->findById($timeId) : null;

        // "Don't show this result yet" sent again after its row was saved (docs/features/hidden-results.md): answered as
        // the first save was - looked up only when the submit asks to hide the result
        if ($savedWithFormId === null && $this->addFormHiddenUntil->isRequested($request)) {
            $hiddenBefore = $this->hiddenResultRepository->find($timeId->toString());

            if ($hiddenBefore !== null && $hiddenBefore->isTrackedBy($userProfile->playerId)) {
                // ...and the clock the phones share, had the first save not got that far
                if ($stopwatchId !== null && $hiddenBefore->kind !== HiddenResultKind::Relax) {
                    $this->sharedStopwatchResult->finishes($stopwatchId, $user->getUserIdentifier(), $timeId->toString());
                }

                $this->addFlash('info', $this->translator->trans('hidden_results.flash.already_saved'));

                return $this->toHiddenResults($userProfile->playerId);
            }
        }

        if ($puzzleId !== null) {
            $activePuzzle = $this->getPuzzleOverview->byId($puzzleId);
        }

        if ($stopwatchId !== null) {
            // Only the player's own stopwatch fills the form, or one with one clock on several phones that they have joined - another
            // player's id answers 404
            $activeStopwatch = $this->getStopwatch->usedBy($stopwatchId, $userProfile->playerId);

            // One that never ran has no time to save
            if ($activeStopwatch->status === StopwatchStatus::NotStarted) {
                throw new StopwatchNotFound();
            }

            // Pre-fill time fields from stopwatch
            $totalSeconds = $activeStopwatch->totalSeconds;
            $data->timeHours = intdiv($totalSeconds, 3600);
            $data->timeMinutes = intdiv($totalSeconds % 3600, 60);
            $data->timeSeconds = $totalSeconds % 60;

            // Except the save form of this stopwatch sent again: the handler answers it with the saved result
            if (
                $activeStopwatch->status === StopwatchStatus::Finished
                && $savedWithFormId === null
            ) {
                return $this->toSavedStopwatch($activeStopwatch, $userProfile->playerId, $user->getUserIdentifier(), $request->isMethod('POST'));
            }

            // One clock on several phones: who joined saves it only when nobody would be missing in the result. Asked before anything
            // is written, also of a form that stood open while somebody was added. The stopwatch's page says who saves it
            if ($activeStopwatch->kind === StopwatchKind::Together) {
                $sharedGroup = $this->getStopwatchPeople->groupWithout($activeStopwatch->stopwatchId, $userProfile->playerId);

                if ($sharedGroup === null && $savedWithFormId === null) {
                    // Who typed something is told why it is not there; the page says the same where "Done" would be
                    if ($request->isMethod('POST')) {
                        $owner = $this->sharedStopwatchViews->ofPlayer($activeStopwatch->stopwatchId, $userProfile->playerId, $user->getUserIdentifier())?->savedOnlyBy;

                        if ($owner !== null) {
                            $this->addFlash('warning', $this->translator->trans('stopwatch_people.same.saved_only_by', ['%name%' => $owner]));
                        }
                    }

                    return $this->redirectToRoute('stopwatch', ['stopwatchId' => $activeStopwatch->stopwatchId]);
                }
            }

            // A stopwatch on a puzzle a competition keeps secret from this player saves without that puzzle
            if ($activeStopwatch->puzzleId !== null && $this->secretPuzzleAccess->isHiddenFromViewer($activeStopwatch->puzzleId) === false) {
                $activePuzzle = $this->getPuzzleOverview->byId($activeStopwatch->puzzleId);
            }
        }

        if ($activePuzzle !== null) {
            $data->brand = $activePuzzle->manufacturerId;
            $data->puzzle = $activePuzzle->puzzleId;
        }

        $wayBackToResult = $this->moveResultToPuzzle->wayBack($request);

        // Multiscan's "open the full form" link carries the scanned code (docs/features/multiscan/README.md §6)
        $queryEan = $request->query->getString('ean');

        if ($queryEan !== '' && $data->puzzleEans === [] && preg_match('/^\\d{8,14}$/', $queryEan) === 1) {
            $data->puzzleEans = [$queryEan];
        }

        // "Add the next puzzle" of a box (docs/features/multi-box/README.md): what the puzzles of one box share
        $boxPuzzleBefore = $activePuzzle === null && $request->isMethod('GET') ? $this->addFormSameBox->puzzleBefore($request) : null;

        if ($boxPuzzleBefore !== null) {
            $data->brand = $boxPuzzleBefore->manufacturerId;
            $data->puzzlePiecesCount = $boxPuzzleBefore->piecesCount;

            $eansBefore = EanList::fromStored($boxPuzzleBefore->puzzleEan)->codes();

            // Several codes: one of them may be that puzzle's own
            if (count($eansBefore) === 1 && $data->puzzleEans === []) {
                $data->puzzleEans = $eansBefore;
            }
        }

        // Handle query parameters for mode and collection pre-selection
        $initialMode = 'speed_puzzling';
        $queryMode = $request->query->getString('mode');
        $queryCollection = $request->query->getString('collection');

        if ($queryMode === 'collection') {
            $data->mode = PuzzleAddMode::Collection;
            $initialMode = 'collection';

            if ($queryCollection !== '') {
                $data->collection = $queryCollection;
            }
        } elseif ($queryMode === 'relax') {
            $data->mode = PuzzleAddMode::Relax;
            $initialMode = 'relax';
        }

        // Deep link from an event page: pre-select it in the picker (docs/features/events-page/high-frequency-series.md
        // "Deep links") - `?competition=<one-time event>` as it is, `?competition=<edition>` as that edition picked
        // explicitly (`edition:<uuid>`), `?series=<uuid>` as a series pick; `?competition` wins when both are sent.
        // Only what is publicly visible is honoured — anything else is ignored silently, the form simply opens without
        // a pre-selection. The pick stays offered by the picker; on POST handleRequest() overwrites the data anyway.
        $deepLinkPick = null;

        if ($data->mode === PuzzleAddMode::SpeedPuzzling) {
            $queryCompetition = $request->query->getString('competition');
            $querySeries = $request->query->getString('series');

            if ($queryCompetition !== '' && Uuid::isValid($queryCompetition)) {
                $deepLinkPick = $this->getSelectableCompetitions->publicPick($queryCompetition);
            }

            if ($deepLinkPick === null && $querySeries !== '' && Uuid::isValid($querySeries) && $this->isSeriesPubliclyVisible->check($querySeries)) {
                $deepLinkPick = CompetitionPick::series($querySeries);
            }

            if ($deepLinkPick !== null) {
                $data->competition = $deepLinkPick->fieldValue();
            }
        }

        // "Add to my profile" of a round's published official results (`&official_entry=<participant_round|team>:<id>`,
        // docs/features/competitions-management/official-results.md): the entry fills in the puzzle, the time, the
        // round's day and the pair/team - only when the round page offers exactly that to this player, anything else
        // is ignored silently like `?competition=`. A pre-fill only: the save runs every rule of any other time
        // The entry travels on in the form (hidden `official_entry` + `official_member`): a pair/team result is checked
        // again on the save - see below
        $officialEntry = null;
        [$officialEntryRef, $officialMember, $officialRoundPuzzle] = $this->officialEntryParameters($request);

        // The round's competition - a one-time event or an edition (never a series pick)
        $officialCompetitionId = CompetitionPick::tryFrom($data->competition)?->competitionId();

        if (
            $request->isMethod('GET')
            && $officialCompetitionId !== null
            && $activeStopwatch === null
            && $officialEntryRef !== null
        ) {
            $officialEntry = $this->officialEntryTimePrefill->forViewer(
                $officialCompetitionId,
                $officialEntryRef,
                $userProfile->playerId,
                $userProfile->playerName,
                // "Which one are you?" of a pair/team nobody is linked to: the member the player picked
                $officialMember,
                // A pick round's chosen puzzle (competition toolkit A5)
                $officialRoundPuzzle,
            );

            // The puzzle in the URL is the entry's, or the link is not what the round page made
            if ($officialEntry !== null && $activePuzzle !== null && $activePuzzle->puzzleId !== $officialEntry->puzzleId) {
                $officialEntry = null;
            }
        }

        // Nothing filled in - nothing travels on
        if ($request->isMethod('GET') && $officialEntry === null) {
            $officialEntryRef = null;
            $officialMember = null;
            $officialRoundPuzzle = null;
        }

        if ($officialEntry !== null) {
            if ($activePuzzle === null) {
                $activePuzzle = $this->getPuzzleOverview->byId($officialEntry->puzzleId);
                $data->brand = $activePuzzle->manufacturerId;
                $data->puzzle = $activePuzzle->puzzleId;
            }

            $data->timeHours = $officialEntry->hours();
            $data->timeMinutes = $officialEntry->minutes();
            $data->timeSeconds = $officialEntry->secondsPart();
            $data->finishedAt = $officialEntry->finishedAt;

            // An unboxed challenge (the round's switch or the puzzle's own, spws-unboxed-per-puzzle.md) - the player may still
            // untick it; read only while the form opens (one statement, never on the save)
            if ($officialEntry->roundId !== null && $this->isRoundPuzzleUnboxed->of($officialEntry->roundId, $officialEntry->puzzleId)) {
                $data->unboxed = true;
            }

            // An official result that did not finish within the round's time limit: the switch on, its pieces filled in
            // (with the kill switch off the form cannot ask it - the entry then fills in its puzzle, day and people only)
            if ($officialEntry->piecesPlaced !== null && $this->unfinishedResultForm->isEnabled()) {
                $data->unfinished = true;
                $data->piecesPlaced = (string) $officialEntry->piecesPlaced;
            }
        }

        // Get player collections for form options (include system collection)
        $hasActiveMembership = $userProfile->activeMembership;
        $collections = [];
        $systemCollectionName = $this->translator->trans('collections.system_name');

        // In the library's order (null = the system collection). Without a membership only the system one is offered - the
        // others stay as they are, PuzzleAddFormType refuses them here
        $playerCollections = $hasActiveMembership ? $this->getPlayerCollections->byPlayerId($userProfile->playerId) : [];
        foreach (CollectionOrder::withMain($playerCollections) as $collection) {
            $collections[$collection->name ?? $systemCollectionName] = $collection->collectionId ?? Collection::SYSTEM_ID;
        }

        // For non-members, force system collection
        if ($hasActiveMembership === false) {
            $data->collection = Collection::SYSTEM_ID;
        } elseif ($data->collection === null) {
            // The member's default collection, else the system one (CollectionPreselection) - a ?collection= preset
            // stays, and handleRequest() below puts a submitted value over this one, an empty one included
            $data->collection = CollectionPreselection::pick($userProfile, $collections);
        }

        /** @var array<string> $groupPlayers */
        $groupPlayers = $request->request->all('group_players');

        // "Add time" of the Pairs & teams page: the form opens with that pair/team already chosen
        if ($request->isMethod('GET') && $request->query->getString('team') !== '') {
            $groupPlayers = $this->coPuzzlerPicker->groupPlayersOfTeam($request->query->getString('team'), $userProfile->playerId);
        }

        // One clock on several phones: anybody in it saves the result, and it is finished after that (SharedStopwatchResult). The add
        // messages know only the player's own stopwatch, so they hear nothing of this one
        $sharedStopwatchId = $activeStopwatch?->kind === StopwatchKind::Together ? $activeStopwatch->stopwatchId : null;
        $stopwatchToFinish = $sharedStopwatchId === null ? $stopwatchId : null;

        // A stopwatch with one result for several people: the form opens with them, and anybody can still be taken out. Where
        // everybody has their own time it is a solo result
        if ($request->isMethod('GET') && $activeStopwatch?->kind->isOneResult() === true) {
            $groupPlayers = $sharedStopwatchId !== null
                ? $sharedGroup ?? []
                : array_map(static fn (StopwatchPersonOnList $person): string => $person->value, $this->getStopwatchPeople->ofStopwatch($activeStopwatch->stopwatchId));
        }

        // Like the co-puzzlers, a plain field next to the Symfony form - see _copuzzler_picker.html.twig
        $teamName = $request->request->getString('team_name');

        // "Add to my profile" of an official pair/team result: its people, and its name when the form may still set it
        if ($officialEntry !== null) {
            $groupPlayers = $officialEntry->groupPlayers;
            $teamName = $officialEntry->teamName ?? '';
        }

        $isGroupPuzzlersValid = true;
        foreach ($groupPlayers as $groupPlayer) {
            if (trim($groupPlayer) === '') {
                $isGroupPuzzlersValid = false;
                break;
            }
        }

        // "What did you solve?" answered with one bag: from here on the form holds that bag, a puzzle of its own
        // (docs/features/bag-question.md). An official result is that puzzle's entry, nothing is asked there
        $bagAnswer = $officialEntryRef === null ? $this->addFormBags->applyToAddForm($request, 'puzzle_add_form', $userProfile->playerId) : null;

        $addTimeForm = $this->createForm(PuzzleAddFormType::class, $data, [
            'collections' => $collections,
            'collection_looks' => CollectionLook::pickerLooks($playerCollections, $userProfile),
            'has_active_membership' => $hasActiveMembership,
            'current_competition_pick' => $deepLinkPick,
            'submitted_competition_pick' => $this->submittedCompetitionPick($request),
            'unfinished_enabled' => $this->unfinishedResultForm->isEnabled(),
            'only_for_me' => $this->addFormWhoSees->isOnlyMe($request),
            'bag_answer' => $bagAnswer,
        ]);
        // A photo part without a single byte counts as no photo at all - never throws (EmptyPhotoParts)
        $this->emptyPhotoParts->leaveOut($request, $addTimeForm);
        // A photo kept from a refused submit goes back into its empty file input first (FormPhotoStash)
        $restoredPhotos = $this->formPhotoStash->restore($request, $addTimeForm, $userProfile->playerId);
        $addTimeForm->handleRequest($request);

        // The cross on the puzzle's card: another puzzle was sent than the one this URL opens with. From here on the form
        // is one without a puzzle given - every check looks at the one sent, and a refused submit shows that one in the
        // pickers (docs/features/add-form-change-puzzle.md)
        if (
            $activePuzzle !== null
            && $addTimeForm->isSubmitted()
            && strtolower(trim((string) $data->puzzle)) !== strtolower($activePuzzle->puzzleId)
        ) {
            $activePuzzle = null;
        }

        // "Who can see this puzzle?" - "Only me": what such a solve has no room for is sent along and means nothing
        $isForThePlayerAlone = $addTimeForm->isSubmitted() && $this->addFormWhoSees->isForThePlayerAlone($request, $data);
        // As typed: a refused form shows it again, pale or not
        $saysUnfinished = $data->isUnfinished();

        if ($isForThePlayerAlone) {
            $this->addFormWhoSees->leaveOutWhatHasNoRoom($addTimeForm, $data);
        }

        if ($bagAnswer?->isRefused() === true && $addTimeForm->isSubmitted()) {
            $addTimeForm->addError(new FormError($this->translator->trans('puzzle_box.bags.tap')));
        }

        // A refused submit opens in the mode it was sent in - else the switch showed Speed puzzling over a form sent as
        // "Puzzle to collection", its error (e.g. no collection chosen) hidden with the collection section (player
        // report 2026-11-12)
        if ($addTimeForm->isSubmitted()) {
            $initialMode = $data->mode->value;
        }

        // A private solve has no photo of the finished puzzle: one that is gone stops nothing
        $this->formPhotoStash->reportLost($addTimeForm, $isForThePlayerAlone ? array_diff_key($restoredPhotos, ['finishedPuzzlesPhoto' => null]) : $restoredPhotos, alsoAtTheTop: true);
        // What the browser read from each photo before it shrank it (docs/features/upload-image-metadata.md)
        $browserPhotoMetadata = $this->formPhotoStash->browserMetadata($request, $restoredPhotos, $userProfile->playerId);
        $data->puzzlePhotoBrowserMetadata = $browserPhotoMetadata['puzzlePhoto'] ?? null;
        $data->finishedPuzzlesPhotoBrowserMetadata = $browserPhotoMetadata['finishedPuzzlesPhoto'] ?? null;

        // The co-puzzler inputs live outside the Symfony form, so an empty one has to invalidate the form
        // explicitly - that is what makes render() answer 422. As a skipped `if` it answered 200 with a
        // valid form, which Turbo Drive discards: the visitor clicked save and nothing happened at all.
        // Collection mode hides the co-puzzlers (their inputs are still posted) and never uses them.
        if ($isGroupPuzzlersValid === false && $addTimeForm->isSubmitted() && $data->mode !== PuzzleAddMode::Collection) {
            $addTimeForm->addError(new FormError($this->translator->trans('forms.empty_group_player')));
        }

        if ($addTimeForm->isSubmitted() && $data->mode !== PuzzleAddMode::Collection && PuzzlersGrouping::hasTooLongName($groupPlayers)) {
            $addTimeForm->addError(new FormError($this->translator->trans('forms.puzzler_name_too_long', ['%max%' => TeamComposition::LONGEST_GUEST_NAME])));
        }

        // "Add to my profile" of an official pair/team result saves that pair's/team's time - never a solo time (nobody
        // added, "Which one are you?" skipped) nor a pair of a team result: the entry the form carries is read again,
        // and the people sent must be as many as the result's category holds. Refused like every other form error -
        // 422, everything typed and the photos kept. A form whose puzzle or competition changed is no longer that entry
        $officialCompetitionId = CompetitionPick::tryFrom($data->competition)?->competitionId();

        if (
            $addTimeForm->isSubmitted()
            && $officialEntryRef !== null
            && $data->mode === PuzzleAddMode::SpeedPuzzling
            && $officialCompetitionId !== null
            && $activeStopwatch === null
        ) {
            $officialEntry = $this->officialEntryTimePrefill->forViewer(
                $officialCompetitionId,
                $officialEntryRef,
                $userProfile->playerId,
                $userProfile->playerName,
                $officialMember,
                $officialRoundPuzzle,
            );

            if ($officialEntry !== null && strtolower($officialEntry->puzzleId) !== strtolower((string) $data->puzzle)) {
                $officialEntry = null;
            }

            $coPuzzlers = count(array_filter($groupPlayers, static fn (string $groupPlayer): bool => trim($groupPlayer) !== ''));
            $refusal = $officialEntry?->groupRefusal($coPuzzlers);

            if ($refusal !== null) {
                $addTimeForm->addError(new FormError($this->translator->trans($refusal['message'], ['%count%' => $refusal['count']])));
            }
        }

        // The form's id belongs to a saved result: the same form sent again only when it is the same entry (puzzle,
        // time, day) - the handler answers that one. A changed entry is a new result (the player went back and
        // corrected the time), so it gets an id of its own and goes through every check like any other
        if (
            $savedWithFormId !== null
            && $addTimeForm->isSubmitted()
            && $data->mode !== PuzzleAddMode::Collection
            && $savedWithFormId->player?->id->toString() === $userProfile->playerId
            && $this->isSameEntry($savedWithFormId, $data, $newPuzzleId, $request) === false
        ) {
            // A stopwatch saves one result - its save form changed after the save is no second one
            if ($activeStopwatch !== null && ($activeStopwatch->status === StopwatchStatus::Finished || $sharedGroup === null)) {
                return $this->toSavedStopwatch($activeStopwatch, $userProfile->playerId, $user->getUserIdentifier(), true);
            }

            $timeId = Uuid::uuid7();

            // The new puzzle of the form is that result's puzzle now - a different one entered needs its own id
            if (
                $savedWithFormId->puzzle->id->equals($newPuzzleId)
                && is_string($data->puzzle)
                && Uuid::isValid($data->puzzle) === false
                && (trim($data->puzzle) !== $savedWithFormId->puzzle->name || $data->puzzlePiecesCount !== $savedWithFormId->puzzle->piecesCount)
            ) {
                $newPuzzleId = Uuid::uuid7();
            }
        }

        // A secret competition puzzle takes nothing personal before its reveal - not even from its organisers, who see
        // it: told up front, and a submit is refused on the form with everything typed and its photos kept
        // (SecretPuzzleAccess; whoever may not see it got a 404 above, or gets one from the handler). The one way
        // through for them: "Don't show this result yet" - saved hidden, shown no earlier than the reveal
        // (docs/features/hidden-results.md §8; SaveHiddenResultHandler checks again)
        $secretPuzzleNotice = null;
        $pendingReveal = null;
        $chosenPuzzleId = is_string($data->puzzle) && Uuid::isValid($data->puzzle) ? $data->puzzle : $activePuzzle?->puzzleId;

        if ($chosenPuzzleId !== null) {
            try {
                $this->secretPuzzleAccess->assertWritableByViewer($chosenPuzzleId);
            } catch (PuzzleNotRevealedYet $refusal) {
                $pendingReveal = $refusal;
                $secretPuzzleNotice = $this->addFormHiddenUntil->isEnabled()
                    ? $this->secretPuzzleRefusalMessage->savedHiddenUntilReveal($refusal)
                    : $this->secretPuzzleRefusalMessage->timesAfterReveal($refusal);

                $savedHidden = $data->mode !== PuzzleAddMode::Collection && $this->addFormHiddenUntil->isRequested($request);

                if ($addTimeForm->isSubmitted() && $savedHidden === false) {
                    $addTimeForm->get('puzzle')->addError(new FormError($this->secretPuzzleRefusalMessage->notRevealedYet($refusal)));
                }
            }
        }

        // "I didn't finish within the time limit" (docs/features/competitions-management/unfinished-results-plan.md): the
        // round with a limit the form's competition + puzzle + solo/pair/team resolve to, by the save's rule - the
        // switch is offered only then. An unfinished submit is checked here before anything is dispatched (a refused
        // save must not leave a new puzzle behind - a new puzzle is in no round, so it never resolves one)
        $typedSeconds = SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds;
        $unfinishedState = $this->unfinishedResultForm->state(
            $data->mode,
            $data->competition,
            $chosenPuzzleId,
            $groupPlayers,
            $data->finishedAt,
            $saysUnfinished,
            $typedSeconds,
            // Add to my profile: the entry's round is the one a puzzle several rounds share is recorded against
            $officialEntry?->roundId,
        );

        if ($addTimeForm->isSubmitted() && $data->isUnfinished()) {
            $this->unfinishedResultForm->check($addTimeForm, $unfinishedState, $data->piecesPlacedCount(), $typedSeconds, $data->timeLimitMinutesCount());
        }

        // Checked before anything is dispatched - a refused save must not leave a new puzzle behind. A new puzzle
        // has no history yet (docs/features/first-try-integrity.md, docs/features/duplicate-results.md Layer 2)
        $firstTryResolution = FirstTryResolution::tryFrom($request->request->getString('first_try_resolution')) ?? FirstTryResolution::None;
        $duplicateConfirmed = $request->request->getString('duplicate_confirmed') === '1';
        $check = ResultEntryCheck::nothing();

        if (
            $addTimeForm->isSubmitted()
            && $bagAnswer?->isRefused() !== true
            && $data->mode === PuzzleAddMode::SpeedPuzzling
            && is_string($data->puzzle)
            && Uuid::isValid($data->puzzle)
        ) {
            $check = $this->firstTryFormCheck->forNewResult(
                $userProfile->playerId,
                $data->puzzle,
                $groupPlayers,
                $data->finishedAt,
                $data->firstAttempt,
                // An unfinished result has no time to compare - its total is never ranked
                $data->isUnfinished() ? null : SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds,
                $timeId->toString(),
            );

            // The same time from the same day first: a copy of a first try is no case for "make this my first try"
            if ($check->duplicateBlocks($duplicateConfirmed)) {
                $addTimeForm->addError(new FormError($this->translator->trans('duplicate_check.form_error')));

                $this->messageBus->dispatch(new RecordDuplicatePrevention(
                    playerId: $userProfile->playerId,
                    kind: DuplicatePreventionKind::WarningShown,
                    timeId: $timeId->toString(),
                    puzzleId: $data->puzzle,
                    via: $stopwatchId !== null ? SolvingTimeSource::Stopwatch : SolvingTimeSource::Form,
                ));
            } elseif ($check->firstTryBlocks($firstTryResolution, $duplicateConfirmed)) {
                $addTimeForm->addError(new FormError($this->translator->trans('first_try.form_error')));
            }
        }

        // The typed time against the player's own times (docs/features/suspicious-time-review.md, "Catch it while
        // typing") - a raised one is saved only after "Yes, it's right". Not a time a stopwatch measured, nor a new
        // puzzle (no history yet); a failed check judges nothing
        // pace_confirmed = the key of the values "Yes, it's right" was chosen for - stale once the form holds others
        $paceAnswer = $request->request->getString('pace_confirmed');
        $paceConfirmed = false;
        $paceCheck = null;

        if (
            $addTimeForm->isSubmitted()
            && $bagAnswer?->isRefused() !== true
            && $stopwatchId === null
            && $data->mode === PuzzleAddMode::SpeedPuzzling
            // An unfinished result's total is no solving time - nothing to judge
            && $data->isUnfinished() === false
            && is_string($data->puzzle)
            && Uuid::isValid($data->puzzle)
        ) {
            $paceCheck = $this->suspiciousTimeFormCheck->forNewResult(
                $userProfile->playerId,
                $userProfile->code,
                $data->puzzle,
                $groupPlayers,
                $data->finishedAt,
                SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds,
                $timeId->toString(),
                groupViewer: $userProfile,
                unboxed: $data->unboxed,
            );

            $paceConfirmed = $paceCheck?->isConfirmedBy($paceAnswer) === true;

            if ($paceCheck?->isRaised() === true && $paceConfirmed === false) {
                $addTimeForm->addError(new FormError($this->translator->trans('suspicious_time.form.error')));
            }
        }

        $firstTry = $check->firstTry;

        // "Don't show this result yet" (docs/features/hidden-results.md §4): checked before anything is dispatched like
        // every other refusal - and it fails closed: a result the player asked to hide is never saved publicly instead
        $hiddenUntilCheck = null;
        $hiddenError = null;

        // (not of a result only the player sees: there is nobody to hide it from)
        if ($isForThePlayerAlone === false && $addTimeForm->isSubmitted() && $data->mode !== PuzzleAddMode::Collection && $this->addFormHiddenUntil->isRequested($request)) {
            $hiddenUntilCheck = $this->addFormHiddenUntil->check(
                $request,
                $userProfile->playerId,
                $chosenPuzzleId,
                $data->mode === PuzzleAddMode::SpeedPuzzling && $data->firstAttempt,
                $data->mode === PuzzleAddMode::SpeedPuzzling ? $typedSeconds : null,
                $chosenPuzzleId === null ? $data->puzzlePiecesCount : null,
                PuzzlersGrouping::atMostPeople($groupPlayers),
            );

            if ($hiddenUntilCheck->error !== null) {
                $addTimeForm->addError(new FormError($this->translator->trans($hiddenUntilCheck->error)));
            }
        } elseif ($isForThePlayerAlone === false && $addTimeForm->isSubmitted() && $data->mode !== PuzzleAddMode::Collection && $this->addFormHiddenUntil->isRequestedWhileSwitchedOff($request)) {
            $addTimeForm->addError(new FormError($this->translator->trans('hidden_results.form.error.switched_off')));
        }

        // An impossible time of a new puzzle (or a new bag), asked before the puzzle is made: AddPuzzle shows it to everybody and
        // commits by itself, the handler of the result refuses only after it (docs/features/duplicate-results.md). A puzzle of the
        // database is left to the handler, a hidden result was asked just above
        if (
            $isForThePlayerAlone === false
            && $hiddenUntilCheck === null
            && $addTimeForm->isSubmitted()
            && $data->mode === PuzzleAddMode::SpeedPuzzling
            && is_string($data->puzzle)
            && Uuid::isValid($data->puzzle) === false
            && $data->puzzlePiecesCount !== null
            && new SolvingTime($typedSeconds)->isTooFastFor($data->puzzlePiecesCount, PuzzlersGrouping::atMostPeople($groupPlayers))
        ) {
            $addTimeForm->addError(new FormError($this->translator->trans('forms.too_high_ppm')));
        }

        // "Who can see this puzzle?" - "Only me" (docs/features/data-import/unlisted-puzzles.md "On the add form"): a way of its
        // own that ends here, saved or refused. It never reaches AddPuzzle below, which shows a puzzle to everybody
        $onlyMeRefusal = null;

        if ($isForThePlayerAlone) {
            $onlyMeRefusal = $this->addFormWhoSees->refusal($data->mode, $newPuzzleId, $activeStopwatch !== null);

            if ($onlyMeRefusal !== null) {
                $addTimeForm->addError(new FormError($this->translator->trans($onlyMeRefusal)));
            }

            $response = match (true) {
                $addTimeForm->isValid() === false => null,
                $data->mode === PuzzleAddMode::Collection => $this->keepForThePlayerAlone($addTimeForm, $data, $newPuzzleId, $userProfile->playerId, $collections),
                default => $this->keepSolvedForThePlayerAlone($addTimeForm, $data, $newPuzzleId, $timeId, $userProfile->playerId, $groupPlayers, $request->request->has('no_remember_date')),
            };

            if ($response !== null) {
                return $response;
            }
        }

        if ($isForThePlayerAlone === false && $addTimeForm->isSubmitted() && $addTimeForm->isValid()) {
            $userId = $user->getUserIdentifier();
            $mode = $data->mode;
            $enteredPuzzle = $data->puzzle;

            if ($mode === PuzzleAddMode::Relax && $request->request->has('no_remember_date')) {
                $data->finishedAt = null;
            }

            // The puzzle this submit created (or found again, sent twice) - its artists are saved last, null otherwise
            $addedPuzzleId = null;

            try {
                // Step 1: Handle new puzzle creation (all modes)
                if (
                    is_string($data->puzzle)
                    && $data->puzzlePiecesCount !== null
                    && Uuid::isValid($data->puzzle) === false
                ) {
                    // Photo fallback only for Speed/Relax (not Collection)
                    $boxPhotoCopy = null;

                    if ($mode !== PuzzleAddMode::Collection && $data->puzzlePhoto === null && $data->finishedPuzzlesPhoto !== null) {
                        // A file of its own: AddPuzzleHandler strips the box photo's metadata in place, and the finish
                        // photo's summary is read after it (docs/features/upload-image-metadata.md)
                        $boxPhotoCopy = self::copyOf($data->finishedPuzzlesPhoto);
                        $data->puzzlePhoto = $boxPhotoCopy ?? clone $data->finishedPuzzlesPhoto;
                        $data->puzzlePhotoBrowserMetadata = $data->finishedPuzzlesPhotoBrowserMetadata;
                    }

                    // The form refuses a new puzzle without a photo (PuzzleAddFormType::applyDynamicRules)
                    if ($data->puzzlePhoto === null) {
                        throw new \LogicException('A new puzzle reached the handler without a photo.');
                    }

                    // A result hidden until its moment keeps its new puzzle secret too (hidden-results.md §18)
                    $keepSecret = $hiddenUntilCheck?->hiddenUntil !== null && $mode !== PuzzleAddMode::Collection;

                    // Sent again, the puzzle is already there and the handler creates nothing
                    try {
                        $this->messageBus->dispatch(
                            new AddPuzzle(
                                puzzleId: $newPuzzleId,
                                userId: $userId,
                                puzzleName: $data->puzzle,
                                brand: $data->brand ?? '',
                                piecesCount: $data->puzzlePiecesCount,
                                puzzlePhoto: $data->puzzlePhoto,
                                eans: EanList::fromInputs($data->puzzleEans),
                                brandCodes: BrandCodeList::fromInputs($data->puzzleBrandCodes),
                                alternativeNames: $data->toPuzzleNames(),
                                puzzlePhotoBrowserMetadata: $data->puzzlePhotoBrowserMetadata,
                                keepSecret: $keepSecret,
                                nameLanguage: $data->nameLanguage,
                            ),
                        );
                    } finally {
                        // Stored by now (or not at all) - a worker process lives on, its temporary files must not
                        if ($boxPhotoCopy !== null && is_file($boxPhotoCopy->getPathname())) {
                            unlink($boxPhotoCopy->getPathname());
                        }
                    }

                    // After adding puzzle, change the data to the puzzle id for further handlers
                    $data->puzzle = $newPuzzleId->toString();
                    $addedPuzzleId = $newPuzzleId->toString();

                    // Who sees it: everybody at once, before any moderator (puzzle-approvals.md) - or nobody until the result is shown
                    $this->addFlash('info', $this->translator->trans($keepSecret ? 'flashes.new_puzzle_secret' : 'flashes.new_puzzle_public'));
                }

                // Step 2: Mode-specific handling - or, hidden, the waiting row instead of the result
                $response = $hiddenUntilCheck?->hiddenUntil !== null && $mode !== PuzzleAddMode::Collection ? $this->handleHidden(
                    $request,
                    $data,
                    $timeId,
                    $userProfile->playerId,
                    $groupPlayers,
                    $stopwatchId,
                    $stopwatchToFinish,
                    $teamName,
                    $firstTryResolution,
                    $duplicateConfirmed && $check->duplicates?->needsConfirmation() === true,
                    $paceCheck !== null && $paceConfirmed ? SuspiciousTimeFormCheck::confirmedExpectation($paceCheck->assessment) : null,
                    $officialEntry?->roundId,
                    $hiddenUntilCheck->hiddenUntil,
                    $pendingReveal,
                    $addedPuzzleId !== null,
                    $officialEntry?->keptGoingSeconds,
                ) : match ($mode) {
                    PuzzleAddMode::SpeedPuzzling => $this->handleSpeedPuzzling(
                        $data,
                        $timeId,
                        $userId,
                        $groupPlayers,
                        $stopwatchId,
                        $stopwatchToFinish,
                        $teamName,
                        $firstTryResolution,
                        // Only an answer to a same-day twin the check found counts as "saved anyway"
                        $duplicateConfirmed && $check->duplicates?->needsConfirmation() === true,
                        // Only an answer to a time the check raised is a confirmation
                        $paceCheck !== null && $paceConfirmed ? SuspiciousTimeFormCheck::confirmedExpectation($paceCheck->assessment) : null,
                        // Add to my profile names the entry's round (checked again on this submit above)
                        $officialEntry?->roundId,
                        // ... and how long the entry kept going into the round's extra time (extra-time.md)
                        $officialEntry?->keptGoingSeconds,
                    ),
                    PuzzleAddMode::Relax => $this->handleRelax($data, $timeId, $userId, $groupPlayers, $teamName),
                    PuzzleAddMode::Collection => $this->handleCollection($data, $userProfile->playerId, $collections),
                };

                // The photos stay until they expire: a resend of this form (the answer got lost, the automatic retry)
                // must find them to be answered as the saved result (docs/features/photo-uploads/README.md)

                // The result is saved and its answer is built. The player's own fields follow as the last step, one that
                // never throws and never changes the answer - nothing after it touches the database
                // (docs/features/custom-fields.md "The add form")
                // (a hidden result keeps them with its row - saved at its release)
                if ($mode !== PuzzleAddMode::Collection && $hiddenUntilCheck === null) {
                    $this->addFormCustomFields->saveSubmitted($request, $timeId->toString());
                }

                // The new puzzle's artists - after everything else, a step that never throws either
                // (docs/features/artists/README.md "P3"); every mode adds a new puzzle the same way
                $this->addFormArtists->saveSubmitted($request, $addedPuzzleId);

                // Photos 2-5 of the result (docs/features/result-photos.md) - after the result is safe, a step that never throws
                if ($mode !== PuzzleAddMode::Collection && $hiddenUntilCheck === null) {
                    $this->resultPhotosForm->saveSubmitted($request, $timeId->toString(), $userProfile->playerId, newResult: true);
                }

                // "It comes in one box with …" - a suggestion for the moderators, a step that never throws, after everything of the result
                $this->addFormSameBox->saveSubmitted($request, $addedPuzzleId, EanList::fromInputs($data->puzzleEans)->codes());

                // The photo of the box, for the moderators - the last step, one that never throws. Not of a hidden result: the
                // suggestion would tell them about it
                if ($mode !== PuzzleAddMode::Collection && $hiddenUntilCheck === null) {
                    $this->resultBoxPhoto->saveSubmitted($request, $bagAnswer?->whole->puzzleId ?? $data->puzzle, $userProfile->playerId, $bagAnswer === null ? $addedPuzzleId : null);
                }

                if ($sharedStopwatchId !== null && $mode === PuzzleAddMode::SpeedPuzzling) {
                    $this->sharedStopwatchResult->finishes($sharedStopwatchId, $userId, $timeId->toString());
                }

                // Only a note on the request: written after the response is sent, never in the way of the result
                if ($mode !== PuzzleAddMode::Collection) {
                    ResultEntrySubscriber::noteSavedResult($request, $timeId->toString(), $userProfile->playerId);
                }

                // Added for a result that stands on another puzzle of the same box: back to its edit (MoveResultToPuzzle)
                if ($mode === PuzzleAddMode::Collection && $wayBackToResult !== null && $data->puzzle !== null) {
                    $this->moveResultToPuzzle->rememberAdded($request, $data->puzzle);

                    return $this->redirect($wayBackToResult);
                }

                return $response;
            } catch (HandlerFailedException $exception) {
                $refusal = $exception->getPrevious();

                // The hidden save sent again (its row or, shown already, its result is there) - answered as the first
                if ($refusal instanceof HiddenResultAlreadySaved) {
                    $this->addFormArtists->saveSubmitted($request, $addedPuzzleId);
                    $this->addFormSameBox->saveSubmitted($request, $addedPuzzleId, EanList::fromInputs($data->puzzleEans)->codes());

                    if ($sharedStopwatchId !== null && $mode === PuzzleAddMode::SpeedPuzzling) {
                        $this->sharedStopwatchResult->finishes($sharedStopwatchId, $userId, $refusal->hiddenResultId);
                    }

                    return $this->answerHiddenResend($refusal, $userProfile->playerId, $mode);
                }

                if ($refusal instanceof SolvingTimeAlreadySaved) {
                    $resendAnswer = $this->answerResend($refusal, $userProfile->playerId, $mode, $stopwatchId);

                    // The same form again: its own fields are stored on the saved result (the same values twice =
                    // once) - last, like above: a failed write of them must not meet the answer's own dispatch
                    $this->addFormCustomFields->saveSubmitted($request, $refusal->timeId);

                    // ...and the new puzzle's artists, unless the first save stored them already
                    $this->addFormArtists->saveSubmitted($request, $addedPuzzleId);

                    // ...and its other photos, unless the first save stored them already (nothing is stored twice)
                    if ($mode !== PuzzleAddMode::Collection) {
                        $this->resultPhotosForm->saveSubmitted($request, $refusal->timeId, $userProfile->playerId, newResult: true);
                    }

                    $this->addFormSameBox->saveSubmitted($request, $addedPuzzleId, EanList::fromInputs($data->puzzleEans)->codes());

                    // ...and the photo of the box, unless the first save sent it already
                    if ($mode !== PuzzleAddMode::Collection && $hiddenUntilCheck === null) {
                        $this->resultBoxPhoto->saveSubmitted($request, $bagAnswer?->whole->puzzleId ?? $data->puzzle, $userProfile->playerId, $bagAnswer === null ? $addedPuzzleId : null);
                    }

                    // ...and the clock the phones share, had the first save not got that far
                    if ($sharedStopwatchId !== null && $mode === PuzzleAddMode::SpeedPuzzling) {
                        $this->sharedStopwatchResult->finishes($sharedStopwatchId, $userId, $refusal->timeId);
                    }

                    return $resendAnswer;
                }

                // The ids are user input - with fresh ones the next submit goes through
                if ($refusal instanceof SolvingTimeIdTaken || $refusal instanceof SolvingTimeIdReused || $refusal instanceof PuzzleIdTaken) {
                    $timeId = Uuid::uuid7();
                    $newPuzzleId = Uuid::uuid7();
                }

                // A new puzzle saved before the result was refused: the form shows what was typed (the new-puzzle
                // fields stay open) and the corrected resubmit corrects that puzzle (AddPuzzleHandler)
                $data->puzzle = $enteredPuzzle;

                if ($refusal instanceof HiddenResultRefused || $refusal instanceof InvalidHiddenUntil) {
                    $hiddenError = 'hidden_results.form.error.' . $refusal->reason;
                    $addTimeForm->addError(new FormError($this->translator->trans($hiddenError)));
                    $hiddenUntilCheck = null;
                } else {
                    $firstTry = $this->handleException($exception, $addTimeForm) ?? $firstTry;
                }
            }
        }

        $keptPhotos = $this->formPhotoStash->keep($addTimeForm, $restoredPhotos, $userProfile->playerId, $browserPhotoMetadata);

        $bagQuestion = $bagAnswer?->question;

        if ($bagQuestion === null && $activePuzzle !== null && $officialEntryRef === null) {
            $bagQuestion = $this->bagQuestions->forForm($activePuzzle, $userProfile->playerId, nextBag: $request->query->getString('bag') === 'next');
        }

        return $this->render('puzzle_add.html.twig', [
            'active_stopwatch' => $activeStopwatch,
            'active_puzzle' => $bagAnswer->whole ?? $activePuzzle,
            // "What did you solve?" of a puzzle that comes in bags - null for every other one
            'bag_question' => $bagQuestion,
            'asks_for_bags' => $officialEntryRef === null && $this->bagQuestionFeature->isOn(),
            // "Add to my profile" of an official result is that puzzle's entry - nothing to change there
            'can_replace_puzzle' => $officialEntryRef === null,
            'for_another_result' => $wayBackToResult !== null,
            'solving_time_form' => $addTimeForm,
            // Back finds what was typed (assets/form_set_aside.js) - null while switched off
            'form_mark' => $this->addFormSetAside->markFor($userProfile, $request->getLocale()),
            // Only a fresh form's own day may become the device's today (docs/features/player-timezone.md "The day a new
            // result starts with") - never what was sent, never the day of an official result
            'starts_today' => $request->isMethod('GET') && $officialEntry === null,
            'copuzzler_picker' => $this->coPuzzlerPicker->formState($groupPlayers),
            'filled_team_name' => $teamName,
            'hide_new_puzzle' => $bagAnswer !== null || $data->puzzle === null || trim($data->puzzle) === '' || Uuid::isValid($data->puzzle) || $data->brand === null,
            'collections' => $collections,
            'initial_mode' => $initialMode,
            'has_active_membership' => $hasActiveMembership,
            'system_collection_id' => Collection::SYSTEM_ID,
            'first_try' => $firstTry,
            'first_try_resolution' => $firstTryResolution->value,
            'duplicates' => $check->duplicates,
            'duplicate_confirmed' => $duplicateConfirmed,
            'pace_check' => $paceCheck,
            'pace_confirmed' => $paceConfirmed,
            'kept_photos' => $keptPhotos,
            // The photo row (up to 5 photos) - null while switched off: the single photo field, byte for byte as before
            'result_photos' => $this->resultPhotosForm->forForm($request, $userProfile->playerId, $keptPhotos, editing: false, public: $userProfile->showNewResultPhotos),
            // "The box" beside it - null while switched off: the photo row as it is without
            'box_photo' => $this->resultBoxPhoto->forForm($request, $userProfile->playerId, $bagAnswer?->whole->puzzleId ?? $data->puzzle),
            'secret_puzzle_notice' => $secretPuzzleNotice,
            'official_entry' => $officialEntry,
            'official_entry_ref' => $officialEntryRef,
            'official_member' => $officialMember,
            'official_round_puzzle' => $officialRoundPuzzle,
            // An official pair/team result opens in its round's mode, never as a solo time
            'copuzzler_picker_without_solo' => $officialEntry?->isGroup() === true,
            'copuzzler_picker_initial_mode' => $officialEntry?->pickerModeWith(count($groupPlayers)),
            'time_id' => $timeId->toString(),
            'new_puzzle_id' => $newPuzzleId->toString(),
            // Null for a player without custom fields - the form is then rendered without a byte of them
            'my_fields' => $this->addFormCustomFields->forForm($request),
            // The new puzzle's artist picker - null while switched off (not rendered); what a refused submit held
            'add_form_artists' => $this->addFormArtists->forForm($request),
            // "It comes in one box with …" of a new puzzle - null while switched off (not rendered)
            'add_form_same_box' => $this->addFormSameBox->forForm($request),
            // "Who can see this puzzle?" of a new puzzle - null while switched off (not rendered)
            // (nor for another result: it moves to a puzzle of the database only)
            'who_sees' => $wayBackToResult === null ? $this->addFormWhoSees->forForm($request, $onlyMeRefusal, $activeStopwatch !== null) : null,
            // "I didn't finish within the time limit" - null when the form never asks it (unfinished-results-plan.md)
            'unfinished' => $unfinishedState,
            // The picked puzzle's option, so a refused save shows it by name until its brand's list has come
            'chosen_puzzle_option' => $activePuzzle === null && $bagAnswer === null ? $this->chosenPuzzleOption($data, $request->getLocale()) : null,
            // "Don't show this result yet" - null while switched off: the form as it always was, byte for byte
            'hidden_until' => $this->addFormHiddenUntil->forForm($request, $userProfile->timezone, $hiddenUntilCheck->error ?? $hiddenError),
        ]);
    }

    /**
     * The option of the puzzle the picker opens with (a refused save) - the row the brand's list
     * (PuzzleByBrandAutocompleteController) gives it, with the same gates: none for a puzzle that list leaves out, for a
     * typed new puzzle or without a chosen brand. A puzzle given (URL, stopwatch, official entry) is shown as a card
     * instead and costs nothing here
     *
     * @return null|array{value: string, text: string, name: string, names: string, codes: string, loose: string, piecesCount: int}
     */
    private function chosenPuzzleOption(PuzzleAddFormData $data, string $locale): null|array
    {
        if ($data->brand === null || $data->puzzle === null || Uuid::isValid($data->brand) === false || Uuid::isValid($data->puzzle) === false) {
            return null;
        }

        $puzzle = $this->searchPuzzle->oneOfBrand($data->brand, $data->puzzle);

        return $puzzle !== null ? $this->puzzleChoicesBuilder->build([$puzzle], $locale)[0] : null;
    }

    /**
     * @see PuzzleSolvingTime::isSameEntryAs()
     */
    private function isSameEntry(PuzzleSolvingTime $saved, PuzzleAddFormData $data, UuidInterface $newPuzzleId, Request $request): bool
    {
        $puzzleId = is_string($data->puzzle) && Uuid::isValid($data->puzzle) ? $data->puzzle : $newPuzzleId->toString();

        if ($data->mode === PuzzleAddMode::Relax) {
            $finishedAt = $request->request->has('no_remember_date') ? null : $data->finishedAt;

            return $saved->isSameEntryAs($puzzleId, null, $finishedAt, $this->clock->now());
        }

        // An unfinished result has no time to solve - the same pieces placed of the same puzzle and day (as its handler
        // compares a resend)
        if ($data->isUnfinished()) {
            return $saved->piecesPlaced === $data->piecesPlacedCount()
                && $saved->isSameEntryAs($puzzleId, null, $this->mistypedYearNormalizer->normalizeFinishedAt($data->finishedAt), $this->clock->now());
        }

        return $saved->isSameEntryAs(
            $puzzleId,
            SolvingTime::fromHoursMinutesSeconds($data->timeHours, $data->timeMinutes, $data->timeSeconds)->seconds,
            $this->mistypedYearNormalizer->normalizeFinishedAt($data->finishedAt),
            $this->clock->now(),
        );
    }

    /**
     * `official_entry` (a round entry, `participant_round:<id>` / `team:<id>`) and `official_member` (the member the
     * player said is them) and `round_puzzle` (a pick round's chosen puzzle, competition toolkit A5): from the "Add to my
     * profile" link, then from the form's hidden fields on a save.
     *
     * @return array{null|string, null|int, null|string}
     */
    private function officialEntryParameters(Request $request): array
    {
        $parameters = $request->isMethod('POST') && $request->request->has('official_entry') ? $request->request : $request->query;
        $ref = RoundEntryRef::tryFromString($parameters->getString('official_entry'));
        $member = $parameters->getString('official_member');
        $roundPuzzle = $parameters->getString('round_puzzle');

        return [
            $ref?->toString(),
            $ref !== null && ctype_digit($member) ? (int) $member : null,
            $ref !== null && Uuid::isValid($roundPuzzle) ? strtolower($roundPuzzle) : null,
        ];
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

        $form = $request->request->all()['puzzle_add_form'] ?? null;
        $submitted = is_array($form) ? ($form['competition'] ?? null) : null;

        return is_string($submitted) ? CompetitionPick::tryFrom($submitted) : null;
    }

    /**
     * The finish photo as a file of its own for the new puzzle's box photo - null when no copy can be made (then the
     * same file serves both, as before)
     */
    private static function copyOf(UploadedFile $photo): null|UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'box-photo-');

        if ($path === false) {
            return null;
        }

        if (@copy($photo->getPathname(), $path) === false) {
            @unlink($path);

            return null;
        }

        return new UploadedFile($path, $photo->getClientOriginalName(), $photo->getClientMimeType(), UPLOAD_ERR_OK, test: true);
    }

    private function submittedIdOrNew(Request $request, string $field): UuidInterface
    {
        $submittedId = $request->request->getString($field);

        return Uuid::isValid($submittedId) ? Uuid::fromString($submittedId) : Uuid::uuid7();
    }

    /**
     * A stopwatch saves one result. Where several people have one clock it may be somebody else's: its page says whose, and leads to it
     */
    private function toSavedStopwatch(StopwatchDetail $stopwatch, string $playerId, string $userId, bool $isSent): Response
    {
        if ($stopwatch->kind === StopwatchKind::Together) {
            $shared = $this->sharedStopwatchViews->ofPlayer($stopwatch->stopwatchId, $playerId, $userId);

            if ($shared?->state->savedBy !== null) {
                $name = $shared->nameOf($shared->state->savedBy);
                $this->addFlash($isSent ? 'warning' : 'info', match (true) {
                    $shared->state->savedBy === $shared->me()->key => $this->translator->trans('stopwatch_people.same.saved_already_by_you'),
                    $name !== null => $this->translator->trans('stopwatch_people.same.saved_already_by', ['%name%' => $name]),
                    default => $this->translator->trans('stopwatch_people.same.saved_already'),
                });
            }

            return $this->redirectToRoute('stopwatch', ['stopwatchId' => $stopwatch->stopwatchId]);
        }

        $this->addFlash('warning', $this->translator->trans('flashes.stopwatch_already_saved'));

        return $this->redirectToRoute('my_profile');
    }

    /**
     * The form was sent again after its result had been saved (the answer got lost, the button was tapped twice):
     * nothing new was created, the player lands where the first save would have taken them.
     */
    private function answerResend(SolvingTimeAlreadySaved $resend, string $playerId, PuzzleAddMode $mode, null|string $stopwatchId): Response
    {
        // A dispatch of its own - the refused add was rolled back with everything written in it
        $this->messageBus->dispatch(new RecordDuplicatePrevention(
            playerId: $playerId,
            kind: DuplicatePreventionKind::ResendCaught,
            timeId: $resend->timeId,
            puzzleId: $resend->puzzleId,
            via: $stopwatchId !== null ? SolvingTimeSource::Stopwatch : SolvingTimeSource::Form,
        ));

        $this->addFlash('info', $this->translator->trans('flashes.result_already_saved'));

        if ($mode === PuzzleAddMode::Relax) {
            return $this->redirectToRoute('added_tracking_recap', ['trackingId' => $resend->timeId]);
        }

        return $this->redirectToRoute('added_time_recap', ['timeId' => $resend->timeId]);
    }

    /**
     * The hidden save sent again: its row is on the profile, or - shown meanwhile - its result.
     */
    private function answerHiddenResend(HiddenResultAlreadySaved $resend, string $playerId, PuzzleAddMode $mode): Response
    {
        if ($resend->alreadyReleased) {
            $this->addFlash('info', $this->translator->trans('flashes.result_already_saved'));

            if ($mode === PuzzleAddMode::Relax) {
                return $this->redirectToRoute('added_tracking_recap', ['trackingId' => $resend->hiddenResultId]);
            }

            return $this->redirectToRoute('added_time_recap', ['timeId' => $resend->hiddenResultId]);
        }

        $this->addFlash('info', $this->translator->trans('hidden_results.flash.already_saved'));

        return $this->toHiddenResults($playerId);
    }

    /**
     * The player's profile with its hidden results. In the apps not through "my profile": the mark would be lost on the way
     */
    private function toHiddenResults(string $playerId): Response
    {
        return $this->platformDetector->isNativeApp()
            ? $this->redirectToRoute('player_profile', ['playerId' => $playerId, ...$this->inTheAppsMark(), '_fragment' => 'hidden-results'])
            : $this->redirectToRoute('my_profile', ['_fragment' => 'hidden-results']);
    }

    /**
     * The page takes the place of the sent form in the apps, so Back does not show the form again. By this mark the app
     * knows it (NativePathConfiguration::FORM_LEADS_TO_ROUTES); nothing on the server reads it
     *
     * @return array<string, string>
     */
    private function inTheAppsMark(): array
    {
        return $this->platformDetector->isNativeApp() ? NativePathConfiguration::AFTER_FORM : [];
    }

    /**
     * "Don't show this result yet" (docs/features/hidden-results.md §3): everything the add message and the form's
     * later steps would take, kept as a waiting row - the result is saved by the same add message at its moment.
     *
     * @param array<string> $groupPlayers
     */
    private function handleHidden(
        Request $request,
        PuzzleAddFormData $data,
        UuidInterface $timeId,
        string $playerId,
        array $groupPlayers,
        // It measured the time
        null|string $stopwatchId,
        // ... and it is finished with the result, null: not by this message
        null|string $stopwatchToFinish,
        string $teamName,
        FirstTryResolution $firstTryResolution,
        bool $duplicateConfirmed,
        null|int $paceConfirmedExpectedSeconds,
        null|string $officialRoundId,
        HiddenUntil $hiddenUntil,
        // A secret round puzzle the player sees - the flash says it waits for the reveal (§8)
        null|PuzzleNotRevealedYet $pendingReveal = null,
        // This submit created the puzzle (secret): the row owns its secrecy and reveals it with the result (§18)
        bool $keepsPuzzleSecret = false,
        // Add to my profile of an entry that kept going into the round's extra time (OfficialEntryTime::$keptGoingSeconds)
        null|int $officialKeptGoingSeconds = null,
    ): Response {
        assert($data->puzzle !== null);

        $speed = $data->mode === PuzzleAddMode::SpeedPuzzling;
        $competitionPick = $speed ? CompetitionPick::tryFrom($data->competition) : null;
        $kind = match (true) {
            $speed === false => HiddenResultKind::Relax,
            $data->isUnfinished() => HiddenResultKind::Unfinished,
            default => HiddenResultKind::Finished,
        };

        $submitted = $request->request->all();
        $photoRefs = $this->resultPhotosForm->isEnabled() ? ResultPhotoRef::listFrom($submitted) : null;

        $payload = new HiddenResultPayload(
            kind: $kind,
            time: $speed ? $data->getTimeAsString() : null,
            comment: $data->comment,
            groupPlayers: array_values($groupPlayers),
            finishedAt: $data->finishedAt,
            firstAttempt: $speed && $data->firstAttempt,
            unboxed: $data->unboxed,
            teamName: $teamName,
            competitionId: $competitionPick?->competitionId(),
            seriesId: $competitionPick?->seriesId(),
            roundId: $speed ? $officialRoundId : null,
            firstTryResolution: $speed ? $firstTryResolution : FirstTryResolution::None,
            createdVia: $speed && $stopwatchId !== null ? SolvingTimeSource::Stopwatch : SolvingTimeSource::Form,
            duplicateConfirmed: $kind === HiddenResultKind::Finished && $duplicateConfirmed,
            paceConfirmedExpectedSeconds: $kind === HiddenResultKind::Finished ? $paceConfirmedExpectedSeconds : null,
            piecesPlaced: $kind === HiddenResultKind::Unfinished ? $data->piecesPlacedCount() : null,
            timeLimitMinutes: $kind === HiddenResultKind::Unfinished && $this->unfinishedResultForm->isEnabled() ? $data->timeLimitMinutesCount() : null,
            keptGoingSeconds: $kind === HiddenResultKind::Unfinished ? $officialKeptGoingSeconds : null,
            photosPublic: $this->resultPhotosForm->isEnabled() ? ResultPhotosForm::publicFrom($request) : null,
            customValues: $this->addFormCustomFields->submittedForLater($request),
        );

        $envelope = $this->messageBus->dispatch(new SaveHiddenResult(
            hiddenResultId: $timeId,
            playerId: $playerId,
            puzzleId: $data->puzzle,
            hiddenUntil: $hiddenUntil,
            payload: $payload,
            cover: $data->finishedPuzzlesPhoto,
            coverBrowserMetadata: $data->finishedPuzzlesPhotoBrowserMetadata,
            photoRefs: $photoRefs !== null ? array_map(static fn (ResultPhotoRef $ref): string => $ref->toString(), $photoRefs) : null,
            stopwatchId: $speed ? $stopwatchToFinish : null,
            keepsPuzzleSecret: $keepsPuzzleSecret,
        ));

        $this->addFlash('success', $this->addFormHiddenUntil->savedMessage($hiddenUntil, $pendingReveal));

        // Photos 2-5 that could not be read back - never left out in silence
        $photos = $envelope->last(HandledStamp::class)?->getResult();

        if ($photos instanceof ResultPhotosOutcome && $photos->notSaved > 0) {
            $this->addFlash('warning', $this->translator->trans('hidden_results.flash.photos_not_saved', ['%count%' => $photos->notSaved]));
        }

        return $this->toHiddenResults($playerId);
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function handleSpeedPuzzling(
        PuzzleAddFormData $data,
        UuidInterface $timeId,
        string $userId,
        array $groupPlayers,
        // It measured the time
        null|string $stopwatchId,
        // ... and it is finished with the result, null: not by this message
        null|string $stopwatchToFinish,
        string $teamName,
        FirstTryResolution $firstTryResolution,
        bool $duplicateConfirmed,
        null|int $paceConfirmedExpectedSeconds,
        null|string $officialRoundId,
        // Add to my profile of an entry that kept going into the round's extra time (OfficialEntryTime::$keptGoingSeconds)
        null|int $officialKeptGoingSeconds = null,
    ): Response {
        assert($data->puzzle !== null);

        // `<uuid>` / `edition:<uuid>` link the competition explicitly, `series:<uuid>` is a series pick - the handler
        // finds its edition (docs/features/events-page/high-frequency-series.md "The field")
        $competitionPick = CompetitionPick::tryFrom($data->competition);

        // Didn't finish within the time limit: its own message beside this path (unfinished-results-plan.md) - the time
        // fields hold the total, when they finished afterwards
        if ($data->isUnfinished()) {
            $piecesPlaced = $data->piecesPlacedCount();
            // The form refuses an unfinished submit without pieces placed (UnfinishedResultFields::validate())
            assert($piecesPlaced !== null);

            $this->messageBus->dispatch(
                new AddUnfinishedPuzzleSolvingTime(
                    timeId: $timeId,
                    userId: $userId,
                    puzzleId: $data->puzzle,
                    competitionId: $competitionPick?->competitionId(),
                    piecesPlaced: $piecesPlaced,
                    totalTime: $data->getTimeAsString(),
                    comment: $data->comment,
                    finishedPuzzlesPhoto: $data->finishedPuzzlesPhoto,
                    groupPlayers: $groupPlayers,
                    finishedAt: $data->finishedAt,
                    firstAttempt: $data->firstAttempt,
                    unboxed: $data->unboxed,
                    teamName: $teamName,
                    firstTryResolution: $firstTryResolution,
                    createdVia: $stopwatchId !== null ? SolvingTimeSource::Stopwatch : SolvingTimeSource::Form,
                    stopwatchId: $stopwatchToFinish,
                    seriesId: $competitionPick?->seriesId(),
                    finishedPuzzlesPhotoBrowserMetadata: $data->finishedPuzzlesPhotoBrowserMetadata,
                    roundId: $officialRoundId,
                    // Used only while the round has no time limit (unfinished-results-plan.md "Typed time limit") - never
                    // with the kill switch off (a page opened before the flip, a crafted POST)
                    timeLimitMinutes: $this->unfinishedResultForm->isEnabled() ? $data->timeLimitMinutesCount() : null,
                    keptGoingSeconds: $officialKeptGoingSeconds,
                ),
            );

            return $this->redirectToRoute('added_time_recap', ['timeId' => $timeId]);
        }

        $timeString = $data->getTimeAsString();
        assert($timeString !== null);

        $this->messageBus->dispatch(
            new AddPuzzleSolvingTime(
                timeId: $timeId,
                userId: $userId,
                puzzleId: $data->puzzle,
                competitionId: $competitionPick?->competitionId(),
                time: $timeString,
                comment: $data->comment,
                finishedPuzzlesPhoto: $data->finishedPuzzlesPhoto,
                groupPlayers: $groupPlayers,
                finishedAt: $data->finishedAt,
                firstAttempt: $data->firstAttempt,
                unboxed: $data->unboxed,
                teamName: $teamName,
                firstTryResolution: $firstTryResolution,
                createdVia: $stopwatchId !== null ? SolvingTimeSource::Stopwatch : SolvingTimeSource::Form,
                // Finished by the same handler, in the same transaction as the result
                stopwatchId: $stopwatchToFinish,
                duplicateConfirmed: $duplicateConfirmed,
                paceConfirmedExpectedSeconds: $paceConfirmedExpectedSeconds,
                seriesId: $competitionPick?->seriesId(),
                finishedPuzzlesPhotoBrowserMetadata: $data->finishedPuzzlesPhotoBrowserMetadata,
                // "Add to my profile": the official entry's round, so a puzzle several rounds share is filed in this one
                // (shared-puzzles-and-divisions.md §2.4 row 4) - its competition is the round's, the form's pick
                roundId: $officialRoundId,
            ),
        );

        // No progression work here: the handler queued it, the recap shows it (XpRecapCelebration settles when late)

        return $this->redirectToRoute('added_time_recap', ['timeId' => $timeId]);
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function handleRelax(
        PuzzleAddFormData $data,
        UuidInterface $trackingId,
        string $userId,
        array $groupPlayers,
        string $teamName,
    ): Response {
        assert($data->puzzle !== null);

        $this->messageBus->dispatch(
            new AddPuzzleTracking(
                trackingId: $trackingId,
                userId: $userId,
                puzzleId: $data->puzzle,
                comment: $data->comment,
                finishedPuzzlesPhoto: $data->finishedPuzzlesPhoto,
                groupPlayers: $groupPlayers,
                finishedAt: $data->finishedAt,
                teamName: $teamName,
                createdVia: SolvingTimeSource::Form,
                finishedPuzzlesPhotoBrowserMetadata: $data->finishedPuzzlesPhotoBrowserMetadata,
                unboxed: $data->unboxed,
            ),
        );

        return $this->redirectToRoute('added_tracking_recap', ['trackingId' => $trackingId]);
    }

    /**
     * @param array<string, string> $collections label => id, the form's choices (the flash names the collection the puzzle went to)
     */
    private function handleCollection(
        PuzzleAddFormData $data,
        string $playerId,
        array $collections,
    ): Response {
        assert($data->puzzle !== null);
        assert($data->collection !== null);

        $collectionName = self::collectionName($data->collection, $collections);
        $targetCollectionId = $this->targetCollectionId($data, $data->collection, $playerId);

        $this->messageBus->dispatch(
            new AddPuzzleToCollection(
                playerId: $playerId,
                puzzleId: $data->puzzle,
                collectionId: $targetCollectionId,
                comment: $data->collectionComment,
            ),
        );

        $this->addFlash('success', $this->translator->trans('flashes.puzzle_added_to_named_collection', ['%collection%' => $collectionName]));

        return $this->toCollection($targetCollectionId, $playerId);
    }

    /**
     * "Only me": the puzzle becomes the player's own unlisted one, in the chosen collection. Null: refused, the form comes back
     * with everything typed and the photo kept - it is private in the stash and private afterwards.
     *
     * @param FormInterface<PuzzleAddFormData> $form
     * @param array<string, string> $collections
     */
    private function keepForThePlayerAlone(
        FormInterface $form,
        PuzzleAddFormData $data,
        UuidInterface &$newPuzzleId,
        string $playerId,
        array $collections,
    ): null|Response {
        assert($data->collection !== null);

        try {
            $targetCollectionId = $this->targetCollectionId($data, $data->collection, $playerId);
            $added = $this->addFormWhoSees->save($data, $newPuzzleId, $playerId, $targetCollectionId);
        } catch (CopyPhotoUnreadable) {
            $form->get('puzzlePhoto')->addError(new FormError($this->translator->trans('copy_photos.error.unreadable')));

            return null;
        } catch (CollectionNotFound) {
            $form->get('collection')->addError(new FormError($this->translator->trans('forms.required_field')));

            return null;
        } catch (UnlistedPuzzleNotFound) {
            // The id is user input and somebody else's: with a fresh one the next submit goes through
            $newPuzzleId = Uuid::uuid7();
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.failed')));

            return null;
        } catch (MessengerException $exception) {
            $this->logger->error('A new puzzle of the add form could not be kept for its player alone.', ['exception' => $exception]);
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.failed')));

            return null;
        }

        // They have it and matched it with a puzzle of the database: its own page says which one, and nothing is put anywhere
        if ($added->matchedBefore) {
            $this->addFlash('info', $this->translator->trans('only_a_puzzle.already_yours'));

            return $this->redirectToRoute('unlisted_puzzle', ['unlistedPuzzleId' => $added->unlistedPuzzleId]);
        }

        $this->addFlash('success', $this->addFormWhoSees->savedWords($added, trim((string) $data->puzzle), $playerId, self::collectionName($data->collection, $collections)));

        if ($added->stillThere !== null) {
            $this->addFlash(AddFormWhoSees::STILL_THERE_FLASH, ['id' => $added->stillThere->unlistedPuzzleId, 'name' => $added->stillThere->name]);
        }

        return $this->toCollection($targetCollectionId, $playerId);
    }

    /**
     * "Only me" in Speed Puzzling and Relax: the puzzle and its solve become the player's own unlisted ones, and the puzzle's own
     * page opens. Null: refused, like keepForThePlayerAlone().
     *
     * @param FormInterface<PuzzleAddFormData> $form
     * @param array<string> $groupPlayers
     */
    private function keepSolvedForThePlayerAlone(
        FormInterface $form,
        PuzzleAddFormData $data,
        UuidInterface &$newPuzzleId,
        UuidInterface $solveId,
        string $playerId,
        array $groupPlayers,
        bool $withoutDate,
    ): null|Response {
        $solve = $this->addFormWhoSees->solveOf($form, $data, $groupPlayers, $withoutDate);

        if ($solve === null) {
            return null;
        }

        try {
            $solved = $this->addFormWhoSees->saveSolved($data, $solve, $newPuzzleId, $solveId, $playerId);
        } catch (CopyPhotoUnreadable) {
            $form->get('puzzlePhoto')->addError(new FormError($this->translator->trans('copy_photos.error.unreadable')));

            return null;
        } catch (UnlistedPuzzleNotFound) {
            // The id is user input and somebody else's: with a fresh one the next submit goes through
            $newPuzzleId = Uuid::uuid7();
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.failed')));

            return null;
        } catch (MessengerException $exception) {
            $this->logger->error('A solve of the add form could not be kept for its player alone.', ['exception' => $exception]);
            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.catalogue.failed')));

            return null;
        }

        $refused = match ($solved->outcome) {
            // Theirs, and matched with a puzzle of the database by now: that one takes the solve
            UnlistedSolveOutcome::Matched => $this->translator->trans('add_form_who.error.matched', ['%puzzle%' => $solved->matchedPuzzleName ?? '']),
            UnlistedSolveOutcome::AtWork => $this->translator->trans('unlisted_puzzles.flash.already_running'),
            UnlistedSolveOutcome::AlreadyThere => $this->translator->trans('unlisted_puzzles.solve.already_there'),
            UnlistedSolveOutcome::Done => null,
        };

        if ($refused !== null) {
            $form->addError(new FormError($refused));

            return null;
        }

        $this->addFlash('success', $this->translator->trans('unlisted_puzzles.flash.solve_saved'));

        if ($solved->stillThereName !== null) {
            $this->addFlash('info', $this->translator->trans('add_form_who.still_unlisted', ['%puzzle%' => $solved->stillThereName]));
        }

        return $this->redirectToRoute('unlisted_puzzle', ['unlistedPuzzleId' => $solved->unlistedPuzzleId]);
    }

    /**
     * A typed name is a new collection (or the existing one of that name)
     *
     * @param array<string, string> $collections
     */
    private static function collectionName(string $collection, array $collections): string
    {
        $name = array_search($collection, $collections, true);

        return $name === false ? $collection : (string) $name;
    }

    /**
     * The collection the form names, made first when it is a new one. Null = the system collection
     */
    private function targetCollectionId(PuzzleAddFormData $data, string $collection, string $playerId): null|string
    {
        $targetCollectionId = $collection;

        // Handle system collection - convert to null for dispatch
        if ($collection === Collection::SYSTEM_ID) {
            $targetCollectionId = null;
        } elseif (Uuid::isValid($collection) === false) {
            // Handle new collection creation if needed
            $newCollectionId = Uuid::uuid7();

            try {
                $this->messageBus->dispatch(
                    new CreateCollection(
                        collectionId: $newCollectionId->toString(),
                        playerId: $playerId,
                        name: $collection,
                        description: $data->collectionDescription,
                        visibility: $data->collectionVisibility,
                    ),
                );

                $targetCollectionId = $newCollectionId->toString();
            } catch (HandlerFailedException $exception) {
                // If collection already exists, we can still proceed
                if ($exception->getPrevious() instanceof CollectionAlreadyExists) {
                    $targetCollectionId = $exception->getPrevious()->collectionId;
                } else {
                    throw $exception;
                }
            }
        }

        return $targetCollectionId;
    }

    private function toCollection(null|string $collectionId, string $playerId): Response
    {
        if ($collectionId === null) {
            return $this->redirectToRoute('system_collection_detail', ['playerId' => $playerId, ...$this->inTheAppsMark()]);
        }

        return $this->redirectToRoute('collection_detail', ['collectionId' => $collectionId, ...$this->inTheAppsMark()]);
    }

    /**
     * @param FormInterface<PuzzleAddFormData> $form
     */
    private function handleException(HandlerFailedException $exception, FormInterface $form): null|FirstTryAssessment
    {
        $realException = $exception->getPrevious();

        if ($realException instanceof FirstTryAlreadyTaken) {
            // Somebody saved a first try in the meantime - the notice explains what the handler saw
            $form->addError(new FormError($this->translator->trans('first_try.form_error')));

            return $realException->assessment;
        }

        // Didn't finish within the time limit: a refusal of the unfinished result goes on its field
        if ($realException !== null && UnfinishedResultFields::refused($realException, $form, $this->translator)) {
            return null;
        }

        if ($realException instanceof CanNotAssembleEmptyGroup) {
            $form->addError(new FormError($this->translator->trans('forms.empty_group_error')));
        } elseif ($realException instanceof SuspiciousPpm) {
            $form->addError(new FormError($this->translator->trans('forms.too_high_ppm')));
        } else {
            // No plain "try again" - the player first checks whether the result is there already
            $form->addError(new FormError($this->translator->trans('forms.could_not_save')));

            $this->logger->warning('Puzzle time could not be added', [
                'exception' => $exception,
            ]);
        }

        return null;
    }
}
