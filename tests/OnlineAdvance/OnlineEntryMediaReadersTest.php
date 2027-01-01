<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use PHPUnit\Framework\TestCase;

/**
 * Every place of `src/` that reads an online entry, its pictures or its time-lapse videos has decided about a solve
 * recorded in advance (docs/features/online-competitions/venue-parts.md §7): its rows hang on the same `online_entry` as
 * the live round's, and nobody but the hosts' own page may learn of them before the round is over.
 *
 * Whoever reads them is counted per method / constant: one filtered statement says nothing about its neighbour. Every other
 * file that only names them is listed as a whole (testEveryFileThatNamesAnEntryIsListed). Its events need no
 * filter - they have a table of their own (`online_advance_event`), whose readers are pinned below, as are the readers of
 * the runs themselves.
 */
final class OnlineEntryMediaReadersTest extends TestCase
{
    // Leaves the pictures of an advance run out, asks for one run's only, or asks whether its result is official
    private const string FILTERS = '/advance_run_id|advanceRun\b|LiveOnlineEntry::|NOT_HELD/';

    private const string ADVANCE = 'Reads the runs themselves.';
    private const string LIVE_FACTS = 'Reads what the live round wrote only (its events, ready, the review of it) - an advance run writes none of it, so an entry that has nothing else looks like one whose phone never came.';

    private const string HOSTS = 'The hosts\' own pages (ONLINE_ROUNDS_MANAGE).';
    private const string HOSTS_LINE = '"N results come in after the end" for the hosts - a number, no name, no time.';
    private const string PERSON = 'The person\'s own page, by their personal link or their own waiting address.';
    private const string WRITE = 'Writes; what it shows somebody goes through the official result.';
    private const string OWN = 'The part\'s own reads, asked by the classes of this list.';
    private const string OFFICIAL = 'Leaves a run out until its result is official.';

    private const array MEDIA = [
        'MessageHandler/ForgetOnlineMediaHandler.php::__invoke' => 'Deletes the rows of pictures already deleted from the store, by their ids - shows nothing.',
        'MessageHandler/ForgetOnlineTimelapseVideosHandler.php::__invoke' => 'Asks only whether the table exists; the deletion itself decides ($keepAdvance, deleteRows()).',
        'MessageHandler/MarkAbandonedOnlineMediaHandler.php::__invoke' => 'A phone names the pictures it gave up on, by their ids and its own entry - an upload of either kind that never came.',
        'Query/GetOnlineLiveParticipants.php::latestPhotos' => 'The rows behind the ids its own statement chose, which leaves advance pictures out.',
        'Query/GetOnlineMediaObjectKeys.php::existing' => 'Which of these rows still exist, for the sweep of objects nobody knows - a key of an advance run is as known as any.',
        'Query/GetOnlineTimelapseRun.php::chunks' => 'The pictures of ONE run, by its start: the composer makes the video of a live and of an advance run alike, and the two never start at the same moment (an advance run starts only while the round waits).',
        'Query/GetOnlineTimelapseRun.php::facts' => 'One run by its start, as chunks().',
        'Repository/OnlineEntryMediaRepository.php::get' => 'One picture by its id; the live handlers then ask whose it is (RecordOnlineEntryEventsHandler, RecordAdvanceRunEventsHandler: each its own run only).',
        'Repository/OnlineEntryRepository.php::hasRecorded' => 'Any picture counts, live or in advance: whoever has one is not taken out of their pair by a host (VenueTeamPlanner::leaves()).',
        'Repository/OnlineTimelapseVideoRepository.php::findForUpdate' => 'One video by its id, for the worker that makes it.',
        'Repository/OnlineTimelapseVideoRepository.php::get' => 'One video by its id, for its owner\'s switch; whoever watches goes through GetOnlineTimelapseVideos.',
        'Repository/OnlineTimelapseVideoRepository.php::ofRun' => 'One run by its start: the host\'s check and the person\'s own page.',
        'Repository/OnlineTimelapseVideoRepository.php::ofRunForUpdate' => 'One run by its start, for the worker that makes it.',
        'Repository/OnlineTimelapseVideoRepository.php::stuck' => 'Videos a dead worker left half made, of either kind - the daily prune.',
    ];

    private const array ENTRIES = [
        'Query/GetOnlineAdvanceRounds.php::concerning' => self::ADVANCE,
        'Query/GetOnlineAdvanceRounds.php::hasRuns' => self::ADVANCE,
        'Query/GetOnlineAdvanceRounds.php::entriesWith' => self::ADVANCE,
        'Query/GetOnlineAdvanceRounds.php::startedEntries' => self::ADVANCE,
        'Repository/OnlineAdvanceRunRepository.php::ofParticipants' => self::ADVANCE,
        'Repository/OnlineAdvanceRunRepository.php::ofRound' => self::ADVANCE,
        'Query/OnlineAdvanceSolvers.php::sql' => self::ADVANCE,
        'Query/GetVenueSolvedAhead.php::ofRounds' => self::ADVANCE,
        'Query/GetOnlineCameraDevices.php::ofPeople' => 'Which device of theirs holds the live round\'s camera - a lounge camera of another one is hidden for it, nothing is told.',
        'Query/OnlineCallsAnswers.php::sql' => self::LIVE_FACTS . ' What the live round\'s phone answered to being seen while puzzling (its events) - it only takes somebody off or leaves them where a camera is on anyway; who solves in advance stays off by LoungeAccess::cameraStaysOffFor().',
        'Query/GetBroadcastWallConsents.php::ofRound' => self::LIVE_FACTS . ' Whose consent to the broadcast the live round\'s phone sent (its events): the program shows only a camera that is on in the hall anyway.',
        'Query/GetFinishersMissingFromRounds.php::ofRounds' => self::LIVE_FACTS . ' A count for the hosts\' Online timing page; an advance run counts once it is an official result.',
        'Query/GetOnlineBoardRows.php::entries' => self::LIVE_FACTS,
        'Query/GetKeptGoingSolvedSeconds.php::forRound' => self::LIVE_FACTS . ' The stops of entries already marked as kept going in the live round\'s extra time, on its published results; a solve in advance keeps the hard limit.',
        'Query/GetOnlineHostMessages.php::toHosts' => self::LIVE_FACTS,
        'Query/GetOnlineMomentVerdicts.php::gapsOfRound' => self::LIVE_FACTS,
        'Query/GetOnlineReviewData.php::events' => self::LIVE_FACTS,
        'Query/GetOnlineRoundsWaiting.php::ofCompetition' => self::LIVE_FACTS,
        'Query/OnlineAutomaticResult.php::sql' => self::LIVE_FACTS . ' An advance run is never confirmed automatically.',
        'Services/UnofficialResults/UnofficialResultRules.php::anyTookPart' => self::LIVE_FACTS . ' An accepted advance run is an official result by then.',
        'Query/GetParticipantOnlineMedia.php::objectKeyPrefixes' => 'Where a participant\'s pictures lie in the store, to delete them all.',
        'Services/CompetitionSelfJoin.php::hasOnlineEntry' => 'Whether a row may be given up: one with a recording may not.',
        'Services/CompetitionSelfJoin.php::roundsKeptByARecord' => 'Which entries a removed registration keeps when the person registers again: one with a recording, live or in advance, is the organiser\'s record.',
        'Query/GetRoundsUnderAnotherName.php::ofPlayers' => 'Whether somebody\'s place goes along when they take over another name: one with a recording, live or in advance, stays where it is. Only the person and the organiser\'s approval read it.',
        'Query/GetApprovalRows.php::of' => 'Whether a place still has what it had when the organiser approved a link: with a recording since, live or in advance, the approval is not taken back. Only the server reads it, the organiser hears "changed meanwhile" for every such reason.',
        'Query/GetRoundRegistrations.php::read' => 'Whether somebody may give a round back themselves: a place with a recording, live or in advance, is the organiser\'s to change. It says "ask the organiser" for every such reason, to the person and to the organiser only.',
        'Repository/CompetitionParticipantRoundRepository.php::hasOnlineRecord' => 'The same question for the handler (RoundRegistrations): one refusal for every reason.',
        'Repository/OnlineEntryRepository.php::get' => 'One entry by its id - who asks: ENTRY_CALLERS.',
        'Repository/OnlineEntryRepository.php::ofEntry' => 'One entry of one round entry - who asks: ENTRY_CALLERS.',
        'Repository/OnlineEntryRepository.php::readyAtOfEntries' => self::LIVE_FACTS . ' Read by the page of the person themselves only (OnlineAccess, OnlineEarlierRounds).',
        'Repository/OnlineEntryRepository.php::hasRecorded' => 'Whether a host\'s yes may take somebody out of a pair a guest\'s form made: anything recorded, live or in advance, keeps them. The host reads one refusal for every reason (VenueTeamPlanner::leaves()).',
        'Repository/OnlineEntryRepository.php::ofRound' => 'Reset: gives every entry\'s live state back - nothing of an advance run is on the entry itself.',
    ];

    private const string THE_LIVE_ENTRY = 'Asks with OnlineAccessContext::$entry, which is null for whoever solved in advance (OnlineAccess).';

    /**
     * Who asks the repository for an entry by its id or its row - the entry of somebody who only solved in advance exists too
     */
    private const array ENTRY_CALLERS = [
        'Controller/Compete/ApiLoungeCameraController.php::__invoke' => self::THE_LIVE_ENTRY,
        'Controller/Compete/ApiTableVideoTokenController.php::__invoke' => self::THE_LIVE_ENTRY . ' Only the active device, for the camera role of a lounge table\'s key (F3) - answers nothing of a run.',
        'Controller/Compete/ApiVideoTokenController.php::__invoke' => self::THE_LIVE_ENTRY,
        'MessageHandler/AddOnlineResultToProfileHandler.php::reconcile' => 'Runs on the official result, so after the release.',
        'MessageHandler/AnswerOnlineResultWindowHandler.php::__invoke' => 'The person\'s own answers on the window of their official result.',
        'MessageHandler/ClaimOnlineTeamCaptainHandler.php::__invoke' => 'The captain\'s row stays the team\'s as long as it holds an entry, also one solved in advance: the result of the team stands on it. Shows nothing.',
        'MessageHandler/ClaimOnlineTeamCaptainHandler.php::mayAnchor' => 'A row holding any entry can not become another team\'s. Shows nothing (an internal warning names ids).',
        'MessageHandler/ClaimOnlineTimelapseRenderHandler.php::__invoke' => 'The worker that makes the video of either kind of run.',
        'MessageHandler/ConfirmOnlineResultHandler.php::__invoke' => 'A host\'s own act on a moment of the live round, or pieces they counted: what they write stands, and a release that finds another result says so to the hosts (AdvanceRunRelease).',
        'MessageHandler/PlanOnlineTimelapseRenderHandler.php::__invoke' => 'Plans the video of the LIVE run, by the round\'s start.',
        'MessageHandler/ResetRoundStopwatchHandler.php::__invoke' => 'Gives every entry\'s live state back; nothing of a run stands on the entry before its release.',
        'Services/OnlineAdvance/AdvanceSolving.php::onlineEntryOf' => self::OWN,
        'Services/OnlineRounds/OnlineAccess.php::forToken' => 'Whether the captain\'s row holds the team\'s evidence - a run in advance is some; then keepsOutOfTheLiveRound() takes the entry away.',
        'Services/OnlineRounds/OnlineAccess.php::openEndIn' => 'Holds the page at the end of a round whose phone was ready in the live round; whoever solved in advance was not.',
        'Services/OnlineRounds/OnlineAccessLight.php::compute' => self::THE_LIVE_ENTRY,
        'Services/OnlineRounds/OnlineAutoConfirmation.php::confirmSettled' => 'The entries of the review whose live tap is settled (GetOnlineReviewData: events of the live round only).',
        'Services/OnlineRounds/OnlineAutoConfirmation.php::settled' => 'The same entries, the pieces of a live tap followed by "Keep puzzling".',
        'Services/OnlineRounds/OnlineEntryResolver.php::resolve' => 'Refuses the live page of whoever solved in advance as of somebody not entered (keepsOutOfTheLiveRound()).',
        'Services/OnlineRounds/OnlineHostResultTakenBack.php::onlineEntryOf' => 'After a host took an official result back: plans the automatic confirmation, which looks at live taps only.',
        'Services/OnlineRounds/OnlineProfileWindow.php::of' => 'The person\'s own window, shown with an official result only.',
        'Services/OnlineRounds/OnlineRoundState.php::entry' => self::THE_LIVE_ENTRY,
        'Services/OnlineVenue/VenueTeamWriter.php::takeBack' => 'A check-in taken back leaves the round entry that holds a recording, only without its pair. On the hosts\' sheet only.',
        'Services/OnlineVenue/VenueTeamWriter.php::takeOutOfTheRound' => 'A check-in taken back after its pair was dissolved: the round entry goes only while it holds no recording. Says nothing.',
        'Services/OnlineVenue/VenueTeamsInPlay.php::questionOf' => 'After hasOnlineEntry() (LiveOnlineEntry), for a host who puts somebody into a pair that plays already.',
        'Services/OnlineVenue/VenueSubstitution.php::remainingEntries' => 'Which rounds a host may hand to a substitute: one with a recording may not go, its result would be lost. On the hosts\' page only; whoever asks at the check-in waits for a host in either case.',
    ];

    /**
     * Who reads a run, its events, its permissions: the person's own pages, the hosts' own pages, and the rules behind them
     */
    private const array RUN_READERS = [
        'Controller/OfficialResults/ResultsDeskController.php' => self::HOSTS_LINE,
        'Controller/OnlineAdvance/AdvanceRunController.php' => self::HOSTS,
        'Controller/OnlineAdvance/AdvanceRunDecisionController.php' => self::HOSTS,
        'Controller/OnlineAdvance/AdvanceRunsController.php' => self::HOSTS,
        'Controller/OnlineAdvance/SolveAheadWaitController.php' => self::PERSON,
        'Controller/OnlineRounds/OnlineLinksController.php' => self::HOSTS,
        'Controller/OnlineStage/OnlineStageController.php' => self::HOSTS_LINE,
        'MessageHandler/AnswerAdvanceFirstTryHandler.php' => self::WRITE,
        'MessageHandler/AnswerAdvanceRequestHandler.php' => self::WRITE,
        'MessageHandler/AskToSolveInAdvanceHandler.php' => self::WRITE,
        'MessageHandler/ChooseAdvanceSolversHandler.php' => self::WRITE,
        'MessageHandler/ClaimOnlineTimelapseRenderHandler.php' => self::WRITE,
        'MessageHandler/DecideAdvanceRunHandler.php' => self::WRITE,
        'MessageHandler/DeletePlayerHandler.php' => self::WRITE,
        'MessageHandler/DropAdvanceRunHandler.php' => self::WRITE,
        'MessageHandler/GiveAnotherAdvanceTryHandler.php' => self::WRITE,
        'MessageHandler/PrepareAdvanceRunHandler.php' => self::WRITE,
        'MessageHandler/PruneOnlineMediaHandler.php' => self::WRITE,
        'MessageHandler/RecordAdvanceRunEventsHandler.php' => self::WRITE,
        'MessageHandler/RegisterAdvanceMediaHandler.php' => self::WRITE,
        'MessageHandler/SendAdvanceRunHandler.php' => self::WRITE,
        'MessageHandler/StartAdvanceRunHandler.php' => self::WRITE,
        'Query/GetEventsOfAdvanceRun.php' => 'In which events a lounge has to know, and where a camera of theirs goes or comes back (SignalAdvanceRunMovedHandler).',
        'Query/GetAdvanceMediaPastRetention.php' => 'Which pictures of a run have outlived their days - the prune asks, nobody sees it.',
        'Query/GetOnlineAdvanceRounds.php' => self::OWN,
        'Query/GetOnlinePeople.php' => 'directory(): `advance` and `filmingUntilMs` stay on the server (LoungeAccess, LoungeVenue). What others are sent changes only with a camera that is on in the lounge (AdvanceRunInLoungeTest).',
        'Query/GetPlacesOfName.php' => 'Where a name to be deleted for good is stored, the typed name of a request to solve in advance among them - for an admin, nothing of a run.',
        'Query/OnlineAdvanceSolvers.php' => 'The SQL of the two above.',
        'Query/GetOnlineLiveParticipants.php' => 'The hosts\' control room says "Solved offline" instead of "Offline" (`ahead`, behind ONLINE_ROUNDS_MANAGE); its pictures and results leave the run out (AdvanceRunSecrecyTest: the only difference there).',
        'Query/GetOnlineTimelapseVideos.php' => self::OFFICIAL,
        'Query/GetVenueSolvedAhead.php' => self::HOSTS . ' Why a pair waits for their word at the check-in; whoever typed the names reads nothing of it (OnlineVenueTeamsPagesTest).',
        'Query/GetParticipantOnlineMedia.php' => self::OFFICIAL,
        'Query/LiveOnlineEntry.php' => self::OFFICIAL,
        'Repository/OnlineAdvanceEventRepository.php' => self::OWN,
        'Repository/OnlineAdvancePermissionRepository.php' => self::OWN,
        'Repository/OnlineAdvanceRequestRepository.php' => self::OWN,
        'Repository/OnlineAdvanceRunRepository.php' => self::OWN,
        'Repository/OnlineEntryRepository.php' => 'hasRecorded(): whether anything was recorded, for a host\'s answer at the venue - one refusal for every reason, it names none.',
        'Services/Native/NativePathConfiguration.php' => 'Names the route of the host\'s check (online_advance_run), reads no table.',
        'Services/OnlineAdvance/AdvanceCards.php' => self::PERSON,
        'Services/OnlineAdvance/AdvanceHosts.php' => self::HOSTS,
        'Services/OnlineAdvance/AdvanceRunEvidence.php' => self::HOSTS,
        'Services/OnlineAdvance/AdvanceRunGoing.php' => 'Answers the hosts\' page and their two handlers whether somebody is at a run.',
        'Services/OnlineAdvance/AdvanceRunRelease.php' => self::WRITE,
        'Services/OnlineAdvance/AdvanceRunState.php' => self::PERSON,
        'Services/OnlineAdvance/AdvanceSolving.php' => self::OWN,
        'Services/OnlineRounds/OnlineRoundEndSafetyNet.php' => self::WRITE,
        'Services/DeletedNames/StoredNames.php' => self::WRITE,
    ];

    private const string NAMES_AN_ENTRY = '/\bonline_(?:entry(?:_media|_event|_device)?|timelapse_video|media_check|review_moment_verdict)\b|\bOnline(?:Entry(?:Media|Event|Device)?|TimelapseVideo|MediaCheck|ReviewMomentVerdict)(?:Repository)?\b|(?:->|\.)onlineEntry\b/';

    private const string LIVE_PICTURES = 'Its statements take pictures with `advance_run_id IS NULL` only.';
    private const string LIVE_EVENTS = 'Reads the events of the live round (online_entry_event) - an advance run has its own table.';
    private const string ONE_PICTURE = 'Works on the one picture it is given, shows it to nobody: the caller decides.';

    /**
     * The files none of the lists above has a method of
     */
    private const array ELSEWHERE = [
        'Services/OnlineRounds/OnlineEarlierRounds.php' => 'The link\'s own rounds that are over: ready of the live round, the official result of the board, the video of the live run - entryIdIn() gives no entry of whoever solved in advance (keepsOutOfTheLiveRound()), as OnlineAccess.',
        'Services/OnlineAdvance/AdvanceRunOnProfile.php' => self::PERSON,
        'Controller/Compete/ApiAdvanceMediaController.php' => self::PERSON,
        'Controller/Compete/ApiMediaController.php' => 'The address for one picture of the live round, just registered by the same phone.',
        'Controller/OnlineRounds/OnlineRoundSettingsController.php' => 'Counts finish photos to check again (OnlineEntryMediaRepository::finishPhotoIdsOfRound(), live ones only), for hosts.',
        'MessageHandler/CheckOnlineFinishPhotoHandler.php' => self::ONE_PICTURE . ' Asked for live finish photos only (VerifyOnlineMediaHandler, finishPhotoIdsOfRound()).',
        'MessageHandler/CheckOnlineRoundFinishPhotosHandler.php' => 'finishPhotoIdsOfRound(): live ones only.',
        'MessageHandler/MarkOnlineMomentGapHandler.php' => 'A host\'s mark on a moment of the live round (OnlineReviewMoments).',
        'MessageHandler/RecordOnlineEntryEventsHandler.php' => 'Writes the live round\'s events; refuses whoever solved in advance (OnlineEntryResolver) and a picture of a run.',
        'MessageHandler/RecordOnlineMediaCheckHandler.php' => self::ONE_PICTURE . ' Only live finish photos are checked.',
        'MessageHandler/RecordOnlineTimelapseRenderFailedHandler.php' => 'The worker\'s answer about one video of either kind.',
        'MessageHandler/RecordOnlineTimelapseRenderedHandler.php' => 'The worker\'s answer about one video: its picture row gets the video\'s own run.',
        'MessageHandler/RegisterOnlineMediaHandler.php' => 'Writes the live round\'s pictures; refuses whoever solved in advance (OnlineEntryResolver).',
        'MessageHandler/ShareOnlineTimelapseVideoHandler.php' => 'The owner\'s own switch; others see the video only once the result is official (GetOnlineTimelapseVideos::NOT_HELD).',
        'MessageHandler/UnmarkOnlineMomentGapHandler.php' => 'A host\'s mark on a moment of the live round (OnlineReviewMoments).',
        'MessageHandler/VerifyOnlineMediaHandler.php' => 'Checks the upload of either kind; what follows for the live round (the automatic check, the confirmation) is not asked for a run\'s picture.',
        'Query/GetAdvanceMediaPastRetention.php' => 'The run\'s pictures that are to be deleted, for the prune.',
        'Query/OnlineCallsAnswers.php' => self::LIVE_EVENTS . ' Whether somebody agreed to be seen while puzzling - told to themself only; the others get a camera or none.',
        'Query/GetBroadcastWallConsents.php' => self::LIVE_EVENTS . ' Ids of whose camera the program may show - never whether, how or when anybody solved.',
        'Query/GetKeptGoingSolvedSeconds.php' => self::LIVE_EVENTS,
        'Query/GetLatestOnlineEntryEventMoment.php' => self::LIVE_EVENTS,
        'Query/GetOnlineEntryRecordedMoments.php' => self::LIVE_EVENTS . ' ' . self::LIVE_PICTURES,
        'Query/GetOnlineEntryUsage.php' => 'Counts against the quota, each kind for itself (advance_run_id).',
        'Query/GetOnlineFinishPhotoChecks.php' => self::LIVE_PICTURES,
        'Query/GetOnlineGiveawayPool.php' => 'Who was there, by LiveOnlineEntry::condition().',
        'Query/HasOnlineEntry.php' => 'Who plays at the venue already, by LiveOnlineEntry::condition(): the one rule of its check-in (GetVenueNameCandidates, OnlineEntryRepository::hasOnlineEntry()).',
        'Query/OnlineFinishPictureFacts.php' => self::LIVE_PICTURES,
        'Services/OnlineVenue/VenueTeamPlanner.php' => 'Who may be paired at the check-in, by OnlineEntryRepository::hasOnlineEntry() (LiveOnlineEntry). A recording sends the pair to a host (VenueTeamRecordings); whoever typed the names reads what everybody reads who waits for one (OnlineVenueTeamsCheckInTest).',
        'Services/OnlineVenue/VenueTeamsInPlay.php' => 'Who plays in a pair a host adds somebody to: the live round only.',
        'Repository/OnlineEntryDeviceRepository.php' => 'The phones of the live round - a run keeps its own device.',
        'Repository/OnlineEntryEventRepository.php' => self::LIVE_EVENTS,
        'Repository/OnlineMediaCheckRepository.php' => 'The automatic checks of finish photos, made for live ones only.',
        'Repository/OnlineReviewMomentVerdictRepository.php' => 'The hosts\' marks on moments of the live round.',
        'Services/OnlineAdvance/AdvanceRunResult.php' => 'The words of a run\'s result for the person\'s page and the hosts\' pages - it reads nothing, they hand it the run.',
        'Services/OnlineAdvance/AdvanceRecordingNotifications.php' => 'Tells the event\'s organisers that a recording waits in a round - no name, and never the sender.',
        'Services/OnlineRounds/FakeOnlineMediaStorage.php' => self::ONE_PICTURE,
        'Services/OnlineRounds/OnlineCvInputs.php' => self::ONE_PICTURE . ' The empty mat beside it is a live one (latestVerified()).',
        'Services/OnlineRounds/OnlineFinishPictureArrived.php' => 'A picture of the live round that arrived late, looked for among live taps.',
        'Services/OnlineRounds/OnlineMediaStorage.php' => self::ONE_PICTURE,
        'Services/OnlineRounds/OnlineResultConfirmation.php' => 'The live round\'s confirmation, of the entry it is given.',
        'Services/OnlineRounds/OnlineResultPhotos.php' => 'Live finish stills (finishStillsBetween()), or the advance photo the release has chosen.',
        'Services/OnlineRounds/OnlineReview.php' => 'What GetOnlineReviewData read: the live round\'s events and pictures.',
        'Services/OnlineRounds/OnlineReviewMoments.php' => self::LIVE_EVENTS,
        'Services/OnlineRounds/OnlineTimelapseRenderer.php' => 'Reads a constant only.',
        'Services/OnlineRounds/OnlineTimelapseViewer.php' => 'The file of a video GetOnlineTimelapseVideos let through.',
        'Services/OnlineRounds/S3OnlineMediaStorage.php' => self::ONE_PICTURE,
        'Value/OnlineResultPhotoPick.php' => 'Picks among the stills it is given.',
        'Value/OnlineResultStill.php' => 'Holds one still.',
    ];

    /** @var array<string, string> */
    private static array $parts = [];

    public function testEveryReaderOfAnEntrysPicturesDecidesAboutASolveInAdvance(): void
    {
        self::assertDecided('/online_entry_media\b|OnlineEntryMedia::class|online_timelapse_video\b|OnlineTimelapseVideo::class/', self::MEDIA);
    }

    public function testEveryReaderOfAnEntryDecidesAboutASolveInAdvance(): void
    {
        self::assertDecided('/online_entry\b(?!_)|OnlineEntry::class/', self::ENTRIES);
    }

    public function testEveryCallerOfTheEntryRepositoryDecidesAboutASolveInAdvance(): void
    {
        $callers = [];

        foreach (self::parts() as $part => $code) {
            if (preg_match('/onlineEntryRepository\s*->\s*(?:ofEntry|ofRound|get)\(/', $code) === 1) {
                $callers[] = $part;
            }
        }

        sort($callers);
        $listed = array_keys(self::ENTRY_CALLERS);
        sort($listed);

        self::assertSame($listed, $callers, 'An entry exists for whoever only solved in advance, too. List the caller with why it tells nobody.');
    }

    /**
     * The whole of `src/`, whatever the directory: a file that names an entry, its pictures, events, devices, checks or videos -
     * the table, the entity, the repository or a relation to it - is in one of the lists. So an export, the feed, a display, the lounge, API v1
     * or the internal API reads them through a class listed here or not at all, also through a query written somewhere else.
     */
    public function testEveryFileThatNamesAnEntryIsListed(): void
    {
        $naming = [];

        foreach (self::parts() as $part => $code) {
            $file = explode('::', $part)[0];

            if (str_starts_with($file, 'Entity/') === false && preg_match(self::NAMES_AN_ENTRY, $code) === 1) {
                $naming[$file] = true;
            }
        }

        $known = [...self::ELSEWHERE, ...self::RUN_READERS];

        foreach (array_keys([...self::MEDIA, ...self::ENTRIES, ...self::ENTRY_CALLERS]) as $part) {
            $known[explode('::', $part)[0]] = 'per method';
        }

        self::assertGreaterThan(70, count($naming));
        self::assertSame([], array_keys(array_diff_key($naming, $known)), 'These read an online entry, or what hangs on it. List them with how nobody learns of a solve in advance from them.');
        self::assertSame([], array_keys(array_diff_key(self::ELSEWHERE, $naming)), 'These name no entry any more - remove them from the list.');
    }

    public function testOnlyThePersonsAndTheHostsOwnPagesReadARun(): void
    {
        $readers = [];

        foreach (self::parts() as $part => $code) {
            $file = explode('::', $part)[0];

            if (str_starts_with($file, 'Entity/') === false && preg_match('/\bOnlineAdvanceSolvers::|online_advance_(?:run|event|permission|request)\b|OnlineAdvance(?:Run|Event|Permission|Request)(?:Repository\b|::class)|GetOnlineAdvanceRounds\b(?!;)/', $code) === 1) {
                $readers[$file] = true;
            }
        }

        $files = array_keys($readers);
        sort($files);
        $listed = array_keys(self::RUN_READERS);
        sort($listed);

        self::assertSame($listed, $files, 'A solve recorded in advance is read by the pages of its person and of the hosts only. Whatever else reads it must show nothing of it before the round is over - list it with how (AdvanceRunSecrecyTest walks the surfaces).');
    }

    /**
     * @param array<string, string> $decided
     */
    private static function assertDecided(string $reads, array $decided): void
    {
        $undecided = [];
        $stale = $decided;

        foreach (self::parts() as $part => $code) {
            if (str_starts_with($part, 'Entity/') || preg_match($reads, $code) !== 1 || preg_match(self::FILTERS, $code) === 1) {
                continue;
            }

            unset($stale[$part]);

            if (array_key_exists($part, $decided) === false) {
                $undecided[] = $part;
            }
        }

        sort($undecided);

        self::assertSame([], $undecided, 'These read an online entry or its pictures without deciding about a solve recorded in advance. Filter (`advance_run_id IS NULL`, LiveOnlineEntry::condition()) or list them here with the reason.');
        self::assertSame([], array_keys($stale), 'These filter now or read nothing any more - remove them from the list.');
    }

    /**
     * The code of `src/` without comments, cut at every method and constant
     *
     * @return array<string, string> "Query/GetSomething.php::method" => its code
     */
    private static function parts(): array
    {
        if (self::$parts !== []) {
            return self::$parts;
        }

        $root = (string) realpath(__DIR__ . '/../../src');
        $parts = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = substr($file->getPathname(), strlen($root) + 1);
            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/online_(?:entry|timelapse|advance|media_check|review_moment)|Online(?:Entry|Timelapse|Advance|MediaCheck|ReviewMoment)/', $source) !== 1) {
                continue;
            }

            $part = $path;
            $waiting = null;
            $lastName = '';

            foreach (token_get_all($source) as $token) {
                $text = is_array($token) ? $token[1] : $token;
                $type = is_array($token) ? $token[0] : null;

                if ($type === T_COMMENT || $type === T_DOC_COMMENT) {
                    continue;
                }

                if ($type === T_FUNCTION || $type === T_CONST) {
                    $waiting = $type;
                } elseif ($waiting === T_FUNCTION && $type === T_STRING) {
                    $part = $path . '::' . $text;
                    $waiting = null;
                } elseif ($waiting === T_FUNCTION && $text === '(') {
                    $waiting = null; // a closure stays in its method
                } elseif ($waiting === T_CONST && $type === T_STRING) {
                    $lastName = $text;
                } elseif ($waiting === T_CONST && $text === '=') {
                    $part = $path . '::' . $lastName;
                    $waiting = null;
                }

                $parts[$part] = ($parts[$part] ?? '') . $text;
            }
        }

        return self::$parts = $parts;
    }
}
