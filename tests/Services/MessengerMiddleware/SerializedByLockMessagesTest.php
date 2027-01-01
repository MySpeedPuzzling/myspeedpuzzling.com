<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\MessengerMiddleware;

use Closure;
use Error;
use SpeedPuzzling\Web\Events\PuzzleListedForSale;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Message\EditCompetitionSeries;
use SpeedPuzzling\Web\Message\LookAtChangedRegistrationAnswers;
use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Message\AllowLoungeCamera;
use SpeedPuzzling\Web\Message\AnswerTableKnock;
use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Message\CallTablesBack;
use SpeedPuzzling\Web\Message\CopyRoundPuzzlesToNights;
use SpeedPuzzling\Web\Message\JoinOnlineTable;
use SpeedPuzzling\Web\Message\LeaveOnlineTable;
use SpeedPuzzling\Web\Message\OpenOnlineTable;
use SpeedPuzzling\Web\Message\TidyOnlineTables;
use SpeedPuzzling\Web\Message\VisitOnlineTable;
use SpeedPuzzling\Web\Message\LowerRaisedHand;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\SendLoungeMessage;
use SpeedPuzzling\Web\Message\DropVoicesOfBeforeTheRound;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Message\StopLoungeCamera;
use SpeedPuzzling\Web\Message\TakePersonOutOfVenue;
use SpeedPuzzling\Web\Message\DeleteOnlineMessage;
use SpeedPuzzling\Web\Message\ReportOnlineMessage;
use SpeedPuzzling\Web\Message\AnswerOnlineMessageReport;
use SpeedPuzzling\Web\Message\SendOnlineReply;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Message\DeleteLiveVideoPeopleOfDeletedEvent;
use SpeedPuzzling\Web\Message\PruneLiveVideoPeople;
use SpeedPuzzling\Web\Message\RecordLiveVideoMember;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Message\RetryLiveVideoRemoval;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Message\SignalOnlinePeopleChanged;
use SpeedPuzzling\Web\Message\SyncLiveVideoRoles;
use SpeedPuzzling\Web\Message\RefreshResultInFeed;
use SpeedPuzzling\Web\Message\RecordResultInFeed;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SpeedPuzzling\Web\Events\CompetitionRoundsChanged;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Events\PuzzleMergeApproved;
use SpeedPuzzling\Web\Events\PuzzleMergeReverted;
use SpeedPuzzling\Web\Events\SeriesEditionsChanged;
use SpeedPuzzling\Web\Message\AddComparisonSubject;
use SpeedPuzzling\Web\Message\AddCompetition;
use SpeedPuzzling\Web\Message\AddCompetitionDisplay;
use SpeedPuzzling\Web\Message\AddCompetitionReferee;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddCompetitionSeries;
use SpeedPuzzling\Web\Message\AddImportRows;
use SpeedPuzzling\Web\Message\RecordAdvanceRunEvents;
use SpeedPuzzling\Web\Message\RegisterAdvanceMedia;
use SpeedPuzzling\Web\Message\StartAdvanceRun;
use SpeedPuzzling\Web\Message\SendAdvanceRun;
use SpeedPuzzling\Web\Message\DecideAdvanceRun;
use SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunLock;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Message\AddLeagueEntrant;
use SpeedPuzzling\Web\Message\AddLeagueEntrantsFromEntries;
use SpeedPuzzling\Web\Message\AddLeagueManager;
use SpeedPuzzling\Web\Message\AddLeaguePlanPuzzlesToNights;
use SpeedPuzzling\Web\Message\AddPuzzle;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Message\AddTableRow;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AnnounceRankingChange;
use SpeedPuzzling\Web\Message\AnswerAdvanceFirstTry;
use SpeedPuzzling\Web\Message\AnswerOnlineResultWindow;
use SpeedPuzzling\Web\Message\AnswerRankingEventPair;
use SpeedPuzzling\Web\Message\AnswerRankingWho;
use SpeedPuzzling\Web\Message\ApplyEventResultsTab;
use SpeedPuzzling\Web\Message\ApplyParticipantImport;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ApplyWaitingEventLinks;
use SpeedPuzzling\Web\Message\ApproveCompetition;
use SpeedPuzzling\Web\Message\ApproveCompetitionSeries;
use SpeedPuzzling\Web\Message\ApproveOrganization;
use SpeedPuzzling\Web\Message\ApprovePuzzle;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\AssignEventToOrganization;
use SpeedPuzzling\Web\Message\BackfillCompetitionRoundSlugs;
use SpeedPuzzling\Web\Message\BackfillRoundPuzzleReveals;
use SpeedPuzzling\Web\Message\BackfillRoundTimezones;
use SpeedPuzzling\Web\Message\BringBackRankingPerson;
use SpeedPuzzling\Web\Message\CancelMembershipSubscription;
use SpeedPuzzling\Web\Message\CancelRoundStart;
use SpeedPuzzling\Web\Message\ChangeCompetitionDisplayFollow;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChangeHiddenResultRelease;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Message\ChangeRoundTableNumbersUsage;
use SpeedPuzzling\Web\Message\ChangeTimeProposalPuzzles;
use SpeedPuzzling\Web\Message\ChangeWhoSolvedResults;
use SpeedPuzzling\Web\Message\CheckInParticipant;
use SpeedPuzzling\Web\Message\CheckOnlineRoundFinishPhotos;
use SpeedPuzzling\Web\Message\ChangeRegistrationPhone;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Message\DeleteRegistrationQuestion;
use SpeedPuzzling\Web\Message\EditRegistrationQuestion;
use SpeedPuzzling\Web\Message\MoveRegistrationQuestion;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ChooseSolvingTimeRound;
use SpeedPuzzling\Web\Message\ClaimEventResultSlot;
use SpeedPuzzling\Web\Message\ClearComparisonLineUp;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Message\ConfirmRankingPerson;
use SpeedPuzzling\Web\Message\ConnectRankingPerson;
use SpeedPuzzling\Web\Message\ConvertCompetitionToSeries;
use SpeedPuzzling\Web\Message\CopyRoundPeople;
use SpeedPuzzling\Web\Message\CreateCompetitionAdvancementStep;
use SpeedPuzzling\Web\Message\CreateCompetitionStanding;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Message\CreateOnlinePairingCode;
use SpeedPuzzling\Web\Message\CreateOrganizationFromSeries;
use SpeedPuzzling\Web\Message\DeleteCompetitionAdvancementStep;
use SpeedPuzzling\Web\Message\DeleteCompetitionRound;
use SpeedPuzzling\Web\Message\DeleteCompetitionSeries;
use SpeedPuzzling\Web\Message\DeleteCompetitionStanding;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\DeleteLeague;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DuplicateCompetition;
use SpeedPuzzling\Web\Message\EditCompetitionAdvancementStep;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\EditCompetitionStanding;
use SpeedPuzzling\Web\Message\EditHiddenResult;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditRanking;
use SpeedPuzzling\Web\Message\EditUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EraseParticipantEmails;
use SpeedPuzzling\Web\Message\FinishImport;
use SpeedPuzzling\Web\Message\FinishSettledImport;
use SpeedPuzzling\Web\Message\GenerateTableLayout;
use SpeedPuzzling\Web\Message\GoOnWithImport;
use SpeedPuzzling\Web\Message\DeletePersonName;
use SpeedPuzzling\Web\Message\ImportLeagueRoster;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\AnswerGuestLink;
use SpeedPuzzling\Web\Message\KeepDuplicateCopy;
use SpeedPuzzling\Web\Message\KeepPuzzleOfHiddenResultSecret;
use SpeedPuzzling\Web\Message\KeepRankingPeopleApart;
use SpeedPuzzling\Web\Message\KeepRoundPuzzleHiddenEverywhere;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Message\LinkLeagueEntry;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Message\LinkLeaguePartners;
use SpeedPuzzling\Web\Message\LinkSolvingTimesToEvent;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\MergeLeagueEntrants;
use SpeedPuzzling\Web\Message\MergeRankingPeople;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Message\MoveEventsToSeries;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Message\MoveRoundToCompetition;
use SpeedPuzzling\Web\Message\NameRankingPerson;
use SpeedPuzzling\Web\Message\PlanLeaguePuzzles;
use SpeedPuzzling\Web\Message\PromoteParticipantFromWaitlist;
use SpeedPuzzling\Web\Message\ProposeRoundTime;
use SpeedPuzzling\Web\Message\PublishCompetition;
use SpeedPuzzling\Web\Message\PublishCompetitionSeries;
use SpeedPuzzling\Web\Message\PublishCompetitionStanding;
use SpeedPuzzling\Web\Message\PublishEventIntoSeries;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Message\PublishLeagueWizard;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\ReconcileRoundResults;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\RecordOnlineProfileResult;
use SpeedPuzzling\Web\Message\RefuseParticipantClaimInvitations;
use SpeedPuzzling\Web\Message\RegisterOnlineMedia;
use SpeedPuzzling\Web\Message\RejectPuzzleChangeRequest;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Message\RemoveLeagueManager;
use SpeedPuzzling\Web\Message\RemovePuzzleFromCompetitionRound;
use SpeedPuzzling\Web\Message\RemoveRankingImport;
use SpeedPuzzling\Web\Message\RemoveRankingImportedPoints;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\Message\RestoreLeagueEntrant;
use SpeedPuzzling\Web\Message\RestorePuzzleImage;
use SpeedPuzzling\Web\Message\RevealPuzzleOfHiddenResult;
use SpeedPuzzling\Web\Message\RevealPuzzlesTheStopwatchMissed;
use SpeedPuzzling\Web\Message\RevealRoundPuzzleNow;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SaveEventWizardExtras;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\SendOnlineHostMessage;
use SpeedPuzzling\Web\Message\SendOnlineJoinLinkEmail;
use SpeedPuzzling\Web\Message\SendAnswerReminder;
use SpeedPuzzling\Web\Message\SendParticipantClaimInvitation;
use SpeedPuzzling\Web\Message\SendParticipantClaimInvitations;
use SpeedPuzzling\Web\Message\SetCompetitionDivisions;
use SpeedPuzzling\Web\Message\SetCompetitionRoundPuzzles;
use SpeedPuzzling\Web\Message\SetLeagueDivisionPuzzles;
use SpeedPuzzling\Web\Message\SetLeagueDivisionSettings;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Message\SetLeagueEventDivisions;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Message\SetLeaguePlanVisibility;
use SpeedPuzzling\Web\Message\SetLeaguePlannedPuzzles;
use SpeedPuzzling\Web\Message\SetLeaguePuzzleSets;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Message\SetRoundEntryDivisions;
use SpeedPuzzling\Web\Message\SetRoundSpotlight;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPlaces;
use SpeedPuzzling\Web\Message\SetUpOnlineTimingForRounds;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPuzzles;
use SpeedPuzzling\Web\Message\ShowRankingImportedNames;
use SpeedPuzzling\Web\Message\SplitRankingPerson;
use SpeedPuzzling\Web\Message\StartLeagueWizard;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\Message\StartSandboxDemoRoundStopwatch;
use SpeedPuzzling\Web\Message\StopRoundStopwatch;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Message\UndoAutoRemoval;
use SpeedPuzzling\Web\Message\UndoImportRows;
use SpeedPuzzling\Web\Message\UndoParticipantCheckIn;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Message\UnmarkParticipantPaid;
use SpeedPuzzling\Web\Message\UnpublishCompetition;
use SpeedPuzzling\Web\Message\UnpublishCompetitionStanding;
use SpeedPuzzling\Web\Message\UnpublishLeague;
use SpeedPuzzling\Web\Message\UnpublishRoundResults;
use SpeedPuzzling\Web\Message\UpdateMembershipSubscription;
use SpeedPuzzling\Web\Message\UpdateWjpcPlayerId;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Message\WithdrawTimeProposal;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\AdvanceDistribution;
use SpeedPuzzling\Web\Value\AdvancementStepSettings;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\ComparisonKind;
use SpeedPuzzling\Web\Value\CompetitionDisplaysLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use SpeedPuzzling\Web\Value\DisplayKind;
use SpeedPuzzling\Web\Value\DivisionInput;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\EntryDivisionInput;
use SpeedPuzzling\Web\Value\League\LeagueDivisionsFrom;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\NightForPuzzles;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\Ranking\RankingPairAnswer;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use SpeedPuzzling\Web\Value\ParticipantImportRows;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Tests\MessageHandler\SetUpOnlineEveningHandlerTest;
use SpeedPuzzling\Web\Value\StandingRules;
use SpeedPuzzling\Web\Value\WholeTeamActor;
use SplFileInfo;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class SerializedByLockMessagesTest extends TestCase
{
    /**
     * TerminateMembershipDueToDisputeHandler still locks inside the handler (its subscription id
     * is only known after asking Stripe) - it stays mutually exclusive with these two only while
     * all three use the very same key.
     */
    public function testOneChangeOfWhoSolvedManyResultsAtATimePerPlayer(): void
    {
        $key = (new ChangeWhoSolvedResults('018D0000-0000-0000-0000-00000000000A', ['one'], ['Sam']))->lockKey();

        self::assertSame($key, (new ChangeWhoSolvedResults('018d0000-0000-0000-0000-00000000000a', ['two'], []))->lockKey());
        self::assertNotSame($key, (new ChangeWhoSolvedResults('018d0000-0000-0000-0000-00000000000b', ['one'], ['Sam']))->lockKey());
    }

    public function testMembershipMessagesLockTheSubscriptionUnderTheSameKey(): void
    {
        self::assertSame('stripe-subscription-sub_123', (new UpdateMembershipSubscription('sub_123'))->lockKey());
        self::assertSame('stripe-subscription-sub_123', (new CancelMembershipSubscription('sub_123'))->lockKey());
    }

    /**
     * "Add" of a spreadsheet import (docs/features/data-import/adding.md): one at a time per player, whatever import
     * and rows it names - "is one running?", the day's count and the queueing are one step. An Undo is one at a time
     * per import, whoever asks.
     */
    public function testAnAddOfImportRowsLocksThePlayerAndAnUndoTheImport(): void
    {
        $player = '018D0000-0000-0000-0000-00000000000A';
        $key = (new AddImportRows('request', 'import', $player))->lockKey();

        self::assertSame('data-import-add-018d0000-0000-0000-0000-00000000000a', $key);
        self::assertSame($key, (new AddImportRows('other-request', 'other-import', strtolower($player), ['row'], ['puzzle']))->lockKey());
        self::assertNotSame($key, (new AddImportRows('request', 'import', '018d0000-0000-0000-0000-00000000000b'))->lockKey());

        // Finishing an import, going on with it and the daily sweep's look wait for the player's "Add" (and it for them)
        self::assertSame($key, (new FinishImport('import', $player))->lockKey());
        self::assertSame($key, (new GoOnWithImport('import', $player))->lockKey());
        self::assertSame($key, (new FinishSettledImport('import', $player))->lockKey());

        $import = '018D0000-0000-0000-0000-0000000000C1';
        $undo = (new UndoImportRows('request', $import, $player, DataImportUndoScope::Import))->lockKey();

        self::assertSame('data-import-undo-018d0000-0000-0000-0000-0000000000c1', $undo);
        self::assertSame($undo, (new UndoImportRows('other-request', strtolower($import), 'an-admin', DataImportUndoScope::Batch, 'batch', asAdmin: true, reason: 'why'))->lockKey());
    }

    /**
     * Every add of one owner waits for the previous one to commit, whatever it adds - the cap is counted per owner
     */
    public function testComparisonAddsLockTheOwnersLineUps(): void
    {
        $owner = '018d0000-0000-0000-0000-00000000000A';
        $key = (new AddComparisonSubject($owner, 'p-018d0000-0000-0000-0000-00000000000b'))->lockKey();

        self::assertSame('comparison-line-up-018d0000-0000-0000-0000-00000000000a', $key);
        self::assertSame($key, (new AddComparisonSubject(strtolower($owner), 't-018d0000-0000-0000-0000-00000000000c', '018d0000-0000-0000-0000-00000000000d'))->lockKey());
        self::assertNotSame($key, (new AddComparisonSubject('018d0000-0000-0000-0000-00000000000e', 'p-018d0000-0000-0000-0000-00000000000b'))->lockKey());

        // "Clear" waits for the adds of the same owner and they for it - an add never lands half way through a clear
        self::assertSame($key, (new ClearComparisonLineUp($owner, ComparisonKind::Pairs))->lockKey());
    }

    /**
     * Galleries (docs/features/galleries.md §4.1, §9): every create and delete of one owner's albums, and their photo
     * wall's sharing, wait for each other under one key - the 3-gallery cap is counted inside it, so two creates at once
     * (two tabs) never pass the cap (the waiting itself: LockUntilCommittedMiddlewareTest)
     */
    public function testEveryCreateAndDeleteOfAnOwnersGalleriesLocksTheOwner(): void
    {
        $owner = '018D0000-0000-0000-0000-00000000000A';
        $key = (new \SpeedPuzzling\Web\Message\CreateGallery('018d0000-0000-7000-8000-000000000001', $owner, 'One', null, \SpeedPuzzling\Web\Value\GalleryVisibility::OnlyMe))->lockKey();

        self::assertSame('gallery-owner-018d0000-0000-0000-0000-00000000000a', $key);
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\CreateGallery('018d0000-0000-7000-8000-000000000002', strtolower($owner), 'Two', 'text', \SpeedPuzzling\Web\Value\GalleryVisibility::Link, true, ['r']))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\DeleteGallery('018d0000-0000-7000-8000-000000000001', $owner))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\SharePhotoWall($owner))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\StopSharingPhotoWall($owner))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\ResetPhotoWallLink($owner))->lockKey());
        self::assertNotSame($key, (new \SpeedPuzzling\Web\Message\CreateGallery('018d0000-0000-7000-8000-000000000003', '018d0000-0000-0000-0000-00000000000b', 'Other', null, \SpeedPuzzling\Web\Value\GalleryVisibility::OnlyMe))->lockKey());
    }

    /**
     * Every message that changes a puzzle's record waits for the others on the same puzzle - the record version check
     * (PuzzleRecordVersion) runs inside the transaction, so two saves must not check at the same moment
     */
    public function testEveryChangeOfAPuzzleRecordLocksThePuzzle(): void
    {
        $puzzleId = '018D0003-0000-0000-0000-000000000001';
        $key = 'puzzle-018d0003-0000-0000-0000-000000000001';
        $values = new PuzzleRecordValues(name: 'Puzzle', nameLanguage: null, alternativeNames: new PuzzleNames(), manufacturerId: null, piecesCount: 500, eans: EanList::fromStored(null), brandCodes: BrandCodeList::fromStored(null));

        self::assertSame($key, (new EditPuzzle($puzzleId, 'editor', $values))->lockKey());
        self::assertSame($key, (new ApprovePuzzle($puzzleId, 'reviewer', 'Puzzle', null, new PuzzleNames(), 500, EanList::fromStored(null), BrandCodeList::fromStored(null)))->lockKey());
        self::assertSame($key, (new ApprovePuzzleChangeRequest('change-request', $puzzleId, 'reviewer'))->lockKey());
        // Deciding a request either way - never an approval and a rejection of one request both
        self::assertSame($key, (new RejectPuzzleChangeRequest('change-request', $puzzleId, 'reviewer', 'reason'))->lockKey());
        self::assertSame($key, (new ApprovePuzzleMergeRequest('merge-request', 'reviewer', $puzzleId, 'Puzzle', null, null, 500, null, null))->lockKey());
        self::assertSame($key, (new LinkEanToPuzzle($puzzleId, 'player', '4005556147090'))->lockKey());
        // "Restore this picture" on the history - a direct edit of the picture
        self::assertSame($key, (new RestorePuzzleImage($puzzleId, 'decision', 'moderator'))->lockKey());
        // An image pipeline proposal is checked against the puzzle's picture and the proposals before it
        self::assertSame($key, (new SubmitPuzzleChangeRequest('change-request', $puzzleId, 'player', 'Puzzle', null, 500, EanList::fromStored(null), BrandCodeList::fromStored(null), null, new PuzzleNames(), null))->lockKey());
        self::assertSame($key, (new AddPuzzle(
            Uuid::fromString($puzzleId),
            'player',
            'Puzzle',
            'Brand',
            500,
            new UploadedFile(__FILE__, 'box.jpg', test: true),
            EanList::fromStored(null),
            BrandCodeList::fromStored(null),
        ))->lockKey());
    }

    /**
     * "Link my results" (creation-wizard.md "Backfill"): one at a time per player - a double submit waits and finds the
     * times linked or waiting, never two waiting rows for one time
     */
    public function testLinkingResultsLocksThePlayer(): void
    {
        $key = (new LinkSolvingTimesToEvent('018D0000-0000-0000-0000-00000000000A', 'event', null, []))->lockKey();

        self::assertSame('link-times-018d0000-0000-0000-0000-00000000000a', $key);
        self::assertSame($key, (new LinkSolvingTimesToEvent('018d0000-0000-0000-0000-00000000000a', null, 'series', ['time']))->lockKey());
    }

    /**
     * Every write to an event's participants takes turns with the others under the import's key
     * (docs/features/competitions-management/registration.md, participants-spreadsheet.md D13): two registrations
     * never both take the last spot, an import never plans over a registration that is half way through.
     */
    public function testEveryWriteToAnEventsParticipantsLocksTheEventUnderTheImportsKey(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000002';
        $participantId = '018d0006-0000-0000-0000-000000000001';
        $key = (new ApplyParticipantImport($competitionId, new ParticipantImportRows([]), 'update', 'fingerprint'))->lockKey();

        self::assertSame('participant-import-018d0004-0000-0000-0000-000000000002', $key);
        self::assertSame($key, CompetitionParticipantsLock::key($competitionId));
        self::assertSame($key, (new JoinCompetition($competitionId, 'player'))->lockKey());
        self::assertSame($key, (new JoinCompetition(strtolower($competitionId), 'player', $participantId))->lockKey());
        self::assertSame($key, (new LeaveCompetition($competitionId, 'player'))->lockKey());
        // People choose their rounds: the last place of a round is given once
        self::assertSame($key, (new ChooseRegistrationRounds($competitionId, 'player', ['round']))->lockKey());
        self::assertSame($key, (new ChangeRegistrationPhone($competitionId, 'player', '012 345 678', ''))->lockKey());
        // The organiser's own questions: ten at most are counted, and an answer never lands on a question being deleted
        self::assertSame($key, (new ChangeRegistrationAnswers($competitionId, 'player', new RegistrationOwnAnswers(), new RegistrationOwnAnswers()))->lockKey());
        self::assertSame($key, (new AddRegistrationQuestion($competitionId, Uuid::uuid7(), RegistrationQuestionKind::YesNo, new RegistrationQuestionDraft('Parking?')))->lockKey());
        self::assertSame($key, (new EditRegistrationQuestion($competitionId, 'question', new RegistrationQuestionDraft('Parking?')))->lockKey());
        self::assertSame($key, (new MoveRegistrationQuestion($competitionId, 'question', up: true))->lockKey());
        self::assertSame($key, (new PutRegistrationQuestionAside($competitionId, 'question'))->lockKey());
        self::assertSame($key, (new DeleteRegistrationQuestion($competitionId, 'question'))->lockKey());
        self::assertSame($key, (new ManageRoundRegistration($competitionId, $participantId, RoundRegistrationAction::MarkPaid))->lockKey());
        self::assertSame($key, (new MarkParticipantPaid($competitionId, $participantId))->lockKey());
        self::assertSame($key, (new UnmarkParticipantPaid($competitionId, $participantId))->lockKey());
        self::assertSame($key, (new PromoteParticipantFromWaitlist($competitionId, $participantId))->lockKey());
        self::assertSame($key, (new CheckInParticipant($competitionId, $participantId))->lockKey());
        self::assertSame($key, (new UndoParticipantCheckIn($competitionId, $participantId))->lockKey());
        self::assertSame($key, (new ChangeCompetitionRegistrationSettings($competitionId, true, 10, null, null, 'Europe/Prague', null, null))->lockKey());
        self::assertSame($key, (new ApplyParticipantSheetChanges($competitionId, 'player', null, [], dryRun: true))->lockKey());
        self::assertSame($key, (new CopyRoundPeople($competitionId, 'round', null, 'player', dryRun: true))->lockKey());
        // The online review's confirmation records the official result - the same lock as every other official result
        self::assertSame($key, (new ConfirmOnlineResult($competitionId, 'round', $participantId, null, OnlineConfirmedSource::Reviewer, 1200, 'player', RoundEntryResult::none()))->lockKey());
        // What went to a profile and the window's answers about it take turns: an answer reads the link of now
        // (docs/features/online-competitions/venue-parts.md §1)
        self::assertSame($key, (new AnswerOnlineResultWindow($competitionId, 'round', $participantId, firstTry: true, keepPhoto: null, photoPublic: null))->lockKey());
        self::assertSame($key, (new RecordOnlineProfileResult($competitionId, 'round', 'entry', 'player', 'time', OnlineProfileResultStatus::Added))->lockKey());
        // Back to draft only while nobody joined - a join waits for the check (docs/features/organizations/README.md)
        self::assertSame($key, (new UnpublishCompetition($competitionId))->lockKey());
        // A Reset of an online round checks the round's official results and starts a fresh run
        self::assertSame($key, (new ResetRoundStopwatch('round', $competitionId))->lockKey());
        // A competitor's time proposal and its undo (competition toolkit P1) - "one pending per entry" and "none once a
        // result exists" are checked under the same lock as the judges' result writes
        self::assertSame($key, (new ProposeRoundTime($competitionId, 'round', 'team:' . $participantId, 'proposal', 'player', 1, 1))->lockKey());
        self::assertSame($key, (new WithdrawTimeProposal(strtolower($competitionId), 'proposal', 'player'))->lockKey());
        // Claim invitations (participant-linking.md §5.5): recorded and refused under the lock every participant write takes
        self::assertSame($key, (new SendParticipantClaimInvitations($competitionId, [$participantId], 'player'))->lockKey());
        self::assertSame($key, (new SendParticipantClaimInvitations($competitionId, null, 'player'))->lockKey());
        self::assertSame($key, (new RefuseParticipantClaimInvitations($competitionId, $participantId))->lockKey());
        // v2 C2: the puzzle choice of a pending proposal - never lands on one a judge decided meanwhile
        self::assertSame($key, (new ChangeTimeProposalPuzzles(strtolower($competitionId), 'proposal', 'player', null))->lockKey());
        // Publishing waits for an official result write: the online automatic confirmation reads "published" before it
        // withdraws a result (OnlineAutoConfirmation), so a publish never lands between the read and the write
        self::assertSame($key, (new PublishRoundResults(strtolower($competitionId), 'round'))->lockKey());
        self::assertSame($key, (new UnpublishRoundResults($competitionId, 'round'))->lockKey());
    }

    /**
     * The standings' writes (competition toolkit A6) take turns with round deletes and moves, which prune standings - a
     * round going away is never saved into a standing meanwhile.
     */
    public function testStandingWritesLockTheEventLikeRoundDeletes(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000002';
        $key = CompetitionParticipantsLock::key($competitionId);

        self::assertSame($key, (new DeleteCompetitionRound('round', strtolower($competitionId)))->lockKey());
        self::assertSame($key, (new CreateCompetitionStanding(Uuid::uuid7(), $competitionId, 'Overall', RoundCategory::Solo, ['round'], new StandingRules()))->lockKey());
        self::assertSame($key, (new EditCompetitionStanding('standing', $competitionId, 'Overall', RoundCategory::Duo, ['round'], new StandingRules()))->lockKey());
        self::assertSame($key, (new DeleteCompetitionStanding('standing', strtolower($competitionId)))->lockKey());
        self::assertSame($key, (new PublishCompetitionStanding('standing', strtolower($competitionId)))->lockKey());
        self::assertSame($key, (new UnpublishCompetitionStanding('standing', $competitionId))->lockKey());
    }

    /**
     * The creation wizard's Extras in one transaction (SaveEventWizardExtras, SerializedByLocks): the event's own key
     * first, plus the key of every nested message that takes another one - the displays' when a display is set up, the
     * referees' when a judge is added - so none of them is released before the composite's commit.
     */
    public function testTheWizardsExtrasHoldTheEventsKeyAndTheirNestedMessagesKeys(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000003';
        $display = new AddCompetitionDisplay(Uuid::uuid7(), $competitionId, DisplayKind::Screen, 'Timer screen', 'en', null);
        $referee = new AddCompetitionReferee($competitionId, 'player', 'organiser');

        $none = new SaveEventWizardExtras($competitionId);
        self::assertSame(CompetitionParticipantsLock::key($competitionId), $none->lockKey());
        self::assertSame([], $none->moreLockKeys());

        $withDisplay = new SaveEventWizardExtras($competitionId, displays: ['timerScreen' => $display]);
        self::assertSame(CompetitionParticipantsLock::key($competitionId), $withDisplay->lockKey());
        self::assertSame([CompetitionDisplaysLock::key($competitionId)], $withDisplay->moreLockKeys());
        self::assertSame($display->lockKey(), $withDisplay->moreLockKeys()[0]);

        $withReferee = new SaveEventWizardExtras($competitionId, addReferees: [$referee]);
        self::assertSame([$referee->lockKey()], $withReferee->moreLockKeys());

        $both = new SaveEventWizardExtras($competitionId, addReferees: [$referee], displays: ['timerScreen' => $display]);
        $keys = $both->moreLockKeys();
        sort($keys);
        $expected = [$referee->lockKey(), CompetitionDisplaysLock::key($competitionId)];
        sort($expected);
        self::assertSame($expected, $keys);
    }

    /**
     * "An online evening" (SetUpOnlineEvening, creation-wizard.md "An online evening"): the whole evening under the new
     * event's key - the key its online timing (SaveEventWizardExtras) and every nested lock-taking message take - plus
     * whatever more keys that part needs.
     */
    public function testAnOnlineEveningHoldsTheEventsKeyAndItsOnlineTimingsKeys(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000004';
        $startsAt = new \DateTimeImmutable('2027-03-04 18:00:00');
        $evening = SetUpOnlineEveningHandlerTest::evening(strtolower($competitionId), $startsAt, RoundPuzzleReveal::automaticRevealAt($startsAt, RoundPuzzleReveal::DEFAULT_DELAY_MINUTES));

        self::assertSame(CompetitionParticipantsLock::key($competitionId), $evening->lockKey());
        self::assertSame($evening->onlineTiming->lockKey(), $evening->lockKey());
        self::assertSame($evening->onlineTiming->moreLockKeys(), $evening->moreLockKeys());
    }

    /**
     * The divisions (shared-puzzles-and-divisions.md D1): the list + round subsets and entries' divisions are written
     * under the event's participants lock - entries are participant data, and a round deleted or moved meanwhile never
     * gets a subset.
     */
    public function testEveryStageWriteLocksTheEventsStage(): void
    {
        // The stage and its slides (venue-parts.md §3): one key per event, never the participants' - a click never waits
        // behind a results write, and two hosts' clicks take turns (the state number refuses the older one)
        $competitionId = '018D0004-0000-0000-0000-000000000002';
        $key = \SpeedPuzzling\Web\Value\StageLock::key($competitionId);

        self::assertSame($key, (new \SpeedPuzzling\Web\Message\SetOnlineStage($competitionId, 'hall:x:2026-01-01', 'player', \SpeedPuzzling\Web\Value\StageAct::GoLive, 0))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\RecordOnlineSlides($competitionId, 'player', []))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\ArrangeOnlineSlides($competitionId, 'player', []))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\HoldOnlineSlide($competitionId, 'player', 'slide', true))->lockKey());
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\RemoveOnlineSlide($competitionId, 'player', 'slide'))->lockKey());
        // The Broadcast's overlays and who of the Stage it hides (venue-parts.md §3 "As built: B")
        self::assertSame($key, (new \SpeedPuzzling\Web\Message\ChangeBroadcastShow($competitionId, 'hall:x:2026-01-01', 'player', true, overlay: 'clock'))->lockKey());
        self::assertNotSame(CompetitionParticipantsLock::key($competitionId), $key);
        // The pictures are converted outside any lock and transaction (#1045's shape)
        self::assertNotContains(SerializedByLock::class, (array) class_implements(\SpeedPuzzling\Web\Message\AddOnlineSlides::class));
        self::assertContains(\SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction::class, (array) class_implements(\SpeedPuzzling\Web\Message\AddOnlineSlides::class));
    }

    /**
     * A solve recorded in advance (venue-parts.md §7): every batch of events and every picture of a phone takes its run's key
     * only - the event's key is for the steps that may touch official results. Whoever needs both takes the event's first.
     */
    public function testAPhoneRecordingInAdvanceHoldsItsOwnRunAndNotTheEvent(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000002';
        $event = CompetitionParticipantsLock::key($competitionId);
        $run = OnlineAdvanceRunLock::key('018D0004-0000-0000-0000-0000000000AA');

        self::assertSame($run, OnlineAdvanceRunLock::key('018d0004-0000-0000-0000-0000000000aa'));
        self::assertSame($run, (new RecordAdvanceRunEvents($competitionId, 'round', 'participant', '018D0004-0000-0000-0000-0000000000AA', 'device', []))->lockKey());
        self::assertSame($run, (new RegisterAdvanceMedia('media', $competitionId, 'round', 'participant', '018D0004-0000-0000-0000-0000000000AA', OnlineMediaKind::Button, 1, 1, 'image/jpeg'))->lockKey());

        foreach (
            [
            new StartAdvanceRun($competitionId, 'round', 'participant', '018D0004-0000-0000-0000-0000000000AA', 'device'),
            new SendAdvanceRun($competitionId, 'round', 'participant', '018D0004-0000-0000-0000-0000000000AA'),
            new AnswerAdvanceFirstTry($competitionId, 'round', 'participant', '018D0004-0000-0000-0000-0000000000AA', true),
            new DecideAdvanceRun($competitionId, 'round', '018D0004-0000-0000-0000-0000000000AA', 'host', true, OnlineAdvanceRunStatus::Sent),
            new GiveAnotherAdvanceTry($competitionId, 'round', '018D0004-0000-0000-0000-0000000000AA', 'host', OnlineAdvanceRunStatus::Refused),
            new DropAdvanceRun($competitionId, 'round', '018D0004-0000-0000-0000-0000000000AA', 'host', OnlineAdvanceRunStatus::Running),
            ] as $message
        ) {
            self::assertSame($event, $message->lockKey(), $message::class);
            self::assertSame([$run], $message->moreLockKeys(), $message::class);
        }
    }

    public function testDivisionWritesLockTheEvent(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000002';
        $key = CompetitionParticipantsLock::key($competitionId);

        self::assertSame($key, (new SetCompetitionDivisions($competitionId, [new DivisionInput('division', 'Senior')], []))->lockKey());
        self::assertSame($key, (new SetRoundEntryDivisions(strtolower($competitionId), 'round', [new EntryDivisionInput('participant', null, 'Senior')]))->lockKey());
    }

    /**
     * The advancement steps' writes (competition toolkit A8) take turns with round deletes and moves, which prune steps.
     */
    public function testAdvancementStepWritesLockTheEventLikeRoundDeletes(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000002';
        $key = CompetitionParticipantsLock::key($competitionId);
        $settings = new AdvancementStepSettings(['group'], ['final'], AdvanceDistribution::Single);

        self::assertSame($key, (new CreateCompetitionAdvancementStep(Uuid::uuid7(), $competitionId, null, $settings))->lockKey());
        self::assertSame($key, (new EditCompetitionAdvancementStep('step', $competitionId, 'Groups', $settings))->lockKey());
        self::assertSame($key, (new DeleteCompetitionAdvancementStep('step', strtolower($competitionId)))->lockKey());
    }

    /**
     * The restructuring moves take the lock of the event the edition or round is in when the move is asked for
     * (docs/features/organizations/README.md "Restructuring tools", D7) - a registration or a round entry never lands
     * half way through a move.
     */
    public function testTheMovesLockTheEventTheyMoveFrom(): void
    {
        $competitionId = '018D0004-0000-0000-0000-000000000002';
        $key = CompetitionParticipantsLock::key($competitionId);

        self::assertSame($key, (new MoveEventToSeries($competitionId, 'series', 'player'))->lockKey());
        self::assertSame($key, (new MoveRoundToCompetition('round', $competitionId, 'target', 'player'))->lockKey());
        self::assertSame($key, (new PublishEventIntoSeries($competitionId, 'series', 'player'))->lockKey());
        // Several at once: every event's lock, in one order whatever the list's
        $other = '018D0004-0000-0000-0000-000000000001';
        $several = new MoveEventsToSeries([$competitionId, $other, strtolower($competitionId)], 'series', 'player');
        self::assertSame(CompetitionParticipantsLock::key($other), $several->lockKey());
        self::assertSame([$key], $several->moreLockKeys());
        // Turning the event into a series may delete its participants (dropParticipants) - the ones it checked
        // (docs/features/events-page/high-frequency-series.md P11)
        self::assertSame($key, (new ConvertCompetitionToSeries($competitionId, Uuid::uuid7(), keepAsEdition: false, dropParticipants: true))->lockKey());
    }

    /**
     * Nobody registers a whole pair or team at an edition while its series becomes an online one, where there are none. For one
     * event EditCompetition holds that event's lock, and so do the moves into a series or another event (the test above).
     */
    public function testASeriesGoingOnlineLocksEveryEdition(): void
    {
        $editions = ['018D0004-0000-0000-0000-000000000001', '018D0004-0000-0000-0000-000000000002'];

        self::assertSame(array_map(CompetitionParticipantsLock::key(...), $editions), self::seriesEdit($editions)->moreLockKeys());
        self::assertSame([], self::seriesEdit([])->moreLockKeys());
    }

    /**
     * @param list<string> $editionsGoingOnline
     */
    private static function seriesEdit(array $editionsGoingOnline): EditCompetitionSeries
    {
        return new EditCompetitionSeries(
            seriesId: '018D0006-0000-0000-0000-000000000001',
            name: 'Series',
            shortcut: null,
            description: null,
            link: null,
            isOnline: true,
            location: null,
            locationCountryCode: null,
            logo: null,
            maintainerIds: [],
            eligibility: null,
            schedule: null,
            eventTypes: null,
            editionsGoingOnline: $editionsGoingOnline,
        );
    }

    /**
     * Every league write takes turns per league (docs/features/leagues/README.md "Write model") - and none takes an
     * event's participants lock: nothing of an event is written.
     */
    public function testEveryLeagueWriteLocksTheLeague(): void
    {
        $leagueId = '018D0060-0000-0000-0000-000000000401';
        $key = LeagueLock::key($leagueId);
        $messages = [
            new CreateLeague(Uuid::fromString($leagueId), 'League', RoundCategory::Duo, 'series', null, null),
            new EditLeague($leagueId, 'League', null, RoundCategory::Duo, new LeagueRules()),
            new MoveLeagueHome($leagueId, null, 'organization', null),
            new PublishLeague($leagueId),
            new UnpublishLeague($leagueId),
            new DeleteLeague($leagueId),
            new SetLeagueDivisions($leagueId, [], actingPlayerId: null),
            new SetLeagueDivisionSettings($leagueId, LeagueDivisionsFrom::Event),
            new SetLeagueEventDivisions($leagueId, []),
            new SetLeagueGroups($leagueId, []),
            new SetLeagueDivisionPuzzles($leagueId, []),
            new SetLeaguePuzzleSets($leagueId, []),
            new SetLeaguePlanVisibility($leagueId, LeaguePlanVisibility::NightStart),
            new PlanLeaguePuzzles($leagueId, 1),
            new SetLeaguePlannedPuzzles($leagueId, []),
            new SetLeagueWeeks($leagueId, [], 'version', null),
            new AddRoundsToLeague($leagueId, [], null),
            new AddLeagueEntrant(Uuid::uuid7(), $leagueId, 'Team'),
            new EditLeagueEntrant('entrant', $leagueId, 'Team'),
            new RemoveLeagueEntrant('entrant', $leagueId),
            new AddLeagueManager($leagueId, 'player', 'acting'),
            new RemoveLeagueManager($leagueId, 'player', 'acting'),
            new UpsertLeagueEntrants($leagueId, []),
            new LinkLeagueParticipant($leagueId, 'participant', 'entrant'),
            new LinkLeaguePartners($leagueId),
            new UnlinkLeagueParticipant($leagueId, 'participant', 'entrant'),
            new RestoreLeagueEntrant('entrant', $leagueId),
            new MergeLeagueEntrants($leagueId, 'from', 'into'),
            new LinkLeagueEntry($leagueId, RoundEntryRef::team('018d0000-0000-0000-0000-000000000001'), null),
            new AddLeagueEntrantsFromEntries($leagueId, []),
            // ROSTER: the league's key first, each venue event's participants lock besides (testALeagueRosterAlsoLocksEveryVenue)
            new ImportLeagueRoster($leagueId, new RosterTable(), [], [], 'fingerprint'),
            // WIZ: the league wizard's composites - the league's key first; the puzzles step also each night's event
            // participants lock (it edits their rounds), never a league message under an event's lock
            new StartLeagueWizard(new CreateLeague(Uuid::fromString($leagueId), 'League', RoundCategory::Duo, 'series', null, null)),
            new SetUpLeagueWizardPlaces($leagueId, 'player', [], [], [], [], []),
            new SetUpLeagueWizardPuzzles($leagueId, [], []),
            // The puzzle plan's nights: the league's key first, each night's event besides
            new AddLeaguePlanPuzzlesToNights($leagueId, [], null),
            new PublishLeagueWizard(new PublishLeague($leagueId), []),
            // A ranking over time (docs/features/leagues/ranking.md)
            new AnswerRankingWho($leagueId, []),
            new ConfirmRankingPerson($leagueId, 'person'),
            new ConnectRankingPerson($leagueId, 'person', 'CODE'),
            new EditRanking($leagueId, 'Ranking', null, new RankingRules(), []),
            new ImportRankingPoints($leagueId, 'import', false, 'points.csv', [], false, null),
            new MergeRankingPeople($leagueId, 'kept', 'merged'),
            new NameRankingPerson($leagueId, 'person', null),
            new RecalculateRanking($leagueId),
            new RecalculateRankingRound($leagueId, 'round'),
            new RemoveRankingImport($leagueId, 'import'),
            new RemoveRankingImportedPoints($leagueId, 'person'),
            new ShowRankingImportedNames($leagueId, 'import', true),
            new AnswerRankingEventPair($leagueId, 'pair', RankingPairAnswer::Both),
            new KeepRankingPeopleApart($leagueId, 'person', 'other'),
            new BringBackRankingPerson($leagueId, 'taken-out'),
            new SplitRankingPerson($leagueId, 'person', []),
            // A person's name deleted for good, found in a ranking: the league's key first, then the events'
            new DeletePersonName('event', 'participant', 'player', [], [], [$leagueId]),
        ];

        self::assertSame('league:' . strtolower($leagueId), $key);

        foreach ($messages as $message) {
            self::assertSame($key, $message->lockKey(), $message::class);
        }

        // Every league message of src/Message is in the list above
        $listed = array_map(static fn (object $message): string => $message::class, $messages);

        foreach (self::phpFiles(dirname(__DIR__, 3) . '/src/Message') as $file) {
            [$class, , $source] = self::read($file);

            if (str_contains($source, 'LeagueLock::key(')) {
                self::assertContains($class, $listed, $class . ' takes the league lock - add it to this test');
            }
        }
    }

    /**
     * A league roster writes every venue's participants (docs/features/leagues/roster-import.md "Confirm"): it holds the
     * league's key and each venue's participants lock, in one transaction.
     */
    public function testALeagueRosterAlsoLocksEveryVenue(): void
    {
        $message = new ImportLeagueRoster('018d0060-0000-0000-0000-000000000401', new RosterTable(), [], ['018d0060-0000-0000-0000-000000000001', '018d0060-0000-0000-0000-000000000002'], 'fingerprint');

        self::assertSame(LeagueLock::key('018d0060-0000-0000-0000-000000000401'), $message->lockKey());
        self::assertSame([
            CompetitionParticipantsLock::key('018d0060-0000-0000-0000-000000000001'),
            CompetitionParticipantsLock::key('018d0060-0000-0000-0000-000000000002'),
        ], $message->moreLockKeys());
    }

    /**
     * The person's own event, every other one among the places and every ranking - in the one order of all locks
     */
    public function testDeletingANameLocksEveryEventItIsFoundIn(): void
    {
        [$first, $second] = ['018d0060-0000-0000-0000-000000000001', '018d0060-0000-0000-0000-000000000002'];
        [$league, $ranking] = ['018d0060-0000-0000-0000-000000000401', '018d0060-0000-0000-0000-000000000402'];
        // As LockUntilCommittedMiddleware takes them
        $taken = static function (DeletePersonName $message): array {
            $more = array_diff(array_unique($message->moreLockKeys()), [$message->lockKey()]);
            sort($more);

            return [$message->lockKey(), ...$more];
        };
        $events = [CompetitionParticipantsLock::key($first), CompetitionParticipantsLock::key($second)];

        // The same order whoever's event it is, and every ranking before the events
        self::assertSame($events, $taken(new DeletePersonName($first, 'participant', 'player', [], [$second])));
        self::assertSame($events, $taken(new DeletePersonName($second, 'participant', 'player', [], [$first])));
        $both = new DeletePersonName($second, 'participant', 'player', [], [$first], [$ranking, $league]);
        self::assertSame([LeagueLock::key($league), LeagueLock::key($ranking), ...$events], $taken($both));

        // By the name alone, which may be in no event at all: two deletions of the same name take turns
        $name = static fn (array $events, array $leagues): DeletePersonName => DeletePersonName::ofName('hash', 'fingerprint', 'player', [], $events, $leagues);
        self::assertSame(['deleted-name:hash', LeagueLock::key($league), ...$events], $taken($name([$second, $first], [$league])));
        self::assertSame(['deleted-name:hash'], $taken($name([], [])));
        self::assertFalse($name([$first], [])->locks($second, null));

        // A place found since in an event or a ranking that is not locked is not written
        self::assertTrue($both->locks($first, $ranking));
        self::assertTrue($both->locks(null, null));
        self::assertFalse($both->locks('018d0060-0000-0000-0000-000000000003', null));
        self::assertFalse($both->locks($first, '018d0060-0000-0000-0000-000000000403'));
    }

    /**
     * "Copy these puzzles to other nights" from Monday to Tuesday while somebody copies from Tuesday to Monday
     */
    public function testCopiesCrossingEachOtherTakeTheEventsInOneOrder(): void
    {
        $monday = '018d0060-0000-0000-0000-000000000001';
        $tuesday = '018d0060-0000-0000-0000-000000000002';

        foreach ([[$monday, $tuesday], [$tuesday, $monday]] as [$from, $to]) {
            $message = new CopyRoundPuzzlesToNights('round', $from, 'seen', [new NightForPuzzles('other', $to, 'seen')], 'player');
            self::assertSame(CompetitionParticipantsLock::key($monday), $message->lockKey());
            self::assertEqualsCanonicalizing([CompetitionParticipantsLock::key($monday), CompetitionParticipantsLock::key($tuesday)], $message->moreLockKeys());
        }
    }

    /**
     * One lock order everywhere (LeagueLock): league → events. ImportLeagueRoster takes the league's key, then the
     * venues' participants locks; so no handler holding an event's participants lock may dispatch a league message
     * (event → league would wait crosswise with a parallel roster confirm). A step that writes both dispatches the
     * league message on its own, not nested.
     */
    public function testNoHandlerHoldingAnEventsLockDispatchesALeagueMessage(): void
    {
        $root = dirname(__DIR__, 3) . '/src/';
        $leagueMessages = [];
        $eventMessages = [];

        foreach (self::phpFiles($root . 'Message') as $file) {
            [$class, , $source] = self::read($file);

            if (str_contains($source, 'LeagueLock::key(')) {
                $leagueMessages[] = $class;
            } elseif (str_contains($source, 'CompetitionParticipantsLock::key(')) {
                $eventMessages[] = $class;
            }
        }

        self::assertContains(ImportLeagueRoster::class, $leagueMessages);
        self::assertContains(ApplyParticipantImport::class, $eventMessages);
        $problems = [];

        foreach (self::phpFiles($root . 'MessageHandler') as $file) {
            [$handlerClass, $namespace, $source] = self::read($file);

            if (!class_exists($handlerClass) || !method_exists($handlerClass, '__invoke')) {
                continue;
            }

            $type = (new ReflectionMethod($handlerClass, '__invoke'))->getParameters()[0]->getType();

            if (!$type instanceof ReflectionNamedType || !in_array($type->getName(), $eventMessages, true)) {
                continue;
            }

            foreach (self::references($namespace, $source, $leagueMessages) as $leagueMessage) {
                $problems[] = $handlerClass . ' dispatches ' . $leagueMessage;
            }
        }

        self::assertSame([], $problems, 'Dispatch the league message on its own (league → events is the one lock order)');
    }

    /**
     * The guard behind the test above (review 2, A-F2 / B-M1): a message whose handler touches an event's participants,
     * round entries or pairs/teams - or deletes or changes a round, which can take official results with it - must take
     * the event's participants lock (SerializedByLock with CompetitionParticipantsLock::key($this->competitionId)), or
     * be listed in NOT_LOCKED with the reason it does not need to.
     *
     * "Touches" is read from the handler's source: it names CompetitionParticipant, CompetitionParticipantRound,
     * CompetitionTeam or CompetitionRound (the entity or its repository), writes one of their tables in SQL, or uses a
     * service under src/Services that does (followed through the services that use such a service). A new handler of
     * that kind fails here until its message takes the lock or gets a reason - forgetting is not an option.
     */
    public function testEveryMessageTouchingAnEventsParticipantsTakesTheEventsLock(): void
    {
        $touching = self::messagesTouchingParticipants();

        // The detection itself works - these are known writers
        foreach ([ApplyParticipantImport::class, JoinCompetition::class, MarkParticipantPaid::class, LeaveCompetition::class, DeleteCompetitionRound::class, EditCompetitionRound::class] as $known) {
            self::assertArrayHasKey($known, $touching, $known . ' must be detected as touching the participants');
        }

        $problems = [];

        foreach ($touching as $messageClass => $handlerClass) {
            if (isset(self::NOT_LOCKED[$messageClass])) {
                continue;
            }

            $problem = self::lockProblem($messageClass);

            if ($problem !== null) {
                $problems[] = sprintf('%s (handled by %s): %s', $messageClass, $handlerClass, $problem);
            }
        }

        self::assertSame([], $problems, 'Take CompetitionParticipantsLock in these messages, or list them in NOT_LOCKED with a reason');

        // Every reason is about a message that still touches the participants - no stale entries
        foreach (array_keys(self::NOT_LOCKED) as $messageClass) {
            self::assertArrayHasKey($messageClass, $touching, $messageClass . ' is listed in NOT_LOCKED but no longer touches the participants - remove it');
            self::assertNotNull(self::lockProblem($messageClass), $messageClass . ' takes the lock - remove it from NOT_LOCKED');
        }
    }

    /**
     * Messages whose handler touches the participant model and that deliberately do not take the event's lock.
     */
    private const array NOT_LOCKED = [
        LookAtChangedRegistrationAnswers::class => 'an organiser looks at what people have changed: asks whether a round registers whole pairs or teams, writes only its own row of when they last looked',
        EditCompetitionSeries::class => 'a series is several events at once: one that becomes an online one takes every edition\'s CompetitionParticipantsLock in moreLockKeys() (testASeriesGoingOnlineLocksEveryEdition), an ordinary edit touches no event',
        \SpeedPuzzling\Web\Message\SendEventReminders::class => 'reminders of rounds and events (docs/features/event-reminders.md): only reads the participant and the round, writes notifications',
        \SpeedPuzzling\Web\Message\TellEventChanges::class => 'what changed at an event since its people were told (docs/features/event-changed.md): only reads the participant and the round, writes event_as_told and notifications; one at a time by its own lock',
        \SpeedPuzzling\Web\Message\LookAtRoundCard::class => 'the lock screen card of a round (mobile-apps/lock-screen.md "A round"): only reads the round and its participants, writes its own round_card row under a key of the round and queues the phones - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Events\NotificationCreated::class => 'a phone note for a line in the bell (mobile-apps/push-notifications.md): reads the participant only to see that the spot of the waitlist is still theirs, writes only sent_push - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\RequestGuestRegistration::class => 'a registration without an account (competitions-management/registration.md): writes only its own guest_registration row and mails the link, under a key of the event and the address - the participant and the place are made by ConfirmGuestRegistration, under the lock; a stranger\'s form must not queue behind the organiser',
        RecordAdvanceRunEvents::class => 'a phone recording in advance (venue-parts.md 7): reads the participant to check the run is theirs, writes only online_advance_event and its own online_entry_media under the run\'s key - never a participant, entry, team or official result; a decided run refuses it, and the decision holds the event\'s key and the run\'s',
        RegisterAdvanceMedia::class => 'a picture of a solve recorded in advance (venue-parts.md 7): reads the participant to check the run is theirs, writes one online_entry_media under the run\'s key - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\AddOfficialTimeToProfile::class => 'an official time to the player\'s profile (official-results.md "Several at once"): only reads the published entry and its participant and dispatches the add message of the player\'s own results, under a key of the player and the puzzle - never writes a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\AddOnlineResultToProfile::class => 'the online result to the profile (venue-parts.md §1): handled outside a transaction, reads the entry and its participants and dispatches the add/hidden-save/edit/delete messages of the player\'s own results plus RecordOnlineProfileResult - never writes a participant, entry, team or official result',
        AnnounceRankingChange::class => 'a ranking over time (leagues/ranking.md): after the commit, only tells the league\'s open pages and forgets its cached answers - reads no participant row, writes nothing',
        EditRanking::class => 'a ranking over time: counts its rounds again under LeagueLock - reads entries and participants of published rounds, writes only league_ranking_* rows, never a participant, entry or result',
        RecalculateRanking::class => 'a ranking over time: reads entries and participants of published rounds under LeagueLock and writes only league_ranking_* rows - never a participant, entry or result',
        RecalculateRankingRound::class => 'a ranking over time: one round\'s lines - reads its entries and participants under LeagueLock, writes only league_ranking_* rows',
        BanFromLiveVideo::class => 'live video (venue.md 2.6): reads a participant only to check it belongs to the event, writes one live_video_ban row and takes the person off the lounge tables through LeaveOnlineTable (F3, the lounge\'s LoungeLock) - never a participant, entry, team or official result',
        RecordLiveVideoMember::class => 'live video (venue.md 2.3): reads a participant only to link their number of the day to them, writes one live_video_member row - never a participant, entry, team or official result',
        SignalAdvanceRunMoved::class => 'a solve recorded in advance began or ended (venue-parts.md 7): reads in which events the people of the run are and forgets their shared answer, tells the pages only where a lounge shows their camera - nothing is written',
        SignalOnlinePeopleChanged::class => 'online people (venue-parts.md 0): reads the rounds around now a player is in and tells their pages to read the names again - nothing is written',
        RetryLiveVideoRemoval::class => 'live video: RemoveFromLiveVideo once more for one person it failed for - never a participant, entry, team or official result',
        RemoveFromLiveVideo::class => 'live video: deletes the stored video participants (live_video_member) of some people at the video provider - never a participant, entry, team or official result',
        PruneLiveVideoPeople::class => 'live video (venue.md 2.8): deletes people of ended events at the video provider and forgets their rooms (live_video_room, live_video_member) - never a participant, entry, team or official result',
        DeleteLiveVideoPeopleOfDeletedEvent::class => 'live video (venue.md 2.8): only calls the video provider with the meeting ids it was given, the event is already gone - nothing is written here',
        SyncLiveVideoRoles::class => 'live video: creates or updates the provider\'s roles (presets) of the video app - no event is touched',
        SendOnlineHostMessage::class => 'a host\'s message to everybody in a round (venue-parts.md 2): reads the round only to check it has online timing, writes one online_message row under the round\'s own message lock (its seq) - never a participant, entry, team or result',
        \SpeedPuzzling\Web\Message\SetOnlineStage::class => 'a host\'s click on the stage (venue-parts.md §3): reads the event\'s rounds only to find the day and whether they started, writes online_stage under the event\'s StageLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\ChangeBroadcastShow::class => 'the Broadcast director\'s overlay or "Hide from the broadcast" (venue-parts.md §3 "As built: B"): reads the event\'s rounds only to find the day, writes the broadcast\'s online_stage row under the event\'s StageLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\AddOnlineSlides::class => 'new slides (venue-parts.md §3): converts and stores the pictures outside any lock and transaction, then RecordOnlineSlides writes online_slide under StageLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\PruneOnlineSlides::class => 'the daily retention of the stage (venue-parts.md §3): reads the rounds\' ends to find events over for good, deletes online_stage / online_slide rows and their files - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\AskToStage::class => 'a host asks somebody to the stage (venue-parts.md §3 "People on the stage"): reads the participant and the round only to check they may stand there, writes studio_invite / online_stage under the event\'s StageLock and the day\'s LoungeLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\AnswerStageInvite::class => 'the guest\'s Join / Not now / Leave the stage (venue-parts.md §3): writes studio_invite / online_stage and, nested, live_video_voice under the event\'s StageLock and the day\'s LoungeLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\EndStageGuest::class => 'a host\'s "Thank you" to a guest on the stage (venue-parts.md §3): writes studio_invite / online_stage and, nested, live_video_voice under the event\'s StageLock and the day\'s LoungeLock - never a participant, entry, team or official result',
        AllowLiveVideoVoice::class => 'a voice in a live video room (venue-parts.md §4 "Lounge"): reads the participant only to keep their presence, writes live_video_voice / online_raised_hand / the log under the lounge\'s own LoungeLock - never a participant, entry, team or official result',
        StopLiveVideoVoice::class => 'a voice taken off (venue-parts.md §4): reads the participant only to find their voice, deletes live_video_voice under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        DropVoicesOfBeforeTheRound::class => 'the lounge microphones a round\'s start had switched off (venue-parts.md §4): reads the event\'s rounds and people only to find them, deletes live_video_voice rows nobody else writes - never a participant, entry, team or official result; without a lock, so a clock never waits for the lounge',
        AskToSpeak::class => 'the lounge\'s "Microphone" / "Raise hand" (venue-parts.md §4): reads the participant and the round only to check they may be in, writes live_video_voice / online_raised_hand under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        LowerRaisedHand::class => 'a host lowers a hand in the lounge: reads the participant only to log it, deletes one online_raised_hand under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\ChangeLoungeOpens::class => 'when the event\'s lounge opens (venue-parts.md §4 "As built: when it opens"): reads the people only to find whom it does not let in any more, writes competition.online_lounge_opens and deletes their live_video_voice under the event\'s StageLock - never a participant, entry, team or official result; without the lounge\'s own lock, as DropVoicesOfBeforeTheRound',
        ChangeOnlineLounge::class => 'a host\'s switch of the lounge (chat pace, Hands only, mute everyone, close): reads the event\'s rounds only to find the day, writes online_lounge / live_video_voice / the log under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        SendLoungeMessage::class => 'a line in the lounge chat: reads the participant and the round only to check they may write, writes one online_message under the lounge\'s LoungeLock (its scope_seq) - never a participant, entry, team or official result',
        ShowLoungeCamera::class => 'the lounge\'s "Camera" (venue-parts.md §4 "As built: F2"): reads the participant and the round only to check they may be in, writes one online_lounge_camera under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        StopLoungeCamera::class => 'a host stops a camera in the lounge (F2): reads the participant only to find their camera, writes online_lounge_camera and the log under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        AllowLoungeCamera::class => 'a host allows a stopped camera again (F2): reads the participant only to log it, deletes one online_lounge_camera under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        OpenOnlineTable::class => '"Open a table" in the lounge (F3, venue-parts.md §4 "Tables"): reads the participant and the round only to check they may be in, writes online_table / online_table_seat under the lounge\'s LoungeLock (the caps of 25 tables and 8 seats) - never a participant, entry, team or official result',
        JoinOnlineTable::class => 'sitting down or knocking at a lounge table (F3): reads the participant and the round only to check they may be in, writes online_table_seat under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        AnswerTableKnock::class => '"Let in" / "Not now" at a lounge table (F3): reads the participant and the round only to check they may be in, writes one online_table_seat under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        LeaveOnlineTable::class => 'leaving a lounge table (F3): deletes the person\'s online_table_seat rows under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        VisitOnlineTable::class => 'a host visits or leaves a lounge table (F3): writes online_table_seat and the log under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        CallTablesBack::class => 'a host\'s "Call tables back" (F3): writes online_table.called_back_at and the log under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\CloseOnlineTable::class => 'a host\'s Close of one lounge table (F3): writes online_table.closed_at and the log under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\RemoveFromLoungeTables::class => 'table video rooms (F3, outside a transaction): dispatches RemoveFromLiveVideo per table room and ForgetLiveVideoRoom for a closed table\'s room - reads online_table only, never a participant, entry, team or official result',
        TidyOnlineTables::class => 'the tidy of a lounge\'s tables (F3): closes tables and deletes seats the read rule no longer counts, under the lounge\'s LoungeLock - never a participant, entry, team or official result',
        TakePersonOutOfVenue::class => 'a host takes a person out of the lounge: reads the person\'s participant rows to find them in every room, deletes their voices and hands and may write a live_video_ban, under the lounge\'s LoungeLock - never a participant, entry, team or official result (their round is never touched)',
        DeleteOnlineMessage::class => 'deletes one lounge chat line (soft, online_message.deleted_at): reads the writer\'s participant only to check it is their own - never a participant, entry, team or official result; deleting twice changes nothing',
        ReportOnlineMessage::class => 'a report of a lounge chat line: reads the reporter\'s participant only to check it is somebody else\'s line, writes one online_message_report (unique per message and reporter) - never a participant, entry, team or official result',
        AnswerOnlineMessageReport::class => 'a host\'s answer to a report (delete / keep / remove): reads the writer\'s participant only to return it, writes online_message_report / online_message - the removal itself is TakePersonOutOfVenue under the lounge\'s lock; never a participant, entry, team or official result',
        SendOnlineReply::class => 'a host\'s reply to one participant\'s message (venue-parts.md §2): reads the participant only to address it, writes one online_message under the round\'s own message lock (its seq) - never a participant, entry, team or official result',
        SendOnlineJoinLinkEmail::class => 'the join link e-mail (join-link.md D7): after the commit, only reads the participant, the round and the link to mail them - never writes a participant, entry or result',
        RecordResultInFeed::class => 'Home feed: reads a result (and its round) and writes one feed_event row - never a participant, entry or official result (docs/features/home-feed/phase-2-feed.md)',
        RefreshResultInFeed::class => 'Home feed: reads an edited result and updates its feed_event row - never a participant, entry or official result',
        BackfillFeedEvents::class => 'Home feed backfill: reads a day of results, listings and published rounds and inserts feed_event rows - never a participant, entry or official result',
        PuzzleListedForSale::class => 'Home feed: reads a listing and writes one feed_event row - no event is touched',
        DeletePersonName::class => 'a name found in a ranking takes the league\'s key first (the one lock order), and the locks of the person\'s event and of every other event it was found in with it (testDeletingANameLocksEveryEventItIsFoundIn)',
        ImportLeagueRoster::class => 'a league roster writes several venue events at once: it takes every venue\'s CompetitionParticipantsLock in moreLockKeys() besides the league\'s key (testALeagueRosterAlsoLocksEveryVenue), the handler refuses a plan touching a venue it holds no lock of, and each venue is written by ApplyParticipantImport',
        AddCompetitionRound::class => 'creates an empty round - nobody is entered, nothing official exists yet',
        SetUpOnlineTimingForRounds::class => 'online timing for the rounds of several dates of a series at once: gives personal links, so it takes every one of those events\' CompetitionParticipantsLock - the first in lockKey(), the rest in moreLockKeys(), in one order (SetUpOnlineTimingForRoundsHandlerTest)',
        UpdateOnlineRoundSettings::class => 'the settings of a round\'s online timing - reads the round only for its clock, writes online_round only (OnlineRoundSetUp::changeSettings()) and queues the delayed messages of its end, which take the lock themselves - never a participant, entry, team or official result',
        SetUpLeagueWizardPuzzles::class => 'the league wizard sets the puzzles of a league\'s nights in several events at once: it takes every one of those events\' CompetitionParticipantsLock in moreLockKeys() besides the league\'s key, row-locks the rounds up front (SecretPuzzleHides) and changes each night only through SetCompetitionRoundPuzzles / EditCompetitionRound',
        ApplyEventResultsTab::class => 'an organizer\'s results sheet tab: creates the event and its round, keeps the round\'s limit and start as the sheet says, writes solving times - never a participant, entry or official result; serialized per tab (docs/features/event-results-import)',
        ClaimEventResultSlot::class => 'only reads the round of an imported event result (one spot per person per round) - never a participant, entry, team or official result; serialized per result with its release and removal (docs/features/event-results-import/README.md "Claiming a spot")',
        SaveHiddenResult::class => 'a player\'s own hidden result (docs/features/hidden-results.md): reads a round (HiddenReleaseMoment) only for its start, to hide the result until then - never an entry, a participant or an official result; the release links the time through AddPuzzleSolvingTime',
        ChangeHiddenResultRelease::class => 'a new moment for a player\'s own hidden result: reads a round (HiddenReleaseMoment) only for its start - never an entry, a participant or an official result',
        EditHiddenResult::class => 'new values for a player\'s own hidden result (docs/features/hidden-results.md §17): reads the round of its event link only to check the values as the save would (ApiHiddenResultCheck, UnfinishedResultRound) - never writes a round, an entry, a participant or an official result; serialized per row with its save and release',
        AddPuzzleSolvingTime::class => 'a player\'s own time - reads the round to link the time, never writes entries or official results',
        AddUnfinishedPuzzleSolvingTime::class => 'a player\'s own unfinished result - reads the round for its limit and to link it, never writes entries or official results',
        AddPuzzleToCompetitionRound::class => 'adds a puzzle to a round - entries and results are not touched',
        AddTableRow::class => 'the table layout (rows and spots), not round entries',
        GenerateTableLayout::class => 'the table layout (rows and spots), not round entries',
        BackfillCompetitionRoundSlugs::class => 'console backfill of round slugs - no entry, no result',
        BackfillRoundTimezones::class => 'console backfill of round time zones - no entry, no result',
        CancelRoundStart::class => 'the round\'s stopwatch only - calls a countdown off',
        ChangeCompetitionDisplayFollow::class => 'a competition display\'s round to follow - only reads the event\'s rounds to check the chosen ones are its own; entries and results are not touched',
        SetRoundSpotlight::class => 'the displays\' spotlight of a round (competition toolkit v2 L2) - reads the round and its entries to check the spotlit one is among them, writes only competition_round_spotlight under the event\'s displays lock; a judge\'s save must never wait for a stream operator',
        ChangeRoundTableNumbersUsage::class => 'a display switch of the round - the table numbers stay on the entries as they are',
        CreateOrganizationFromSeries::class => 'turns a series into an organization: writes the organization, follows and redirect rows for the old addresses of every edition and round (EventUrlRedirects reads their slugs) - several events in one message, and no spot, entry or result changes',
        DuplicateCompetition::class => 'creates a new draft event with empty rounds - only reads the source\'s round settings (online timing\'s too), never its entries or results, and nobody can be entered in the copy before it exists',
        DeleteCompetitionSeries::class => 'deletes whole editions with everything they hold - several events in one message (one lock key per message), and nothing of theirs is meant to stay',
        DeletePlayer::class => 'account deletion only clears the player link on the rows of every event the player was in - an unbounded set of events; no spot, entry or result changes',
        OfficialRoundResultsPublished::class => 'the notification after a publish - reads only; for an unboxed round the site-wide picture hide of its secret puzzles is re-synced (SecretPuzzleHides takes its own row locks) - entries and results are not touched',
        RecordOnlineEntryEvents::class => 'a participant\'s phone\'s events on their own online entry (online_entry*) - reads the round entry, never writes entries, teams or official results',
        CreateOnlinePairingCode::class => 'a pairing code row for the participant\'s personal link (online_pairing_code, venue.md §4) - reads the participant, never writes participants, entries, teams or official results',
        RegisterOnlineMedia::class => 'an evidence row on the participant\'s own online entry (online_entry*) - reads the round entry, never writes entries, teams or official results',
        CheckOnlineRoundFinishPhotos::class => 'sends a round\'s finish photos to the completeness check (Phase 3) - reads the round, writes nothing but queued messages; the checks write online_media_check only',
        ScheduleRoundStart::class => 'the round\'s stopwatch only - a start ahead (the countdown)',
        StartRoundStopwatch::class => 'the round\'s stopwatch only',
        StartSandboxDemoRoundStopwatch::class => 'the round\'s stopwatch only - a sandbox demo round started at its stored start',
        StopRoundStopwatch::class => 'the round\'s stopwatch only',
        SetCompetitionRoundPuzzles::class => 'the round\'s puzzles - entries and results are not touched',
        // Players' own times and the round they belong to (round-results.md) - puzzle_solving_time only
        CompetitionRoundsChanged::class => 're-links players\' own times to rounds (puzzle_solving_time) - never entries or official results',
        PuzzleMergeApproved::class => 're-links players\' own times to rounds (puzzle_solving_time) - never entries or official results',
        PuzzleMergeReverted::class => 're-links players\' own times to rounds (puzzle_solving_time) - never entries or official results',
        ReconcileRoundResults::class => 'console reconcile of players\' own times and their rounds (puzzle_solving_time) - never entries or official results',
        SeriesEditionsChanged::class => 're-matches players\' series picks to editions and their rounds (puzzle_solving_time) - never entries or official results',
        ChangeWhoSolvedResults::class => 'who solved many of a player\'s own times: dispatches their EditPuzzleSolvingTime one by one, never for a time of an event - never writes entries or official results',
        EditPuzzleSolvingTime::class => 'a player\'s own time - reads the rounds to link it, never writes entries or official results',
        ChooseSolvingTimeRound::class => 'a player\'s own time placed in a round they pick - reads the rounds to check it is a candidate, never writes entries or official results',
        LinkSolvingTimesToEvent::class => 'players\' own times linked to an event ("Link my results") - reads the rounds to link them, never writes entries or official results',
        ApplyWaitingEventLinks::class => 'cron: players\' own times whose event was approved get their waiting link - reads the rounds to link them, never writes entries or official results',
        AddCompetition::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        AddCompetitionSeries::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        ApproveCompetition::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        ApproveCompetitionSeries::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        ApproveOrganization::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        AssignEventToOrganization::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        PublishCompetition::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        PublishCompetitionSeries::class => 'creates, approves or publishes an event: WaitingEventLinksApplier links the players\' own times waiting for it (puzzle_solving_time, their rounds read) - never entries, teams or official results',
        EditUnfinishedPuzzleSolvingTime::class => 'a player\'s own unfinished result - reads the rounds for the limit and to link it, never writes entries or official results',
        KeepDuplicateCopy::class => 'a player\'s own times (duplicate results) - reads the rounds to link them, never writes entries or official results',
        AnswerGuestLink::class => 'a guest becomes a player in pairs/teams: removes the player\'s own copies of solves both saved - never one of an event (GuestClaimDoubles leaves those), never an entry or an official result; moves album entries and event hides like a duplicate',
        UndoAutoRemoval::class => 'a player\'s own time restored (duplicate results) - reads the rounds to link it, never writes entries or official results',
        RemovePuzzleFromCompetitionRound::class => 'removes a puzzle from a round - entries and results are not touched',
        ApprovePuzzleMergeRequest::class => 'merges puzzles - moves round puzzles and players\' own times between puzzles of any event (no single event to lock); never entries, teams or official results',
        RevertPuzzleMergeRequest::class => 'undoes a merge - moves the round puzzles and times it moved back to the restored puzzle (no single event to lock); never entries, teams or official results',
        BackfillRoundPuzzleReveals::class => 'console backfill of round puzzles\' reveal - SecretPuzzleHides takes its own row locks; no entry, no result',
        ChangeRoundPuzzleReveal::class => 'a round puzzle\' reveal - SecretPuzzleHides takes its own row locks; entries and results are not touched',
        KeepRoundPuzzleHiddenEverywhere::class => 'a round puzzle\' site-wide hide - SecretPuzzleHides takes its own row locks; entries and results are not touched',
        AddPuzzle::class => 'a new puzzle, or the corrected resend of one; it asks SecretPuzzleHides only whether a round holds the puzzle (docs/features/hidden-results.md §18) - no event, entry or result',
        DeleteHiddenResult::class => 'a player\'s own waiting hidden result; it asks SecretPuzzleHides only whether a round holds its new puzzle before keeping that secret to its date (hidden-results.md §18) - no event, entry or result',
        KeepPuzzleOfHiddenResultSecret::class => 'a new puzzle kept secret by its hidden result (hidden-results.md §18) - asks SecretPuzzleHides only whether a round holds it; no event, entry or result',
        RevealPuzzleOfHiddenResult::class => 'a new puzzle revealed with its hidden result (hidden-results.md §18) - SecretPuzzleHides re-syncs a round\'s dates with its own row locks; no entry, no result',
        RevealRoundPuzzleNow::class => 'a round puzzle\' reveal - SecretPuzzleHides takes its own row locks; entries and results are not touched',
        RevealPuzzlesTheStopwatchMissed::class => 'the round puzzles\' reveal after a publish - SecretPuzzleHides takes its own row locks (the round, its secret puzzles); entries and results are not touched',
        EraseParticipantEmails::class => 'the daily erasure of the organisers\' participant addresses (participant-linking.md D15) - many ended events in one bulk statement (one lock key per message), only `email`, a column no spot, entry or result depends on',
        SendAnswerReminder::class => 'one e-mail about missing answers, async (registration.md "Asking by e-mail"): it reads the person again and sends, and writes nothing but the hash of a guest\'s own link; that they were asked was recorded under the lock by AskForMissingAnswers',
        SendParticipantClaimInvitation::class => 'one claim invitation e-mail, async (participant-linking.md §5.5): reads the participant again and sends - writes nothing (NameTagQrCode only builds the claim link); the invitation was recorded under the lock by SendParticipantClaimInvitations, and the event\'s lock held across the mail call would hold up every participant write',
        // Leagues (docs/features/leagues/README.md "Write model"): the league side only, under LeagueLock
        PlanLeaguePuzzles::class => 'a league\'s puzzle plan: reads the nights and their results, writes only league_planned_puzzle under the league\'s lock - never an entry, team or result (docs/features/leagues/puzzle-plan.md)',
        SetLeaguePlannedPuzzles::class => 'places of a league\'s puzzle plan picked by hand: reads the nights and their results, writes only league_planned_puzzle under the league\'s lock - never an entry, team or result',
        CopyRoundPuzzlesToNights::class => 'one night\'s puzzles copied to other nights of its league, in several events at once: it takes every one of those events\' CompetitionParticipantsLock, the first in lockKey(), the rest in moreLockKeys() (testCopiesCrossingEachOtherTakeTheEventsInOneOrder), row-locks the rounds up front (SecretPuzzleHides) and changes each night only through SetCompetitionRoundPuzzles / EditCompetitionRound / ArrangeRoundPuzzles',
        AddLeaguePlanPuzzlesToNights::class => 'the puzzle plan adds its puzzles to a league\'s nights in several events at once: it takes every one of those events\' CompetitionParticipantsLock in moreLockKeys() besides the league\'s key, row-locks the rounds up front (SecretPuzzleHides) and changes each night only through SetCompetitionRoundPuzzles / EditCompetitionRound / ArrangeRoundPuzzles',
        SetLeagueDivisions::class => 'a league\'s divisions: reads the nights to see whose events they are, writes only the league\'s own tables under the league\'s lock - never an entry, team or result',
        SetLeagueWeeks::class => 'a league\'s weeks: reads rounds to check them (category, home, rights) and writes only league_week / league_week_round under the league\'s lock - never an entry, team or result',
        AddRoundsToLeague::class => 'adds rounds to a league\'s weeks: reads rounds to check and date them, writes only league_week / league_week_round under the league\'s lock - never an entry, team or result',
        LinkLeagueParticipant::class => 'links a participant to a league team: reads the participant, writes only league_entrant_link under the league\'s lock - never a participant, entry or result',
        UnlinkLeagueParticipant::class => '"not this team": reads the participant, writes only league_entrant_link under the league\'s lock - never a participant, entry or result',
        LinkLeagueEntry::class => 'an override for one entry of a league round: reads the entry to reference it, writes only league_entry_link under the league\'s lock - never a participant, entry or result',
        AddLeagueEntrantsFromEntries::class => '"add as a new team": reads entries and their people to reference them, writes only league_entrant / league_entrant_link / league_entry_link under the league\'s lock - never a participant, entry or result',
        UpdateWjpcPlayerId::class => 'writes only remote_id, a column nothing else writes; its handler waits for worldjigsawpuzzle.org, and the event\'s lock held across that call would hold up every registration',
        \SpeedPuzzling\Web\Message\SpectatorsSwitched::class => '"Allow spectators" changed (venue-parts.md §3 "As built: S"): reads the event\'s online rounds to tell their phones, signals the stage and, when off, empties the public stage meeting through RemoveFromLiveVideo - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\TidyStageMeeting::class => 'the planned tidy of the public stage meeting (StageMeetingRemoval): reads the round to know its day, deletes who no longer stands there through RemoveFromLiveVideo - never a participant, entry, team or official result',
        \SpeedPuzzling\Web\Message\AddBroadcastSeat::class => 'a commentator seat added on the Broadcast (venue-parts.md §3 "As built: B" B3): reads the event\'s hosts in its video rooms and the day\'s seats, writes one online_broadcast_seat row under the event\'s StageLock - never a participant, entry, team or official result',
    ];

    private const string PARTICIPANT_MODEL = '/\\b(CompetitionParticipant|CompetitionParticipantRound|CompetitionTeam|CompetitionRound)(Repository)?\\b'
        . '|\\b(DELETE\\s+FROM|UPDATE|INSERT\\s+INTO)\\s+competition_(participant|participant_round|team|round)\\b/i';

    /**
     * Whether the message takes the event's participants lock - null when it does, the reason otherwise.
     *
     * @param class-string $messageClass
     */
    private static function lockProblem(string $messageClass): null|string
    {
        $class = new ReflectionClass($messageClass);

        if ($class->implementsInterface(SerializedByLock::class) === false) {
            return 'does not implement SerializedByLock';
        }

        // The event is a part of who acts (registration.md "One person registers the whole pair or team")
        $hasActor = $class->hasProperty('actor') && (string) $class->getProperty('actor')->getType() === WholeTeamActor::class;

        if ($hasActor === false && $class->hasProperty('competitionId') === false) {
            return 'has no competitionId to lock the event by';
        }

        // Only competitionId is set - lockKey() must not need anything else
        $message = $class->newInstanceWithoutConstructor();
        $competitionId = Uuid::uuid7()->toString();
        Closure::bind(static function (object $message) use ($competitionId, $hasActor): void {
            if ($hasActor) {
                /** @phpstan-ignore property.notFound */
                $message->actor = new WholeTeamActor($competitionId, Uuid::uuid7()->toString(), null);

                return;
            }

            /** @phpstan-ignore property.notFound */
            $message->competitionId = $competitionId;
        }, null, $messageClass)($message);

        assert($message instanceof SerializedByLock);

        try {
            $key = $message->lockKey();
        } catch (Error) {
            // The key needs more than the event (e.g. the lounge's LoungeLock::key($this->scope))
            return 'locks under a key built from more than $this->competitionId';
        }

        if ($key !== CompetitionParticipantsLock::key($competitionId)) {
            return 'locks under another key than CompetitionParticipantsLock::key($this->competitionId)';
        }

        return null;
    }

    /**
     * @return array<class-string, class-string> message class => handler class
     */
    private static function messagesTouchingParticipants(): array
    {
        $root = dirname(__DIR__, 3) . '/src/';
        $writerServices = self::writerServices($root . 'Services');
        $touching = [];

        foreach (self::phpFiles($root . 'MessageHandler') as $file) {
            [$handlerClass, $namespace, $source] = self::read($file);

            if (!class_exists($handlerClass) || !method_exists($handlerClass, '__invoke')) {
                continue;
            }

            $type = (new ReflectionMethod($handlerClass, '__invoke'))->getParameters()[0]->getType();

            if (!$type instanceof ReflectionNamedType || !class_exists($type->getName())) {
                continue;
            }

            if (preg_match(self::PARTICIPANT_MODEL, $source) === 1 || self::references($namespace, $source, $writerServices) !== []) {
                /** @var class-string $messageClass */
                $messageClass = $type->getName();
                $touching[$messageClass] = $handlerClass;
            }
        }

        ksort($touching);

        return $touching;
    }

    /**
     * Services that write the participant model, and the services using them.
     *
     * @return list<string>
     */
    private static function writerServices(string $directory): array
    {
        $services = [];

        foreach (self::phpFiles($directory) as $file) {
            [$class, $namespace, $source] = self::read($file);
            $services[$class] = [$namespace, $source];
        }

        $writers = array_keys(array_filter(
            $services,
            static fn (array $service): bool => preg_match(self::PARTICIPANT_MODEL, $service[1]) === 1,
        ));

        do {
            $added = false;

            foreach ($services as $class => [$namespace, $source]) {
                if (!in_array($class, $writers, true) && self::references($namespace, $source, $writers) !== []) {
                    $writers[] = $class;
                    $added = true;
                }
            }
        } while ($added);

        return $writers;
    }

    /**
     * @param list<string> $classes
     * @return list<string> those of $classes the source uses (imported, or by its short name in the same namespace)
     */
    private static function references(string $namespace, string $source, array $classes): array
    {
        preg_match_all('/^use ([^;]+);/m', $source, $matches);
        $imports = $matches[1];

        return array_values(array_filter($classes, static function (string $class) use ($namespace, $source, $imports): bool {
            $separator = strrpos($class, '\\');
            assert($separator !== false);

            return in_array($class, $imports, true)
                || (substr($class, 0, $separator) === $namespace && preg_match('/\\b' . preg_quote(substr($class, $separator + 1), '/') . '\\b/', $source) === 1);
        }));
    }

    /**
     * @return array{string, string, string} class, namespace, source
     */
    private static function read(string $file): array
    {
        $source = (string) file_get_contents($file);
        preg_match('/^namespace ([^;]+);/m', $source, $namespace);
        assert(isset($namespace[1]));

        return [$namespace[1] . '\\' . basename($file, '.php'), $namespace[1], $source];
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $directory): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            assert($file instanceof SplFileInfo);

            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
