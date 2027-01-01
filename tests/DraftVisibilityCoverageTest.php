<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A draft appears on no public surface (docs/features/organizations/README.md "Drafts") - and the read side has no
 * chokepoint: every query is hand-written SQL. So every file whose code (comments aside) reads the competition,
 * competition_series or organization table either embeds the visibility rule (IsCompetitionPubliclyVisible,
 * IsSeriesPubliclyVisible, IsOrganizationPubliclyVisible, GetMarketplaceEvents::SQL_QUALIFIES - which embeds the first -,
 * PartnerFinderEligibility::SQL_QUALIFIES - which embeds that one)
 * or says what it does with drafts (`is_draft`), or is listed here with the reason it does not need to - or fails this
 * test until its author has made that decision.
 *
 * The approval part alone (IsCompetitionPubliclyVisible::SQL_APPROVED) is no decision about drafts: a file naming it
 * and nothing else of the rule is listed too. DraftCanaryTest proves the public surfaces; this test keeps new readers
 * from slipping past it.
 */
final class DraftVisibilityCoverageTest extends TestCase
{
    private const string VIA_SOLVING_TIMES = 'Reached through puzzle_solving_time.competition_id - a draft never gets a linked time: the pickers offer public events only, the API refuses a round of a non-public event, Unpublish refuses with linked times.';
    private const string PAGE_GATED = 'Called only by a page or endpoint that 404s a draft first.';
    private const string ORGANISER = 'Organiser tooling behind COMPETITION_EDIT / a voter - the team sees its own drafts.';
    private const string OWN = 'The viewer\'s own rows - what they organize or follow; the page that lists them filters drafts itself.';
    private const string WRITE = 'Write side or integrity - creates, moves, deletes or keeps track of every row, a draft or not.';
    private const string URL_ONLY = 'Builds a URL or a storage key, shows nothing.';
    private const string NOTIFICATION = 'Rows created only after IsCompetitionPubliclyVisible::check() (official results notices); Unpublish refuses with results.';
    private const string SECRECY = 'Secret puzzle rules: whether a round keeps a puzzle hidden and who may see it before the reveal - no event is shown.';

    /** Files reading competition / competition_series / organization without a word about drafts */
    private const array NOT_FILTERED = [
        'ConsoleCommands/WarmupImgproxyCacheConsoleCommand.php' => self::URL_ONLY,
        'MessageHandler/AddCompetitionSeriesHandler.php' => self::WRITE,
        'MessageHandler/AddEditionHandler.php' => self::WRITE,
        'MessageHandler/CloseFinishedPartnerListingsHandler.php' => self::WRITE,
        'MessageHandler/ConvertCompetitionToSeriesHandler.php' => self::WRITE,
        'MessageHandler/DeleteCompetitionSeriesHandler.php' => self::WRITE,
        'Query/GetPlacesOfName.php' => 'Where a name is stored, for the admin who deletes it for good (hidden-names.md): a draft keeps the name as well, so it is looked through too.',
        'Query/OnlineAutomaticResult.php' => 'A SQL fragment inside organiser readers of one event\'s entries (results desk, participants sheet, referees): reads competition.added_by_player_id of that same event to recognise an automatic online result - lists no event, a draft\'s entries included on purpose.',
        'Query/GetEventResultClaims.php' => 'Names the event of one imported result in its claim modal - the import creates its events published, never as drafts (docs/features/event-results-import).',
        'Query/GetLiveVideoMeetings.php' => 'The daily deletion of people at the video provider (docs/features/online-competitions/venue.md §2.8): reads only when an event ended and returns the ids of its video rooms - shown to nobody, a draft\'s rooms included on purpose.',
        'Query/GetParticipantOnlineMedia.php' => 'The internal API\'s read of one entry\'s online-competition evidence before a withdrawal of the consent deletes it (docs/features/online-competitions/media-consent-withdrawal.md) - admin tooling, a draft\'s entries included on purpose.',
        'Query/GetLinkableSolvingTimes.php' => 'The player\'s own results on their own "Link my results" page (creation-wizard.md "Backfill") - names the event each of their times is linked to now, their own link.',
        'Query/GetMyDataResults.php' => self::OWN . ' "My data" names only the event a "Link my results" link of the player\'s own result waits for (waiting_event_link, creation-wizard.md "Backfill") - an event they may edit, not public yet on purpose.',
        'Query/GetPastEventSeriesChoices.php' => self::OWN . ' The series the player may add a date to ("Part of a series" of the backfill path) - their own drafts included on purpose, never a rejected one.',
        'Query/GetCollectionLibrarians.php' => 'A librarian\'s own list of the organizations\' collections they look after: they work in it for a draft organization too (organization-collections.md O23).',
        'Query/GetCompetitionPageSections.php' => 'The detail pages ask for sections only while the event or series is publicly visible; the editors are organiser tooling.',
        'Query/GetPublicStandingHead.php' => self::PAGE_GATED . ' The public standing JSON (public_standing_state, competition toolkit v2 S1) checks IsCompetitionPubliclyVisible on every request before it reads a snapshot, and so does the embeddable standing (standing_embed, real events L3) before its cached page; it reads only the event\'s slugs for the URL and its and its series\' names.',
        'Query/GetBracketRounds.php' => self::PAGE_GATED . ' The public bracket (BracketPageBuilder, competition toolkit A9) checks IsCompetitionPubliclyVisible first.',
        'Query/GetPersonsTeams.php' => 'Reads the event only for its name setting (participant-names-privacy.md), for its own "Your registration" and the page of its personal link - both controllers gate visibility before.',
        'Query/GetCompetitionParticipants.php' => 'Joins the competition of the participants it already lists only for its name setting (participant-names-privacy.md); the event page and the join page gate visibility before asking.',
        'Query/GetEventDeletionFacts.php' => self::ORGANISER . ' What deleting each of the organiser\'s own events takes with it, in counts - the ids come from pages behind COMPETITION_EDIT.',
        'Query/GetVenueCheckInsWaiting.php' => self::ORGANISER . ' How many people wait at one event\'s check-in, on the control room and behind OnlineVenueWaitingController - both under ONLINE_ROUNDS_MANAGE.',
        'Query/GetEventSetupFacts.php' => self::ORGANISER . ' One event\'s settings in counts on its own organiser pages.',
        'Query/GetParticipantNamesSettings.php' => 'Organiser tooling: the "Names in public results" page of one event (COMPETITION_EDIT), drafts included.',
        'Query/GetPublicParticipantNames.php' => 'How one event shows names (participant-names-privacy.md): asked only by readers that already gate the event\'s visibility - it reads its setting, dates and names, never lists events.',
        'Query/OfficialEntrantsView.php' => 'Joins the competition of rounds it already reads only for the name setting (participant-names-privacy.md); which rounds are public is decided by the round statements and their callers.',
        'Query/GetCompetitionDisplayState.php' => 'A competition display is found by its token only (the organiser\'s capability URL, D-displays-overlays.md §2): it works for a draft on purpose - a rehearsal before publishing - and is never listed anywhere.',
        'Query/GetContentReports.php' => 'The admins\' moderation dashboard (docs/features/content-reports.md): names the event of a reported event photo (docs/features/galleries.md §7) - admin tooling sees every event, a draft\'s too.',
        'Query/GetExportableEventPhotos.php' => self::OWN . ' The player\'s own uploads to events\' Community photos in their own data export (docs/features/galleries.md §4.7) - every one of them, a draft\'s included: their own files.',
        'Query/GetExportableEventPuzzles.php' => self::OWN . ' The puzzles the player added to events in their own data export (docs/features/collections/event-collections.md) - a draft\'s included: their own entries.',
        'Query/GetCompetitionDisplayImagePaths.php' => 'Storage clean-up: the uploaded display pictures of an event or series being deleted - nothing is shown to anybody.',
        'Query/GetBorrowRequests.php' => 'An organization\'s collection, its loans or its asks (docs/features/collections/organization-collections.md): the organization\'s name rides along with a row the page already decided to show - ' . 'the asker and the team of the organization they asked, whatever it became since.',
        'Query/GetOrganizationAsks.php' => 'The page "Lending" of an organization, for its team and its librarians alone (organization-collections.md O26, O30): a librarian reads the organization\'s name in place of whoever answered, whatever it became since.',
        'Query/GetBorrowedPuzzles.php' => 'An organization\'s collection, its loans or its asks (docs/features/collections/organization-collections.md): the organization\'s name rides along with a row the page already decided to show - ' . 'the borrower\'s own list names who lent it to them.',
        'Query/GetExportableBorrowed.php' => 'An organization\'s collection, its loans or its asks (docs/features/collections/organization-collections.md): the organization\'s name rides along with a row the page already decided to show - ' . 'the borrower\'s own backup names who lent it to them.',
        'Query/GetPlayerCollections.php' => 'Reads collection.organization_id only to leave an organization\'s collection out of everybody\'s lists but its holder\'s (docs/features/collections/organization-collections.md O13) - no organization is shown.',
        'Query/GetPlayerCollectionsWithCounts.php' => 'Reads collection.organization_id only to leave an organization\'s collection out of everybody\'s lists but its holder\'s, and names the organization to the holder (docs/features/collections/organization-collections.md O13).',
        'Query/GetUserPuzzleStatuses.php' => 'An organization\'s collection, its loans or its asks (docs/features/collections/organization-collections.md): the organization\'s name rides along with a row the page already decided to show - ' . 'the viewer\'s own statuses: their own collections and what they borrowed.',
        'Services/CollectionAccess.php' => 'THE rule of who sees a collection (docs/features/collections/organization-collections.md O12): an organization\'s collection is decided with IsOrganizationPubliclyVisible by its callers (canView()\'s required arguments); its own statements read the team, never show an organization.',
        'Query/GetCompetitionPermissions.php' => self::ORGANISER,
        'Query/GetCompetitionOrganisers.php' => self::ORGANISER . ' Who organises one event, to tell them people wait for them (participant-linking.md D16) - no event is shown; claims (and so requests) are taken only on a publicly visible event.',
        'Query/GetExpiredOnlineSlides.php' => self::WRITE . ' The stage\'s slides of events over for 30 days (venue-parts.md §3), for the daily prune - a draft\'s too; nothing is shown.',
        'Query/GetOnlinePeople.php' => self::OWN . ' The people directory names the event of a round its person solves in advance elsewhere (venue-parts.md §7 "The camera") - told to that person alone, who holds that event\'s personal link.',
        'Query/GetOnlineGiveawayPool.php' => self::ORGANISER . ' Who a giveaway may draw (venue-parts.md §6): reads the event, its series and organisation only to leave the hosts out - for the hosts\' page and the draw under COMPETITION_EDIT; no event is shown.',
        'Query/GetCompetitionReferees.php' => self::ORGANISER . ' Reads only the country of the event (and its series) of a referee\'s last result, for the round\'s time zone (judge-speed J1).',
        'Query/GetCompetitionRoundsForManagement.php' => self::ORGANISER,
        'Query/GetCompetitorPageSettings.php' => self::ORGANISER,
        'Query/GetLeagueCandidateRounds.php' => self::ORGANISER . ' The nights a league organiser may add (LEAGUE_EDIT + COMPETITION_EDIT) - their own draft events included.',
        'Query/GetNightsForPuzzleCopy.php' => self::ORGANISER . ' The nights that may take another night\'s puzzles (PuzzleCopyNights) - only those of events the viewer may COMPETITION_EDIT are shown, their own drafts included.',
        'Query/GetLeagueEventDivisionCounts.php' => self::ORGANISER . ' How many divisions each event of a league has, on its Divisions page (LEAGUE_EDIT) - the page names and links only the events the viewer may COMPETITION_EDIT.',
        'Query/GetLeagueHomeTeams.php' => self::ORGANISER . ' The team of a league\'s own home on its organiser pages (LEAGUE_EDIT) - only the name of that series and organization is read, a draft home its team\'s own.',
        'Query/GetLeagueLinkParticipants.php' => self::ORGANISER . ' The participants of the league\'s events the viewer may COMPETITION_EDIT on its teams page (LEAGUE_EDIT) - only the event\'s name is read.',
        'Query/GetParticipantsToConfirm.php' => 'organiser tooling: the players to confirm on a league\'s plan and teams page, only of events the viewer may COMPETITION_EDIT (LeagueNamesToConfirm, ConfirmLeaguePlayersController)',
        'Query/GetLeaguePlacesOfEvent.php' => self::ORGANISER . ' The other places of an event\'s league on its Overview and edit form (COMPETITION_EDIT on the event) - another event is named only when the viewer may COMPETITION_EDIT it, else counted (EventLeaguePlacesNotes).',
        'Query/GetLeagueManagerRounds.php' => 'Rights, nothing shown: which rounds a league manager may enter results of (docs/features/leagues/managers.md) - a draft\'s nights included, its league\'s home organises it.',
        'Query/GetLeagueTeamLinks.php' => self::ORGANISER . ' A league\'s stored participant links on its teams page (LEAGUE_EDIT) - only the event\'s name is read.',
        'Query/GetManagedLeagues.php' => self::ORGANISER . ' The leagues of the homes a player edits and those they manage (LEAGUE_MANAGE) - only whether an event is in a league is read.',
        'Query/GetRankingTable.php' => 'A ranking over time\'s table and lines: every round is read through GetRankingRounds::sqlInRanking(), which embeds IsCompetitionPubliclyVisible::SQL_CONDITION (DraftCanaryTest::testADraftEventMakesNoPointsInARankingOverTime).',
        'Query/GetRankingEvidence.php' => 'Who is who in a ranking over time: asked only for the rounds of its own lines, made of the rounds GetRankingRounds::sqlInRanking() chose (IsCompetitionPubliclyVisible::SQL_CONDITION) - nothing is shown, the event\'s name tells events apart.',
        'Query/GetRankingQuestions.php' => self::ORGANISER . ' The waiting lines of a ranking over time on its "Who is who?" (LEAGUE_EDIT) - the event\'s name of a line already made.',
        'Query/GetEventsWithParticipantEmails.php' => self::WRITE . ' The daily erasure of the organisers\' participant addresses (participant-linking.md D15) - every ended event, a draft too; nothing is shown.',
        'Query/GetGuestRegistrationsWithoutEventDate.php' => self::WRITE . ' The daily erasure of the addresses of people registered without an account at an event that lost its date (registration.md "Deleting") - a draft\'s too; nothing is shown.',
        'Query/GetRegistrationPhones.php' => 'The phone numbers of a registration (registration.md "Phone number"): the person\'s own, the organisers\' export (COMPETITION_EDIT), and what the daily erasure deletes at an event that lost its date - a draft\'s too; no event is listed or named.',
        'Query/GetParticipantClaimPolicy.php' => self::ORGANISER . ' Resolves one event\'s claim policy (participant-linking.md D3) for the hub card and the join page, which 404s a draft first (IsCompetitionPubliclyVisible) - no event is listed.',
        'Query/GetEditionRounds.php' => self::PAGE_GATED,
        'Query/GetEventAttendance.php' => self::PAGE_GATED,
        'Query/GetEventsViewerData.php' => self::OWN,
        'Query/GetPlayerOrganizing.php' => self::OWN . ' Their organizations (drafts included) and whether they manage a league - for their own menu and their own profile only (ViewerOrganizing takes no player id).',
        'Query/GetExportableSolvingTimes.php' => self::VIA_SOLVING_TIMES,
        'Query/GetEventReminderFacts.php' => 'The time and the table of a reminder already written: only GetDueEventReminders decides who gets one, and it asks IsCompetitionPubliclyVisible',
        'Query/GetFastestGroups.php' => self::VIA_SOLVING_TIMES,
        'Query/GetFastestPairs.php' => self::VIA_SOLVING_TIMES,
        'Query/GetFastestPlayers.php' => self::VIA_SOLVING_TIMES,
        'Query/GetParticipantsSheetState.php' => self::ORGANISER,
        'Query/GetParticipantsSheetVersion.php' => self::ORGANISER,
        'Query/GetPlayerDuplicateCases.php' => self::VIA_SOLVING_TIMES,
        'Query/GetOwnCompeteToken.php' => self::OWN . ' A tap on the lock screen card of an online round (lock-screen.md "A round"): the personal link of the signed-in player, one they opened themselves - it opens their page of a draft too. No event is shown.',
        'Query/GetOnlineEvenings.php' => self::ORGANISER . ' "An online evening" (creation-wizard.md): the organisations whose team the player is on, and the rounds of their own latest online event to start the new evening with - their drafts count, they are the team\'s own.',
        'Query/GetPreviousEditionDay.php' => self::ORGANISER . ' Only the day of the edition before, to propose the date of a copy ("Duplicate") - drafts count: they are the organiser\'s own dates.',
        'Query/OfficialEntryProfileStates.php' => 'Joins the competition of rounds it is given only to know an online event; the round results pages, the add form and "Your official times" (OwnOfficialTimes) decide which rounds are public.',
        'Query/GetPublishedRoundResults.php' => 'Round results pages answer 404 for an event that is not public (RoundResultsPageBuilder), the sitemap and the counts embed IsCompetitionPubliclyVisible.',
        'Query/GetPuzzleResultDetail.php' => self::VIA_SOLVING_TIMES . ' And the event a "Link my results" link waits for (waiting_event_link, not public yet) - only for a viewer who may change the time (WaitingEventLinkCanaryTest).',
        'Query/GetPuzzleSolvers.php' => self::VIA_SOLVING_TIMES,
        'Query/GetRecentActivity.php' => self::VIA_SOLVING_TIMES,
        'Query/GetResultsImportEventLinks.php' => 'Links the events an import of the results import page made (its team and admins only) to their pages - drafts included on purpose, like its other organiser pages (docs/features/event-results-import/results-import-page.md).',
        'Query/GetResultsImportStoredTabs.php' => 'The results import page of an organization\'s team (and admins) lists the events made from its own results source - drafts included on purpose, like its other organiser pages (docs/features/event-results-import/results-import-page.md).',
        'Query/GetRoundResultsOverview.php' => self::ORGANISER,
        'Query/GetTeamWishes.php' => self::ORGANISER,
        'Query/GetRoundResultEntries.php' => self::ORGANISER . ' Reads only the competition\'s competitor pages / QR tag mode settings (team line-up ids, competition toolkit P1).',
        'Query/GetRoundsWithPublishedOfficialResults.php' => self::NOTIFICATION,
        'Query/GetSeriesEditionIds.php' => 'The ids of a series\' editions for the locks EditCompetitionSeries takes when the series becomes an online one: every edition, published or not, because pairs and teams can be registered at each of them - no id leaves the server.',
        'Query/GetStoredFileReferences.php' => self::WRITE,
        'Query/GetSuspiciousTimeCaseDetail.php' => self::VIA_SOLVING_TIMES,
        'Query/GetOwnPaidRegistration.php' => 'Did this player pay for this ONE event themselves (registration.md) - asked by the claim handlers and the claim page, which gate the event first; answers yes or no, lists no event.',
        'Services/ParticipantImport/SiteSnapshotReader.php' => self::ORGANISER . ' The participants sheet\'s snapshot of ONE event: reads the event\'s registration switches for the rule of GetOwnPaidRegistration.',
        'Query/GetRegistrationRounds.php' => 'The rounds of ONE event for its own registration (competitions-management/registration.md "Per round"): the event page and the choice reach it only past the event\'s own gate (GetCompetitionEvents::byId(), isPublic), the rest is ' . self::ORGANISER,
        'Query/GetApprovalRows.php' => 'What the organiser\'s yes to a link request wrote at their own event, read in the handler under its lock.',
        'Query/GetRoundsUnderAnotherName.php' => 'The rounds ONE person already holds at ONE event, while they take over another of its names (participant-linking.md "Rounds when somebody takes over another name"): their own places by id, on a page past the event\'s own gate or in a handler.',
        'Query/GetInternalApiLeagues.php' => 'The internal API\'s list of every league (leagues API, admin tooling behind INTERNAL_API_TOKEN) - unpublished leagues and hidden homes included on purpose; only the home\'s name is read.',
        'Query/GetLeagueRosterTargets.php' => self::ORGANISER . ' The league roster import (leagues ROSTER): the league\'s own venue events behind LEAGUE_EDIT, COMPETITION_EDIT per venue on confirm - drafts are the organiser\'s own.',
        'Query/SolvingTimeRoundMatch.php' => self::WRITE . ' The round rule reads a candidate round\'s competition + series only for its country (the round\'s local day) - used by the resolver and RoundResultsReconciler.',
        'Services/CompetitionSlugGenerator.php' => self::WRITE,
        'Services/Drafts/UnpublishBlockers.php' => self::WRITE,
        'Services/ParticipantsSheet/SheetChangesPlanner.php' => self::ORGANISER,
        'Services/RegistrationAnswersForOrganisers.php' => self::ORGANISER,
        'Services/RoundResults/RoundResultsReconciler.php' => self::WRITE,
        'Query/GetPuzzlesKeptByRelatedRounds.php' => self::SECRECY . ' A draft\'s night counts on purpose: its secret must not come out through another night. The night is named only to who may COMPETITION_EDIT it, anybody else reads nothing of it (SecretPuzzleKeptMessage), and to the internal API.',
        'Services/SecretPuzzleAccess.php' => self::SECRECY,
        'Services/SeriesEditions/SeriesEditionReconciler.php' => self::WRITE,
        'Value/RoundPuzzleOwnership.php' => self::SECRECY,
    ];

    private const string READS_EVENT_TABLES = '/\b(FROM|JOIN)\s+(competition|competition_series|organization)\b(?![_a-z])/i';
    private const string DECIDES = '/Is(Competition|Series|Organization)PubliclyVisible|\bis_draft\b|(GetMarketplaceEvents|PartnerFinderEligibility)::SQL_QUALIFIES/';
    private const string DECIDES_DRAFTS = '/SQL_CONDITION|SQL_NOT_DRAFT|SQL_JOIN_OF_COMPETITION|\bis_draft\b|->check\(|SQL_QUALIFIES/';

    public function testEveryReadOfEventRowsIsADecision(): void
    {
        $undecided = [];
        $stale = self::NOT_FILTERED;
        $root = (string) realpath(__DIR__ . '/../src');

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            // The SQL lives in strings - a comment mentioning a table or the flag decides nothing
            $code = '';

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            if (preg_match(self::READS_EVENT_TABLES, $code) !== 1) {
                continue;
            }

            if (self::decides($code)) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);
            unset($stale[$relative]);

            if (array_key_exists($relative, self::NOT_FILTERED) === false) {
                $undecided[] = $relative;
            }
        }

        sort($undecided);

        self::assertSame([], $undecided, 'These files read competition / competition_series / organization rows without leaving drafts out. Embed IsCompetitionPubliclyVisible::SQL_CONDITION (or IsSeriesPubliclyVisible / IsOrganizationPubliclyVisible), or list the file here with the reason.');
        self::assertSame([], array_keys($stale), 'These files now decide about drafts or no longer read the event tables - remove them from the list.');
    }

    public function testTheApprovalPartAloneIsNoDecision(): void
    {
        self::assertFalse(self::decides('$approved = IsCompetitionPubliclyVisible::SQL_APPROVED; $sql = "SELECT 1 FROM competition c WHERE {$approved}";'));
        self::assertTrue(self::decides('$visible = IsCompetitionPubliclyVisible::SQL_CONDITION; $sql = "SELECT 1 FROM competition c WHERE {$visible}";'));
        self::assertTrue(self::decides('$sql = "SELECT 1 FROM competition_series cs WHERE cs.is_draft = false";'));
        self::assertTrue(self::decides('$qualifies = GetMarketplaceEvents::SQL_QUALIFIES;'));
        // The partner finder's rule embeds the marketplace one (docs/features/partner-finder.md)
        self::assertTrue(self::decides('$qualifies = PartnerFinderEligibility::SQL_QUALIFIES;'));
        self::assertFalse(self::decides('$sql = "SELECT 1 FROM competition WHERE approved_at IS NOT NULL";'));
    }

    private static function decides(string $code): bool
    {
        if (preg_match(self::DECIDES, $code) !== 1) {
            return false;
        }

        // A file naming the approval part must also name a part about drafts
        return str_contains($code, 'SQL_APPROVED') === false || preg_match(self::DECIDES_DRAFTS, $code) === 1;
    }
}
