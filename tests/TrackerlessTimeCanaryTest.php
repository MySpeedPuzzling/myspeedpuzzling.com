<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\EventImportedResult;
use SpeedPuzzling\Web\Value\SearchText;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Message\ClaimEventResultSlot;
use SpeedPuzzling\Web\Message\RenamePuzzlingTeam;
use SpeedPuzzling\Web\Message\DetectSuspiciousTimes;
use SpeedPuzzling\Web\Message\SnapshotPlayerInsights;
use SpeedPuzzling\Web\MessageHandler\RecalculatePuzzleStatisticsOnSolvingTimeChange;
use SpeedPuzzling\Web\Message\ReleaseEventResultSlot;
use SpeedPuzzling\Web\Query\GetFastestGroups;
use SpeedPuzzling\Web\Query\GetFastestPairs;
use SpeedPuzzling\Web\Query\GetFastestPlayers;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetPlayerCard;
use SpeedPuzzling\Web\Query\GetPlayerStatistics;
use SpeedPuzzling\Web\Query\GetPlayersWithPendingPredictions;
use SpeedPuzzling\Web\Query\GetPuzzleSolvers;
use SpeedPuzzling\Web\Query\GetRanking;
use SpeedPuzzling\Web\Query\GetRecentActivity;
use SpeedPuzzling\Web\Query\GetResultPhotoCounts;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Query\GetSolveTimeDistribution;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Query\GetStatistics;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeCandidates;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\RecentActivityItem;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\Community\CommunityStatsCalculator;
use SpeedPuzzling\Web\Services\Insights\InsightsProfileRecalculator;
use SpeedPuzzling\Web\Services\ParticipantImport\SiteSnapshotReader;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Services\PuzzlesSorter;
use SpeedPuzzling\Web\Services\PuzzleStatisticsCalculator;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeClassifier;
use SpeedPuzzling\Web\Services\Xp\XpChainRecomputer;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\TeamComposition;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\PopularWindow;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\SolvingTimeDeletedVia;
use SpeedPuzzling\Web\Query\GetYearRecapCommunityFacts;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Imported event results nobody has claimed yet - team times without a tracker (docs/features/event-results-import/README.md,
 * trackerless-audit.md) - with two anonymous teams of four on one puzzle: every page that lists times of the puzzle, the
 * round, the team and the event shows them as two results, the statistics count them, the global boards and the Hub's
 * feed leave them out until claimed (D4), and no background job trips over the missing tracker.
 * TrackerlessTimeQueryCoverageTest keeps every reader of puzzle_solving_time decided.
 */
final class TrackerlessTimeCanaryTest extends WebTestCase
{
    use ComparisonSeeding;
    use InteractsWithLiveComponents;
    use PopularPuzzlesSeeding;
    use TimesBoardSnapshotSwitch;
    use TrackerlessTimeSeeding;
    use UnfinishedResultSeeding;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_01;
    private const string PALS = 'Puzzle Pals';
    private const string CREW = 'Corner Crew';
    private const string JANE = 'Jane Doe';
    private const string JOHN = 'John Roe';
    private const string KIM = 'Kim Out-of-Time';
    private const string LONE = 'Lone Wolf';
    private const string SOLO_EVENT_SLUG = 'maple-street-solo-night';
    private const string RELAY = 'Relay Rockets';
    private const string RELAY_SECOND_PUZZLE = PuzzleFixture::PUZZLE_1000_02;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    /**
     * Reactions (docs/features/home-feed/phase-3-reactions-share.md): an imported result has no tracker, so nobody to
     * applaud - no reactions row on its result detail, and a react POST on it writes nothing
     */
    public function testAnImportedResultHasNoReactions(): void
    {
        [$pals] = $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $detail = $this->page('/en/result/' . $pals->id->toString());
        self::assertStringContainsString(self::PALS, $detail, 'The imported result is not shown - no canary.');
        self::assertStringNotContainsString('rx-row', $detail);

        $this->browser->request('POST', '/en/result/' . $pals->id->toString() . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(404);
        self::assertEquals(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM result_reaction WHERE solving_time_id = :id', ['id' => $pals->id->toString()]));
    }

    /**
     * Comments (docs/features/home-feed/phase-4-comments.md): an imported result has no tracker - nobody to talk to,
     * nobody to notify - so no thread on its result detail, and a comment POST on it writes nothing
     */
    public function testAnImportedResultHasNoComments(): void
    {
        [$pals] = $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $detail = $this->page('/en/result/' . $pals->id->toString());
        self::assertStringContainsString(self::PALS, $detail, 'The imported result is not shown - no canary.');
        self::assertStringNotContainsString('rc-thread', $detail);

        $this->browser->request('POST', '/en/result/' . $pals->id->toString() . '/comments', ['_token' => 'csrf-token', 'text' => 'Hello'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(404);
        self::assertEquals(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM result_comment WHERE solving_time_id = :id', ['id' => $pals->id->toString()]));
    }

    /**
     * The lists' applause + comments control (docs/features/home-feed/phase-3-reactions-share.md "Everywhere"): an
     * imported result's leaderboard row carries none (no tracker - GetReactableResult::sqlReactable()), while the
     * tracked rows of the same board do
     */
    public function testAnImportedResultsLeaderboardRowHasNoSocialControl(): void
    {
        [$pals, $crew] = $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->page('/en/puzzle/' . self::PUZZLE);

        $teams = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => self::PUZZLE,
            'piecesCount' => 1000,
            'category' => 'group',
        ], $this->browser);
        $teams->setRouteLocale('en');
        $html = $teams->render()->toString();
        self::assertStringContainsString(self::PALS, $html, 'The imported results are not on the board - no canary.');

        foreach ([$pals, $crew] as $result) {
            self::assertStringNotContainsString('sc-lb-' . $result->id->toString(), $html, 'An imported result carries the applause + comments control.');
            self::assertStringNotContainsString('rx-' . $result->id->toString(), $html);
        }

        // ... nor among the rows a tap brings there (PuzzleTimesRowsController): the slower of the two stands after the first
        $rows = PuzzleTimesOnScreen::rowsAfterTheFirst($this->browser, self::PUZZLE, 'group');
        self::assertMatchesRegularExpression('/' . self::PALS . '|' . self::CREW . '/', $rows, 'No imported result in the added rows - no canary.');

        foreach ([$pals, $crew] as $result) {
            self::assertStringNotContainsString('sc-lb-' . $result->id->toString(), $rows);
            self::assertStringNotContainsString('rx-' . $result->id->toString(), $rows);
        }

        $solo = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => 500, 'category' => 'solo'], $this->browser);
        $solo->setRouteLocale('en');
        self::assertStringContainsString('social-compact', $solo->render()->toString(), 'The tracked rows carry no control - no canary.');
    }

    public function testPagesShowEveryAnonymousTeamAsItsOwnResult(): void
    {
        [$pals, $crew] = $this->seed();

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $this->page('/en/puzzle/' . self::PUZZLE);

            $teams = $this->createLiveComponent('PuzzleTimes', [
                'puzzleId' => self::PUZZLE,
                'piecesCount' => 1000,
                'category' => 'group',
            ], $this->browser);
            $teams->setRouteLocale('en');
            $html = $teams->render()->toString();
            self::assertStringContainsString(self::PALS, $html);
            self::assertStringContainsString(self::CREW, $html);
            self::assertStringContainsString('4 puzzlers', $html);
            self::assertSame(2, substr_count($html, 'data-testid="anonymous-team"'), 'Two anonymous teams are two rows.');

            $round = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
            self::assertStringContainsString(self::PALS, $round);
            self::assertStringContainsString(self::CREW, $round);
            self::assertSame(2, substr_count($round, 'data-testid="anonymous-team"'), 'Two anonymous teams are two results.');

            $detail = $this->page('/en/result/' . $pals->id->toString());
            self::assertStringContainsString(self::PALS, $detail);
            self::assertStringContainsString('4 puzzlers', $detail);

            $team = $this->page('/en/teams/' . $this->teamIdOf($crew));
            self::assertStringContainsString(self::CREW, $team);
            self::assertStringContainsString('Team of 4', $team);
            $event = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG);
            self::assertStringContainsString(self::TRACKERLESS_EVENT_NAME, $event);

            // One round with results: the event page shows its whole table (detail-pages.md "Results on the event
            // page") - the same two anonymous teams as the round page, ranked as the organizer's results
            self::assertStringContainsString('data-event-results-inline', $event);
            self::assertStringContainsString(self::PALS, $event);
            self::assertStringContainsString(self::CREW, $event);
            self::assertSame(2, substr_count($event, 'data-testid="anonymous-team"'), 'Two anonymous teams are two results on the event page too.');
            self::assertSame(substr_count($round, 'data-round-result-rank'), substr_count($event, 'data-round-result-rank'));
        }
    }

    /**
     * "This was my team" is offered on the event page's inline results exactly as on the round page
     */
    public function testTheEventPageOffersTheSameClaimButtonsAsTheRoundPage(): void
    {
        $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $round = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
        $event = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG);

        self::assertGreaterThan(0, substr_count($round, 'data-testid="event-result-claim-button"'));
        self::assertSame(substr_count($round, 'data-testid="event-result-claim-button"'), substr_count($event, 'data-testid="event-result-claim-button"'));
    }

    /**
     * Once somebody claimed a spot (docs/features/event-results-import/README.md "Display"): the claimer by name and the
     * rest as "+3" - on the puzzle page, the round's results and the result detail; the untouched team as before.
     */
    public function testAPartlyClaimedResultShowsItsClaimerAndTheRest(): void
    {
        [$pals] = $this->seed();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $teams = $this->createLiveComponent('PuzzleTimes', [
                'puzzleId' => self::PUZZLE,
                'piecesCount' => 1000,
                'category' => 'group',
            ], $this->browser);
            $teams->setRouteLocale('en');
            $html = $teams->render()->toString();
            self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $html);
            self::assertSame(1, substr_count($html, 'data-testid="anonymous-more"'));
            self::assertStringContainsString('>+3</span>', $html);
            self::assertSame(1, substr_count($html, 'data-testid="anonymous-team"'), 'The other team nobody claimed');

            // The team keeps its name next to whoever claimed it - never just "Ann +3" (Sarah Does Puzzles, 2026-12-05)
            self::assertStringContainsString(self::PALS, $html);

            $round = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
            self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $round);
            self::assertStringContainsString('>+3</span>', $round);
            self::assertSame(1, substr_count($round, 'data-round-team-name'), 'The claimed team shows its name; the unclaimed one says it in its own cell');
            self::assertStringContainsString(self::PALS, $round);

            $detail = $this->page('/en/result/' . $pals->id->toString());
            self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $detail);
            self::assertStringContainsString('>+3</span>', $detail);
            self::assertStringContainsString(self::PALS, $detail);
        }
    }

    /**
     * The name a team had at the event is the organizer's (EventTeamName): a later name of the people's pair/team - a
     * rename, or the team a full claim merges the result into - never replaces it on the event's results.
     */
    public function testAClaimedTeamKeepsTheNameItHadAtTheEvent(): void
    {
        [$pals] = $this->seed();
        // What the import writes for every team: the sheet's row with its name
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new EventImportedResult(Uuid::uuid7(), $this->trackerlessSheetTab(), SearchText::fold(self::PALS), $pals, self::PALS));
        $entityManager->flush();

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));

        $entityManager->clear();
        $claimed = $entityManager->find(PuzzleSolvingTime::class, $pals->id);
        self::assertNotNull($claimed);
        $bus->dispatch(new RenamePuzzlingTeam($this->teamIdOf($claimed), PlayerFixture::PLAYER_WITH_FAVORITES, 'Our New Name'));

        $round = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
        self::assertStringContainsString(self::PALS, $round);
        self::assertStringNotContainsString('Our New Name', $round);

        $detail = $this->page('/en/result/' . $pals->id->toString());
        self::assertStringContainsString(self::PALS, $detail);
    }

    /**
     * The puzzle's card (docs/features/puzzle-card.md): the imported teams count among the solves, their times are nobody's own
     * and no team is named. Whoever claimed a spot sees the time as their team's best - the unclaimed rest is no name
     */
    public function testThePuzzlesCardCountsThemAndGivesTheTimeToItsClaimerOnly(): void
    {
        $claimer = PlayerFixture::PLAYER_WITH_FAVORITES;
        $puzzle = $this->seedPuzzle(1000, 'Card canary', $this->seedManufacturer('Card canary brand'));
        $round = $this->seedTrackerlessEvent($puzzle);
        $pals = $this->seedTrackerlessTime($round, $puzzle, self::PALS, 3600);
        $this->seedTrackerlessTime($round, $puzzle, self::CREW, 3000);
        self::getContainer()->get(RecalculatePuzzleStatisticsOnSolvingTimeChange::class)(new PuzzleSolved($pals->id, Uuid::fromString($puzzle)));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $solved = function () use ($puzzle): string {
            $card = $this->browser->request('GET', '/en/puzzle-card/' . $puzzle, server: ['HTTP_TURBO_FRAME' => 'puzzle-card']);
            self::assertResponseIsSuccessful();

            return trim($card->filter('.puzzle-card-numbers dd')->last()->text());
        };
        $box = fn (): Crawler => $this->browser->getCrawler()->filter('.puzzle-card-box');

        TestingLogin::asPlayer($this->browser, $claimer);
        self::assertSame('2×', $solved(), 'Two imported teams are two solves.');
        self::assertStringContainsString('Not solved yet', $box()->text(), 'An imported time is nobody\'s own before it is claimed.');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($pals->id->toString(), $claimer));

        $solved();
        self::assertSame('team_best', $box()->attr('data-lead'));
        self::assertSame('01:00:00', trim($box()->filter('.puzzle-card-box-time')->text()));
        self::assertSame('solved 1×', mb_strtolower(trim($box()->filter('.puzzle-card-box-with')->text())), 'Nobody has a name yet: none is made up for them.');
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::PALS, $content);
        self::assertStringNotContainsString(self::CREW, $content);
        self::assertStringNotContainsString(TeamComposition::ANONYMOUS_PREFIX, $content);

        // A second one claimed: named, the two others counted
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_WITH_STRIPE));
        $solved();
        self::assertSame('with ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' +2 · solved 1×', preg_replace('/[\s\x{A0}]+/u', ' ', trim($box()->filter('.puzzle-card-box-with')->text())));
    }

    /**
     * The claimer's profile (docs/features/event-results-import/README.md "Display"): the result lists the claimer and
     * "+3" for the unclaimed rest - never an empty or "#" name - and counts all four people (4× PPM), in the results
     * list and in the profile's recent activity.
     */
    public function testAPartlyClaimedResultOnTheClaimersProfileShowsTheRestAsPlusN(): void
    {
        [$pals] = $this->seed();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            foreach (['/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES, '/en/player-results/' . PlayerFixture::PLAYER_WITH_FAVORITES . '?category=group', '/en/player-result-rows/' . PlayerFixture::PLAYER_WITH_FAVORITES . '?category=group&offset=0'] as $url) {
                self::assertStringContainsString($pals->id->toString(), $this->page($url), "No canary: {$url} does not show the claimed result.");
            }

            $solved = $this->createLiveComponent('PlayerSolvedPuzzles', [
                'playerId' => PlayerFixture::PLAYER_WITH_FAVORITES,
                'category' => 'group',
            ], $this->browser);
            $solved->setRouteLocale('en');
            $html = $solved->render()->toString();
            $row = $this->rowOf($html, $pals->id->toString());
            self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $row);
            self::assertSame(1, substr_count($row, 'data-testid="anonymous-more"'));
            self::assertStringContainsString('>+3</span>', $row);
            self::assertStringContainsString('4×', $row);
            self::assertStringNotContainsString('>#</span>', $row);

            $activity = $this->createLiveComponent('RecentActivity', [
                'playerId' => PlayerFixture::PLAYER_WITH_FAVORITES,
                'isOnProfile' => true,
                'showLimit' => 50,
            ], $this->browser);
            $activity->setRouteLocale('en');
            $row = $this->rowOf($activity->render()->toString(), $pals->id->toString());
            self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $row);
            self::assertStringContainsString('>+3</span>', $row);
            self::assertStringNotContainsString('>#</span>', $row);
        }
    }

    /**
     * An imported team that did not finish within the limit (docs/features/competitions-management/unfinished-results-plan.md):
     * a bottom row of the puzzle page with its name, "4 puzzlers" and "This was my team" like a ranked imported row, its
     * own row on the round's results and in the result detail - each anonymous team its own row.
     */
    public function testAnUnfinishedImportedTeamIsItsOwnBottomRowAndKeepsItsClaimButton(): void
    {
        $round = $this->seedTrackerlessEvent(self::PUZZLE);
        $this->seedTrackerlessTime($round, self::PUZZLE, self::PALS, 4000);
        $crew = $this->seedUnfinishedImportedTeam($round, self::PUZZLE, self::CREW, 812);
        $this->seedUnfinishedImportedTeam($round, self::PUZZLE, 'Edge Pieces', 640);

        foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $teams = $this->createLiveComponent('PuzzleTimes', [
                'puzzleId' => self::PUZZLE,
                'piecesCount' => 1000,
                'category' => 'group',
            ], $this->browser);
            $teams->setRouteLocale('en');
            $html = $teams->render()->toString();
            self::assertSame(2, substr_count($html, 'data-testid="unfinished-row"'), 'Two anonymous unfinished teams are two bottom rows.');
            self::assertStringContainsString(self::CREW, $html);
            self::assertStringContainsString('Edge Pieces', $html);
            self::assertStringContainsString('812 / 1', $html);
            self::assertSame(3, substr_count($html, 'data-testid="anonymous-team"'));
            // A guest never gets the claim button; a signed-in player gets it on the ranked row and both bottom rows
            self::assertSame($viewer === null ? 0 : 3, substr_count($html, 'data-testid="event-result-claim-button"'));

            $roundPage = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
            self::assertStringContainsString(self::CREW, $roundPage);
            self::assertStringContainsString('812 / 1', $roundPage);

            $detail = $this->page('/en/result/' . $crew->id->toString());
            self::assertStringContainsString(self::CREW, $detail);
            self::assertStringContainsString('812 / 1', $detail);
        }
    }

    /**
     * What the event results import writes since step 3 (PuzzleSolvingTime::importedFromEvent(unfinished:)) - nobody's,
     * no time - through every page, then claimed and released like a ranked team
     * (docs/features/event-results-import/README.md "Unfinished results (D9)").
     */
    public function testAnUnfinishedTeamTheImportWroteIsShownClaimedAndReleased(): void
    {
        $round = $this->seedTrackerlessEvent(self::PUZZLE);
        $outOfTime = $this->seedTrackerlessTime($round, self::PUZZLE, self::CREW, 0, piecesPlaced: 412);
        $timeId = $outOfTime->id->toString();
        $teamId = $this->teamIdOf($outOfTime);

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $teams = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => self::PUZZLE, 'piecesCount' => 1000, 'category' => 'group'], $this->browser);
            $teams->setRouteLocale('en');
            self::assertStringContainsString('412 / 1', $teams->render()->toString());

            self::assertStringContainsString('412 / 1', $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG));
            self::assertStringContainsString('412 / 1', $this->page('/en/result/' . $timeId));
            self::assertStringContainsString(self::CREW, $this->page('/en/teams/' . $teamId));
            self::assertStringContainsString(self::TRACKERLESS_EVENT_NAME, $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG));
            if ($viewer !== null) {
                self::assertStringContainsString('412 / 1', $this->page('/en/event-result/' . $timeId . '/claim'));
            }
        }

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_WITH_FAVORITES));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertStringContainsString('412 / 1', $this->page('/en/player-results/' . PlayerFixture::PLAYER_WITH_FAVORITES . '?category=group'));
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $this->page('/en/result/' . $timeId));
        self::assertStringContainsString('412 / 1', $this->page('/en/event-result/' . $timeId . '/remove-from-profile'));

        $bus->dispatch(new ReleaseEventResultSlot($timeId, PlayerFixture::PLAYER_WITH_FAVORITES));

        $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT player_id, seconds_to_solve, pieces_placed, seconds_spent FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertSame(['player_id' => null, 'seconds_to_solve' => null, 'pieces_placed' => 412, 'seconds_spent' => 5400], $row);
    }

    /**
     * The analytics studio (docs/features/competitions-management/analytics-studio.md §2.6-2.7): a pair's result without a
     * tracker (an imported event result, its people claimed into the pair) is the line-up's history and each member's
     * pair history - the group's result, read through puzzling_team_id, never through the tracker. The Puzzle Sharks of
     * the "Results Cup" (Anna = PLAYER_ADMIN, Ben linked to PLAYER_WITH_FAVORITES here) on PUZZLE_2000.
     */
    public function testTheAnalyticsStudioCountsAPairsResultWithoutATracker(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $members = [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES];
        $database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => OfficialResultsFixture::PARTICIPANT_BEN]);
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement(
            'INSERT INTO puzzling_team (id, composition_key, size, created_at) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ')',
            ['id' => $teamId, 'key' => TeamComposition::keyFromMemberKeys(array_map('strtolower', $members))],
        );
        foreach ($members as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, position) VALUES (:id, :team, :key, :player, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => strtolower($playerId), 'player' => $playerId, 'position' => $position],
            );
        }
        $database->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, suspicious, puzzling_team_id, puzzling_type, puzzlers_count, created_via)
             VALUES (:id, NULL, :puzzle, 7777, TIMESTAMP '2026-09-01 10:00:00', TIMESTAMP '2026-09-01 10:00:00', true, false, false, :team, 'duo', 2, 'event_import')",
            ['id' => Uuid::uuid7()->toString(), 'puzzle' => PuzzleFixture::PUZZLE_2000, 'team' => $teamId],
        );
        $cache = self::getContainer()->get('analytics_studio_cache');
        $cache->clear();
        $slot = $database->fetchOne('SELECT id FROM competition_round_puzzle WHERE round_id = :round', ['round' => OfficialResultsFixture::ROUND_PAIRS]);
        self::assertIsString($slot);
        $slot = strtolower($slot);

        $this->browser->request('GET', '/analytics-studio/' . OfficialResultsFixture::ROUND_PAIRS . '/analytics');
        self::assertResponseIsSuccessful();
        /** @var array{entrants: array<string, array{lineup: array{perPuzzle: array<string, array{solves: int, bestSeconds: null|int}>}, members: list<array{perPuzzle: array<string, array{asGroup: null|array{solves: int, bestSeconds: null|int}}>}>}>} $analytics */
        $analytics = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $sharks = $analytics['entrants'][OfficialResultsFixture::TEAM_SHARKS];

        self::assertSame(['solves' => 1, 'bestSeconds' => 7777], array_intersect_key($sharks['lineup']['perPuzzle'][$slot], ['solves' => 1, 'bestSeconds' => 1]));
        self::assertSame(['solves' => 1, 'bestSeconds' => 7777], $sharks['members'][0]['perPuzzle'][$slot]['asGroup']);
        self::assertSame(['solves' => 1, 'bestSeconds' => 7777], $sharks['members'][1]['perPuzzle'][$slot]['asGroup']);
    }

    public function testThePuzzleLeaderboardKeepsTwoAnonymousTeamsApart(): void
    {
        [$pals, $crew] = $this->seed();

        $rows = self::getContainer()->get(GetPuzzleSolvers::class)->teamByPuzzleId(self::PUZZLE);
        $ours = array_values(array_filter($rows, fn ($row): bool => in_array($row->timeId, self::idsOf($pals, $crew), true)));
        self::assertCount(2, $ours);
        self::assertNull($ours[0]->addedByPlayerId);
        self::assertSame(self::CREW, $ours[0]->teamName);

        $grouped = self::getContainer()->get(PuzzlesSorter::class)->groupPlayers($ours);
        self::assertCount(2, $grouped, 'Two anonymous teams of four are two results, not one.');
    }

    /**
     * docs/features/result-photos.md phase 3: an imported result is never counted by the photos link nor in its grid (no photos of its
     * own; ResultPhotosVisibility leaves `event_import` out) - even when its row says "shown", and its leaderboard row has
     * no camera
     */
    public function testThePuzzlesPhotosLeaveThemOut(): void
    {
        [$pals] = $this->seed();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/imported/team-cover.jpg' WHERE id = :id", ['id' => $pals->id->toString()]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => $pals->id->toString()]);

        self::assertSame(0, self::getContainer()->get(GetSharedResultPhotos::class)->summaryOfPuzzle(self::PUZZLE)->count);
        self::assertSame([], self::getContainer()->get(GetSharedResultPhotos::class)->ofPuzzle(self::PUZZLE, 30));

        $page = $this->page('/en/puzzle/' . self::PUZZLE);
        self::assertStringNotContainsString('data-testid="result-photos-link"', $page);
        self::assertStringNotContainsString('team-cover.jpg', $this->page('/en/puzzle/' . self::PUZZLE . '/photos'));
        self::assertSame([], self::getContainer()->get(GetResultPhotoCounts::class)->visibleTo([$pals->id->toString()]), 'An imported result has no camera');
        self::assertStringNotContainsString('data-testid="result-photos-count"', $page);
        // The event's Photos page (docs/features/galleries.md §3.3, E1)
        self::assertStringNotContainsString('team-cover.jpg', $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/photos'));
    }

    public function testStatisticsCountThem(): void
    {
        $statistics = self::getContainer()->get(GetStatistics::class);
        $calculator = self::getContainer()->get(PuzzleStatisticsCalculator::class);
        $distribution = self::getContainer()->get(GetSolveTimeDistribution::class);

        $before = $statistics->globally();
        $puzzleBefore = $calculator->calculateForPuzzle(Uuid::fromString(self::PUZZLE));
        $teamsBefore = $distribution->byPiecesCounts([1000], PuzzlingType::Team)[1000] ?? null;

        $this->seed();

        $after = $statistics->globally();
        self::assertSame($before->solvedPuzzlesCount + 2, $after->solvedPuzzlesCount);
        self::assertSame($before->totalSeconds + 3600 + 3000, $after->totalSeconds);
        self::assertSame($before->totalPieces + 2000, $after->totalPieces);

        $puzzleAfter = $calculator->calculateForPuzzle(Uuid::fromString(self::PUZZLE));
        self::assertSame($puzzleBefore->totalCount + 2, $puzzleAfter->totalCount);
        self::assertSame(0, $puzzleBefore->teamCount);
        self::assertSame(2, $puzzleAfter->teamCount);
        self::assertSame(3000, $puzzleAfter->fastestTimeTeam);
        self::assertSame(3600, $puzzleAfter->slowestTimeTeam);
        // Two teams, two best times - not one group of "nobody" with the faster one
        self::assertSame(3300, $puzzleAfter->averageTimeTeam);
        self::assertSame(3300, $puzzleAfter->medianTimeTeam);

        // The tracked results of the puzzle count exactly as before
        foreach (['soloCount', 'fastestTimeSolo', 'averageTimeSolo', 'medianTimeSolo', 'slowestTimeSolo', 'duoCount', 'fastestTimeDuo', 'averageTimeDuo', 'medianTimeDuo', 'slowestTimeDuo', 'averageTimeFirstAttempt', 'fastestTimeFirstAttempt'] as $field) {
            self::assertSame($puzzleBefore->{$field}, $puzzleAfter->{$field}, $field);
        }

        $teamsAfter = $distribution->byPiecesCounts([1000], PuzzlingType::Team)[1000] ?? null;
        self::assertNotNull($teamsAfter);
        self::assertSame(($teamsBefore->playersCount ?? 0) + 2, $teamsAfter->playersCount, 'Each anonymous team is one solver.');
    }

    /**
     * The puzzle database's "popular now" view (docs/features/puzzle-overview/popular-puzzles.md "Ranking rules"): each
     * result without a tracker is one player - two anonymous teams and two single people make 4, the single person who
     * ran out of time none (unfinished). Solved 20 days ago, they rank in the month, not the week.
     */
    public function testThePopularViewCountsEachOneAsAPlayer(): void
    {
        self::quietFixtures();
        $this->seed();
        $this->seedSolo();
        self::clearPopularCache();
        $popular = self::getContainer()->get(PopularPuzzles::class);

        try {
            $players = [];
            foreach ([PopularWindow::Week, PopularWindow::Month] as $window) {
                foreach ($popular->list($window)->entries as $entry) {
                    if ($entry->puzzle->puzzleId === self::PUZZLE) {
                        $players[$window->value] = $entry->players;
                    }
                }
            }

            self::assertSame(['month' => 4], $players);
        } finally {
            self::clearPopularCache();
        }
    }

    public function testGlobalBoardsLeaveThemOutWithTheSharedSnapshot(): void
    {
        $this->useTheSharedBoardSnapshot();
        $this->testGlobalBoardsAndTheHubFeedLeaveThemOutUntilClaimed();
    }

    public function testGlobalBoardsAndTheHubFeedLeaveThemOutUntilClaimed(): void
    {
        [$pals, $crew] = $this->seed();
        $pairRound = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1000_02, 'Maple Street Pairs Night', 'maple-street-pairs-night', RoundCategory::Duo);
        $pair = $this->seedTrackerlessTime($pairRound, PuzzleFixture::PUZZLE_1000_02, 'Edge Twins', 1500, size: 2);
        $ours = [...self::idsOf($pals, $crew), $pair->id->toString()];

        $groups = self::getContainer()->get(GetFastestGroups::class)->perPiecesCount(1000, 10000, null);
        $pairs = self::getContainer()->get(GetFastestPairs::class)->perPiecesCount(1000, 10000, null);
        $boardIds = array_map(static fn (SolvedPuzzle $row): string => $row->timeId, [...$groups, ...$pairs]);
        self::assertSame([], array_values(array_intersect($ours, $boardIds)));

        // The rows the full board's "Show more" / gap row add: the board's statement cut to positions (window(range:))
        $range = ['from' => 1, 'to' => 10000];
        $added = [
            ...self::getContainer()->get(GetFastestGroups::class)->window(1000, null, 1, range: $range)->rows,
            ...self::getContainer()->get(GetFastestPairs::class)->window(1000, null, 1, range: $range)->rows,
        ];
        self::assertNotSame([], $added);
        self::assertSame([], array_values(array_intersect($ours, array_map(static fn (SolvedPuzzle $row): string => $row->timeId, $added))));

        // ... and as the endpoint answers them (a guest's "Show more" from the first row on)
        foreach (['pairs', 'groups'] as $type) {
            $this->browser->request('GET', "/en/ladder-rows/{$type}/1000", ['step' => 'more', 'limit' => 1, 'total' => 10000], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
            $answer = (string) $this->browser->getResponse()->getContent();
            self::assertContains($this->browser->getResponse()->getStatusCode(), [200, 204], $type);

            foreach ($ours as $timeId) {
                self::assertStringNotContainsString($timeId, $answer, "{$type}: an anonymous result in the rows the board adds.");
            }
        }

        $feed = self::getContainer()->get(GetRecentActivity::class)->latest(10000);
        $feedIds = array_map(static fn (RecentActivityItem $item): string => $item->id, $feed);
        self::assertNotSame([], $feedIds);
        self::assertSame([], array_values(array_intersect($ours, $feedIds)));
    }

    public function testBackgroundJobsSkipThem(): void
    {
        [$pals, $crew] = $this->seed();
        $container = self::getContainer();

        // The suspicious time scan: never a candidate, the run goes through
        $candidates = $container->get(GetSuspiciousTimeCandidates::class)->batches(SuspiciousTimeClassifier::VERSION, TestClock::now()->modify('-1 year'), 1000, self::PUZZLE);
        foreach ($candidates as $batch) {
            foreach ($batch as $candidate) {
                self::assertNotContains($candidate->timeId, self::idsOf($pals, $crew));
            }
        }
        $container->get(MessageBusInterface::class)->dispatch(new DetectSuspiciousTimes(onlyPuzzleId: self::PUZZLE));

        $container->get(PuzzleIntelligenceRecalculator::class)->recalculate();

        $xp = $container->get(XpChainRecomputer::class);
        $xp->awardForNewSolve($pals->id->toString());
        $xp->rebuildChainForEditedSolve($pals->id->toString());

        self::assertNull($container->get(GetSolvingTimePrediction::class)->resultForTime($pals->id->toString()));

        // A linked participant makes the sheet read who has results in the event's rounds
        $entityManager = $container->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player);
        $participant = new CompetitionParticipant(Uuid::uuid7(), 'Regular Puzzler', 'cz', $pals->competition ?? throw new \LogicException());
        $participant->connect($player, TestClock::now());
        $entityManager->persist($participant);
        $entityManager->flush();

        $competitionId = $participant->competition->id->toString();
        $container->get(GetParticipantsSheetState::class)->forCompetition($competitionId, PlayerFixture::PLAYER_REGULAR);

        $snapshot = $container->get(SiteSnapshotReader::class)->read($competitionId, [PlayerFixture::PLAYER_REGULAR], 'v1');
        self::assertArrayNotHasKey('', $snapshot->results);

        $container->get(CommunityStatsCalculator::class)->recalculate(TestClock::now());
    }

    /**
     * The Community page (docs/features/home-feed/phase-1-community.md): the world's facts count each imported result
     * from the result row, Most active credits the member who claimed one - never an anonymous team by its name.
     */
    public function testTheCommunityPageCountsThemAndCreditsTheirClaimer(): void
    {
        $calculator = self::getContainer()->get(CommunityStatsCalculator::class);
        $calculator->recalculate(TestClock::now());
        $before = $this->worldMonthPuzzles();

        [$pals] = $this->seed();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));
        $calculator->recalculate(TestClock::now());

        self::assertSame($before + 2, $this->worldMonthPuzzles(), 'Both imported teams count in the world, each once');

        $world = $this->page('/en/puzzlers');
        $country = $this->page('/en/puzzlers?scope=de&period=all_time');

        foreach ([$world, $country] as $html) {
            $mostActive = (new Crawler($html))->filter('.community-most-active');
            self::assertCount(1, $mostActive);
            self::assertStringNotContainsString(self::PALS, $mostActive->html());
            self::assertStringNotContainsString(self::CREW, $mostActive->html());
        }

        $claimer = (new Crawler($country))->filter('#community-most-active-all_time');
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $claimer->html(), 'The claimer is credited in their country');
    }

    private function worldMonthPuzzles(): int
    {
        $sentence = (new Crawler($this->page('/en/puzzlers')))->filter('#fact-month-puzzles .visually-hidden');
        self::assertCount(1, $sentence);
        self::assertSame(1, preg_match('/^(\d+) puzzles? finished/', trim($sentence->text()), $match));

        return (int) $match[1];
    }

    public function testDeletingOneBuriesItWithoutAPlayer(): void
    {
        [$pals] = $this->seed();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $timeId = $pals->id->toString();

        self::getContainer()->get(PuzzleSolvingTimeRepository::class)->delete($pals, SolvingTimeDeletedVia::Web);
        $entityManager->flush();

        $connection = $entityManager->getConnection();
        self::assertFalse($connection->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertSame([['player_id' => null]], $connection->fetchAllAssociative('SELECT player_id FROM solving_time_graveyard WHERE solving_time_id = :id', ['id' => $timeId]));
        self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM solving_time_tombstone WHERE solving_time_id = :id', ['id' => $timeId]));
    }

    /**
     * A single person nobody has claimed (solo-and-relays.md §1): on the puzzle's solo tab, the round's results and the
     * result detail by the sheet's name - each their own row, "This was me" for a signed-in viewer, no "1 puzzler" -
     * an unfinished one as a bottom row; at a team event ranked with the teams.
     */
    public function testPagesShowEverySinglePersonAsTheirOwnResult(): void
    {
        [$jane, , $kim] = $this->seedSolo();
        $teamRound = $this->seedTrackerlessEvent(self::PUZZLE);
        $this->seedTrackerlessTime($teamRound, self::PUZZLE, self::PALS, 3600);
        $lone = $this->seedTrackerlessSoloTime($teamRound, self::PUZZLE, self::LONE, 3500);

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $this->page('/en/puzzle/' . self::PUZZLE);

            $solo = $this->createLiveComponent('PuzzleTimes', [
                'puzzleId' => self::PUZZLE,
                'piecesCount' => 1000,
                'category' => 'solo',
            ], $this->browser);
            $solo->setRouteLocale('en');
            $html = $solo->render()->toString();
            foreach ([self::JANE, self::JOHN, self::KIM, self::LONE] as $name) {
                self::assertStringContainsString($name, $html);
            }
            self::assertSame(4, substr_count($html, 'data-testid="anonymous-team"'), 'Every single person is their own row.');
            self::assertSame(1, substr_count($html, 'data-testid="unfinished-row"'));
            self::assertStringNotContainsString('1 puzzler', $html);
            self::assertSame($viewer === null ? 0 : 4, substr_count($html, 'This was me'));

            $round = $this->page('/en/events/' . self::SOLO_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
            self::assertStringContainsString(self::JANE, $round);
            self::assertStringContainsString(self::JOHN, $round);
            self::assertStringContainsString('700 / 1', $round);
            self::assertSame(3, substr_count($round, 'data-testid="anonymous-team"'));

            $teams = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
            self::assertStringContainsString(self::LONE, $teams);
            self::assertStringContainsString(self::PALS, $teams);

            $detail = $this->page('/en/result/' . $jane->id->toString());
            self::assertStringContainsString(self::JANE, $detail);
            self::assertStringNotContainsString('1 puzzler', $detail);
            self::assertStringContainsString(self::LONE, $this->page('/en/result/' . $lone->id->toString()));
            self::assertStringContainsString('700 / 1', $this->page('/en/result/' . $kim->id->toString()));

            if ($viewer !== null) {
                $claim = $this->page('/en/event-result/' . $jane->id->toString() . '/claim');
                self::assertStringContainsString('Yes, this was me', $claim);
                self::assertStringContainsString('Nobody has claimed this result yet.', $claim);
            }
        }
    }

    /**
     * Claimed, a single person's result is the claimer's ordinary solo result (still the event's: "Remove from my
     * profile", never Edit); released, it is the sheet's name again.
     */
    public function testASinglePersonIsClaimedShownAndReleased(): void
    {
        [$jane] = $this->seedSolo();
        $janeId = $jane->id->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);

        // Their only result of the puzzle: Results show one attempt, the best
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :claimer AND puzzle_id = :puzzle', ['claimer' => PlayerFixture::PLAYER_WITH_FAVORITES, 'puzzle' => self::PUZZLE]);
        $bus->dispatch(new ClaimEventResultSlot($janeId, PlayerFixture::PLAYER_WITH_FAVORITES));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $solo = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => self::PUZZLE, 'piecesCount' => 1000, 'category' => 'solo'], $this->browser);
        $solo->setRouteLocale('en');
        $html = $solo->render()->toString();
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $html);
        self::assertSame(2, substr_count($html, 'data-testid="anonymous-team"'), 'John and Kim stay nobody\'s');
        self::assertStringNotContainsString('/edit-time/' . $janeId, $html);

        $detail = $this->page('/en/result/' . $janeId);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $detail);
        self::assertStringContainsString('data-testid="event-result-release-link"', $detail);
        $profile = $this->page('/en/player-results/' . PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertStringContainsString(self::TRACKERLESS_EVENT_NAME, $profile);
        // Still the event's: the results' ⋯ menu offers "Remove from my profile" (an Edit link elsewhere - the feed - leads
        // there too, EditTimeController)
        self::assertStringContainsString('/en/event-result/' . $janeId . '/remove-from-profile', $profile);
        $this->browser->request('GET', '/en/edit-time/' . $janeId);
        self::assertResponseRedirects('/en/event-result/' . $janeId . '/remove-from-profile');

        // Claimed, it is the claimer's solo result: the backfill predicts it like any other
        $bus->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_WITH_FAVORITES));
        $database = self::getContainer()->get(Connection::class);
        self::assertNotNull($database->fetchOne('SELECT predictable FROM puzzle_solving_time WHERE id = :id', ['id' => $janeId]));

        $bus->dispatch(new ReleaseEventResultSlot($janeId, PlayerFixture::PLAYER_WITH_FAVORITES));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        // Nobody's again - and nobody's prediction: the batch jobs never see a predicted row without a tracker
        self::assertSame(
            ['player_id' => null, 'predictable' => null, 'predicted_seconds' => null],
            $database->fetchAssociative('SELECT player_id, predictable, predicted_seconds FROM puzzle_solving_time WHERE id = :id', ['id' => $janeId]),
        );
        self::getContainer()->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        self::assertNotContains(null, self::getContainer()->get(GetPlayersWithPendingPredictions::class)->all());

        $solo = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => self::PUZZLE, 'piecesCount' => 1000, 'category' => 'solo'], $this->browser);
        $solo->setRouteLocale('en');
        self::assertSame(3, substr_count($solo->render()->toString(), 'data-testid="anonymous-team"'));
        self::assertStringContainsString(self::JANE, $this->page('/en/result/' . $janeId));
    }

    /**
     * "Puzzles you've both solved" on the player card (GetPlayerCard): an imported result is the claimer's while it is claimed
     */
    public function testThePlayerCardCountsASinglePersonsResultOnlyWhileClaimed(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :claimer AND puzzle_id = :puzzle', ['claimer' => PlayerFixture::PLAYER_WITH_FAVORITES, 'puzzle' => self::PUZZLE]);
        [$jane] = $this->seedSolo();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $this->seedTime(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, 5400, TestClock::now()->modify('-3 days'));
        $bothSolved = static fn (): int => self::getContainer()->get(GetPlayerCard::class)
            ->byPlayerId(PlayerFixture::PLAYER_WITH_FAVORITES, withActivity: false, viewerId: PlayerFixture::PLAYER_ADMIN)->bothSolvedCount;
        $before = $bothSolved();

        $bus->dispatch(new ClaimEventResultSlot($jane->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame($before + 1, $bothSolved());

        $bus->dispatch(new ReleaseEventResultSlot($jane->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame($before, $bothSolved());
    }

    public function testStatisticsCountSinglePeopleEachTheirOwn(): void
    {
        $statistics = self::getContainer()->get(GetStatistics::class);
        $calculator = self::getContainer()->get(PuzzleStatisticsCalculator::class);
        $distribution = self::getContainer()->get(GetSolveTimeDistribution::class);

        $before = $statistics->globally();
        $puzzleBefore = $calculator->calculateForPuzzle(Uuid::fromString(self::PUZZLE));
        $soloBefore = $distribution->byPiecesCounts([1000], PuzzlingType::Solo)[1000] ?? null;

        $this->seedSolo();

        $after = $statistics->globally();
        // Two finished, one unfinished: pieces and time spent count, the unfinished one is no solve (D9)
        self::assertSame($before->solvedPuzzlesCount + 2, $after->solvedPuzzlesCount);
        self::assertSame($before->totalSeconds + 700 + 800 + 5400, $after->totalSeconds);
        self::assertSame($before->totalPieces + 2000 + 700, $after->totalPieces);

        $puzzleAfter = $calculator->calculateForPuzzle(Uuid::fromString(self::PUZZLE));
        self::assertSame($puzzleBefore->soloCount + 2, $puzzleAfter->soloCount);
        // Faster than every tracked time of the puzzle: by their own best, each one their own solver
        self::assertSame(700, $puzzleAfter->fastestTimeSolo);

        // Pairs and teams count exactly as before
        foreach (['duoCount', 'fastestTimeDuo', 'averageTimeDuo', 'medianTimeDuo', 'teamCount', 'fastestTimeTeam', 'averageTimeTeam'] as $field) {
            self::assertSame($puzzleBefore->{$field}, $puzzleAfter->{$field}, $field);
        }

        $soloAfter = $distribution->byPiecesCounts([1000], PuzzlingType::Solo)[1000] ?? null;
        self::assertNotNull($soloAfter);
        self::assertSame(($soloBefore->playersCount ?? 0) + 2, $soloAfter->playersCount, 'Each single person is one solver.');
    }

    /**
     * D4: the global solo board, a player's rank on the puzzle and the Hub's feed show a single person only once claimed.
     */
    public function testSoloBoardsRankingsAndTheHubFeedLeaveThemOutUntilClaimed(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $solver = $database->fetchOne("SELECT player_id FROM puzzle_solving_time WHERE puzzle_id = :puzzle AND puzzling_type = 'solo' AND seconds_to_solve IS NOT NULL AND suspicious = false LIMIT 1", ['puzzle' => self::PUZZLE]);
        self::assertIsString($solver);
        $ranking = self::getContainer()->get(GetRanking::class);
        $rankBefore = $ranking->ofPuzzleForPlayer(self::PUZZLE, $solver);
        $ranking->reset();

        $ours = self::idsOf(...$this->seedSolo());

        $rankAfter = $ranking->ofPuzzleForPlayer(self::PUZZLE, $solver);
        self::assertSame($rankBefore?->rank, $rankAfter?->rank);
        self::assertSame($rankBefore?->totalPlayers, $rankAfter?->totalPlayers);

        $board = self::getContainer()->get(GetFastestPlayers::class)->perPiecesCount(1000, 10000, null);
        self::assertSame([], array_values(array_intersect($ours, array_map(static fn (SolvedPuzzle $row): string => $row->timeId, $board))));
        $added = self::getContainer()->get(GetFastestPlayers::class)->window(1000, null, 1, range: ['from' => 1, 'to' => 10000])->rows;
        self::assertNotSame([], $added);
        self::assertSame([], array_values(array_intersect($ours, array_map(static fn (SolvedPuzzle $row): string => $row->timeId, $added))), 'The rows the full board adds.');

        $feed = self::getContainer()->get(GetRecentActivity::class)->latest(10000);
        self::assertSame([], array_values(array_intersect($ours, array_map(static fn (RecentActivityItem $item): string => $item->id, $feed))));
    }

    public function testBackgroundJobsSkipSinglePeople(): void
    {
        [$jane] = $this->seedSolo();
        $container = self::getContainer();
        $ours = [$jane->id->toString()];

        foreach ($container->get(GetSuspiciousTimeCandidates::class)->batches(SuspiciousTimeClassifier::VERSION, TestClock::now()->modify('-1 year'), 1000, self::PUZZLE) as $batch) {
            foreach ($batch as $candidate) {
                self::assertNotContains($candidate->timeId, $ours);
            }
        }
        $container->get(MessageBusInterface::class)->dispatch(new DetectSuspiciousTimes(onlyPuzzleId: self::PUZZLE));

        // Insights (baselines, skill, difficulty, derived metrics, rating), predictions, insights profiles and snapshots
        $container->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        self::assertNotContains(null, $container->get(GetPlayersWithPendingPredictions::class)->all());
        $container->get(InsightsProfileRecalculator::class)->recalculate(TestClock::now());
        $container->get(MessageBusInterface::class)->dispatch(new SnapshotPlayerInsights());

        $xp = $container->get(XpChainRecomputer::class);
        $xp->awardForNewSolve($jane->id->toString());
        $xp->rebuildChainForEditedSolve($jane->id->toString());
        self::assertNull($container->get(GetSolvingTimePrediction::class)->resultForTime($jane->id->toString()));

        $container->get(CommunityStatsCalculator::class)->recalculate(TestClock::now());
    }

    /**
     * A relay team (solo-and-relays.md §2): the round page ranks it by its total, one row; the puzzles' own pages - the
     * tabs, the counts under them, the result detail - never show it, nor its statistics on the puzzle.
     */
    public function testARelayIsOnTheRoundPageAndOffThePuzzlesPages(): void
    {
        $puzzleStatistics = self::getContainer()->get(PuzzleStatisticsCalculator::class);
        $statisticsBefore = [
            $puzzleStatistics->calculateForPuzzle(Uuid::fromString(self::PUZZLE)),
            $puzzleStatistics->calculateForPuzzle(Uuid::fromString(self::RELAY_SECOND_PUZZLE)),
        ];

        [$first] = $this->seedRelay();

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $round = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
            self::assertStringContainsString('data-round-relay', $round);
            self::assertSame(1, substr_count($round, self::RELAY), 'One row for the relay team');
            self::assertStringContainsString('01:23:45', $round);

            foreach ([self::PUZZLE, self::RELAY_SECOND_PUZZLE] as $puzzleId) {
                self::assertStringNotContainsString(self::RELAY, $this->page('/en/puzzle/' . $puzzleId));

                $teams = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => $puzzleId, 'piecesCount' => 1000, 'category' => 'group'], $this->browser);
                $teams->setRouteLocale('en');
                self::assertStringNotContainsString(self::RELAY, $teams->render()->toString());
            }

            // The result detail is the puzzle's: every link reaching a relay result leads to its round instead
            $roundUrl = '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG;
            $this->browser->request('GET', '/en/result/' . $first->id->toString());
            self::assertResponseRedirects($roundUrl);
            $this->browser->request('GET', '/en/result/' . $first->id->toString(), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
            self::assertResponseIsSuccessful();
            $modal = (string) $this->browser->getResponse()->getContent();
            self::assertStringContainsString('data-testid="relay-result-modal"', $modal);
            self::assertStringContainsString($roundUrl, $modal);
        }

        self::assertEquals($statisticsBefore, [
            $puzzleStatistics->calculateForPuzzle(Uuid::fromString(self::PUZZLE)),
            $puzzleStatistics->calculateForPuzzle(Uuid::fromString(self::RELAY_SECOND_PUZZLE)),
        ]);
    }

    /**
     * Both puzzles count for the team like any team result - solved, their pieces - and the time spent counts the total
     * once (each result its share).
     */
    public function testStatisticsCountARelaysPuzzlesAndItsTotalOnce(): void
    {
        $statistics = self::getContainer()->get(GetStatistics::class);
        $before = $statistics->globally();

        $this->seedRelay();

        $after = $statistics->globally();
        self::assertSame($before->solvedPuzzlesCount + 2, $after->solvedPuzzlesCount);
        self::assertSame($before->totalSeconds + 5025, $after->totalSeconds);
        self::assertSame($before->totalPieces + 2000, $after->totalPieces);
    }

    /**
     * "This was my team" on the relay claims both results; the claimer's profile shows them as two linked results
     * ("Relay", the total, linked to the round); "Remove from my profile" takes both off again.
     */
    public function testARelayIsClaimedShownOnTheProfileAndReleased(): void
    {
        [$first, $second] = $this->seedRelay();
        $firstId = min($first->id->toString(), $second->id->toString());
        $bus = self::getContainer()->get(MessageBusInterface::class);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $claim = $this->page('/en/event-result/' . $second->id->toString() . '/claim');
        self::assertStringContainsString('data-testid="event-result-relay"', $claim);
        self::assertStringContainsString('total 01:23:45', $claim);
        self::assertStringNotContainsString('name="first_try"', $claim, 'No first try of a relay');

        $statisticsBefore = self::getContainer()->get(GetPlayerStatistics::class)->team(PlayerFixture::PLAYER_WITH_FAVORITES);

        // The form's full-page POST (no modal): the success leads to the result detail, which leads to the round
        // Stateless CSRF: the double-submit token and a same-origin request (EventResultClaimControllersTest)
        $this->browser->request('POST', '/en/event-result/' . $second->id->toString() . '/claim', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/en/result/' . $firstId);
        $this->browser->followRedirect();
        self::assertResponseRedirects('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
        // The round page shows the flash ("You are on the team Relay Rockets now")
        self::assertStringContainsString(self::RELAY, (string) $this->browser->followRedirect()->html());
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        // The claimer's statistics: both puzzles and their pieces, the total once
        $statisticsAfter = self::getContainer()->get(GetPlayerStatistics::class)->team(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame($statisticsBefore->solvedPuzzlesCount + 2, $statisticsAfter->solvedPuzzlesCount);
        self::assertSame($statisticsBefore->totalPieces + 2000, $statisticsAfter->totalPieces);
        self::assertSame($statisticsBefore->totalSeconds + 5025, $statisticsAfter->totalSeconds);

        // Claimed, still off the puzzles' pages - for the claimer too
        foreach ([self::PUZZLE, self::RELAY_SECOND_PUZZLE] as $puzzleId) {
            $teams = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => $puzzleId, 'piecesCount' => 1000, 'category' => 'group'], $this->browser);
            $teams->setRouteLocale('en');
            self::assertStringNotContainsString(self::RELAY, $teams->render()->toString());
            self::assertStringNotContainsString(self::RELAY, $this->page('/en/puzzle/' . $puzzleId));
        }

        $profile = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_WITH_FAVORITES, 'category' => 'group'], $this->browser);
        $profile->setRouteLocale('en');
        $html = $profile->render()->toString();
        self::assertSame(2, substr_count($html, 'data-testid="relay-result"'), 'Both puzzles, one relay each');
        self::assertStringContainsString('2 puzzles · total 01:23:45', $html);
        self::assertStringContainsString('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG, $html);

        $round = $this->page('/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $round);

        $bus->dispatch(new ReleaseEventResultSlot($second->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $database = self::getContainer()->get(Connection::class);
        self::assertSame([null, null], $database->fetchFirstColumn('SELECT player_id FROM puzzle_solving_time WHERE relay_result_id = :relay', ['relay' => $first->relayResult?->id->toString()]));

        $profile = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_WITH_FAVORITES, 'category' => 'group'], $this->browser);
        $profile->setRouteLocale('en');
        self::assertStringNotContainsString('data-testid="relay-result"', $profile->render()->toString());
    }

    /**
     * A claimed imported result is the event's (README "Gates" D6): the recent activity - the claimer's profile feed, the
     * Hub's feed and the favorites feed - offers its claimer no Edit and no Delete, only "Remove from my profile", like
     * the profile's results list.
     */
    public function testAClaimedImportedResultInTheRecentActivityOffersOnlyRemoveFromMyProfile(): void
    {
        [$pals] = $this->seed();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        foreach ($this->activityFeeds(PlayerFixture::PLAYER_WITH_FAVORITES) as $prefix => $props) {
            $row = $this->activityRowOf($props, $prefix, $pals->id->toString());
            self::assertStringContainsString('data-testid="event-result-release-link"', $row, $prefix);
            self::assertStringContainsString('/en/event-result/' . $pals->id->toString() . '/remove-from-profile', $row, $prefix);
            self::assertStringNotContainsString('/en/edit-time/', $row, $prefix);
            self::assertStringNotContainsString('/en/delete-time/', $row, $prefix);
        }

        // Somebody else of the feed gets no menu at all
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $row = $this->activityRowOf(['playerId' => PlayerFixture::PLAYER_WITH_FAVORITES, 'isOnProfile' => true, 'showLimit' => 50], 'player', $pals->id->toString());
        self::assertStringNotContainsString('event-result-release-link', $row);
        self::assertStringNotContainsString('/en/edit-time/', $row);
    }

    /**
     * The Android home-screen widget's "Puzzlers I follow" (`/native/widget/me_v1.json`, widget.md "Personal widget")
     * reads the favorites feed but leaves a claimed imported result out: the event's result has no time of the
     * player's own to put on a home screen, and its members are the event's line-up, not the player's team.
     */
    public function testThePersonalWidgetLeavesAClaimedImportedResultOut(): void
    {
        [$pals] = $this->seed();
        $container = self::getContainer();
        $container->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_REGULAR));

        // The newest result of the feed, so only the widget's own rule can leave it out
        $container->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ', finished_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => $pals->id->toString()],
        );

        // Canary: the feed the widget reads has it (PLAYER_WITH_FAVORITES follows PLAYER_REGULAR)
        $feedIds = array_map(static fn (RecentActivityItem $item): string => $item->id, $container->get(GetRecentActivity::class)->ofPlayerFavorites(15, PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertContains($pals->id->toString(), $feedIds, 'No canary: the favorites feed does not list the claimed result.');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $userId = $container->get(Connection::class)->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::assertIsString($userId);
        $account = $container->get(\SpeedPuzzling\Web\Repository\UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($account);
        $token = $container->get(\SpeedPuzzling\Web\Services\Native\NativeWidgetToken::class)->issue($account);
        $this->browser->restart();

        $this->browser->request('GET', '/native/widget/me_v1.json', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::PALS, $content);
        self::assertStringNotContainsString('"seconds":3600', $content);
    }

    /**
     * A claimed relay result in the recent activity (solo-and-relays.md §2): "Relay · 2 puzzles · total", linked to the
     * event's round - never "Relax" - and its claimer can only remove it from their profile.
     */
    public function testAClaimedRelayInTheRecentActivityIsARelayLinkedToItsRound(): void
    {
        [$first, $second] = $this->seedRelay();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimEventResultSlot($first->id->toString(), PlayerFixture::PLAYER_WITH_FAVORITES));

        $roundUrl = '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG;

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        foreach ($this->activityFeeds(PlayerFixture::PLAYER_WITH_FAVORITES) as $prefix => $props) {
            foreach ([$first, $second] as $result) {
                $row = $this->activityRowOf($props, $prefix, $result->id->toString());
                self::assertStringContainsString('data-testid="relay-result"', $row, $prefix);
                self::assertStringContainsString('2 puzzles · total 01:23:45', $row, $prefix);
                self::assertStringContainsString('href="' . $roundUrl . '"', $row, $prefix);
                self::assertStringNotContainsString('Relax', $row, $prefix);
                self::assertStringNotContainsString('/en/result/', $row, $prefix);
                self::assertStringContainsString('data-testid="event-result-release-link"', $row, $prefix);
                self::assertStringNotContainsString('/en/edit-time/', $row, $prefix);
                self::assertStringNotContainsString('/en/delete-time/', $row, $prefix);
            }
        }

        // API v1: no time of its own, the relay's total in relay_total_seconds (additive) - never a relax solve
        PatTestHelper::addBearerToken($this->browser, PatTestHelper::createToken($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES));
        $this->browser->request('GET', '/api/v1/me/results?type=team');
        self::assertResponseIsSuccessful();
        /** @var array{results: list<array<string, mixed>>} $response */
        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $byId = array_column($response['results'], null, 'time_id');
        foreach ([$first, $second] as $result) {
            self::assertArrayHasKey($result->id->toString(), $byId);
            self::assertNull($byId[$result->id->toString()]['time_seconds']);
            self::assertSame(5025, $byId[$result->id->toString()]['relay_total_seconds']);
        }
    }

    /**
     * The team page (docs/features/pairs-and-teams/README.md) lists a relay team's results as "Relay · total" - never as
     * relax - linked to the result detail, which leads a relay result to the event's round.
     */
    public function testARelayOnTheTeamPageIsARelay(): void
    {
        [$first] = $this->seedRelay();

        $team = $this->page('/en/teams/' . $this->teamIdOf($first));
        self::assertSame(2, substr_count($team, 'data-testid="relay-result"'));
        self::assertStringContainsString('2 puzzles · total 01:23:45', $team);
        self::assertStringContainsString('href="/en/result/' . $first->id->toString() . '"', $team);
        self::assertStringNotContainsString('>Relax<', $team);
    }

    /**
     * The feeds of the RecentActivity component a claimer sees their own result in: their profile and the Hub (the
     * favorites feed lists other players' results - same template, same item)
     *
     * @return array<string, array<string, mixed>> by row id prefix
     */
    private function activityFeeds(string $playerId): array
    {
        return [
            'player' => ['playerId' => $playerId, 'isOnProfile' => true, 'showLimit' => 50],
            'all' => ['limit' => 500],
        ];
    }

    /**
     * @param array<string, mixed> $props
     */
    private function activityRowOf(array $props, string $prefix, string $timeId): string
    {
        $activity = $this->createLiveComponent('RecentActivity', $props, $this->browser);
        $activity->setRouteLocale('en');
        $html = $activity->render()->toString();

        $start = strpos($html, 'id="activity-' . $prefix . '-' . $timeId . '"');
        self::assertNotFalse($start, 'The result is in the feed ' . $prefix);
        $start = strrpos(substr($html, 0, $start), '<tr');
        self::assertNotFalse($start);
        $end = strpos($html, '</tr>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /**
     * A relay of two puzzles (this test's puzzle and RELAY_SECOND_PUZZLE) in the teams round: Relay Rockets, four
     * people, 1:23:45 in total - the import's shape
     *
     * @return non-empty-list<PuzzleSolvingTime>
     */
    private function seedRelay(): array
    {
        $round = $this->seedTrackerlessEvent(self::PUZZLE, secondPuzzleId: self::RELAY_SECOND_PUZZLE);

        return $this->seedTrackerlessRelay($round, [self::PUZZLE, self::RELAY_SECOND_PUZZLE], self::RELAY, 5025);
    }

    /**
     * A Solo event (Jane 11:40, John 13:20, Kim out of time with 700 pieces) on the puzzle - the import's shape
     *
     * @return array{PuzzleSolvingTime, PuzzleSolvingTime, PuzzleSolvingTime}
     */
    private function seedSolo(): array
    {
        $round = $this->seedTrackerlessEvent(self::PUZZLE, self::TRACKERLESS_EVENT_NAME, self::SOLO_EVENT_SLUG, RoundCategory::Solo);

        return [
            $this->seedTrackerlessSoloTime($round, self::PUZZLE, self::JANE, 700),
            $this->seedTrackerlessSoloTime($round, self::PUZZLE, self::JOHN, 800),
            $this->seedTrackerlessSoloTime($round, self::PUZZLE, self::KIM, 0, piecesPlaced: 700),
        ];
    }

    /**
     * Two anonymous teams of four in the round: Puzzle Pals 1:00:00, Corner Crew 50:00
     *
     * @return array{PuzzleSolvingTime, PuzzleSolvingTime}
     */
    private function seed(): array
    {
        $round = $this->seedTrackerlessEvent(self::PUZZLE);

        return [
            $this->seedTrackerlessTime($round, self::PUZZLE, self::PALS, 3600),
            $this->seedTrackerlessTime($round, self::PUZZLE, self::CREW, 3000),
        ];
    }

    /**
     * @return list<string>
     */
    private static function idsOf(PuzzleSolvingTime ...$times): array
    {
        return array_values(array_map(static fn (PuzzleSolvingTime $time): string => $time->id->toString(), $times));
    }

    private function teamIdOf(PuzzleSolvingTime $time): string
    {
        self::assertNotNull($time->puzzlingTeam);

        return $time->puzzlingTeam->id->toString();
    }

    /**
     * The table row (<tr>…</tr>) holding the link to the result's detail.
     */
    private function rowOf(string $html, string $timeId): string
    {
        $link = strpos($html, '/en/result/' . $timeId);
        self::assertNotFalse($link, 'The result is listed');
        $start = strrpos(substr($html, 0, $link), '<tr');
        self::assertNotFalse($start);
        $end = strpos($html, '</tr>', $link);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    private function page(string $url): string
    {
        $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame(200, $url);

        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * Puzzled 2026, the story page (docs/features/puzzled-2026.md): the community's pieces of the year are counted from
     * the results themselves - an imported result without a tracker counts like any other, and no anonymous team is
     * named anywhere in the story
     */
    public function testThePuzzledStoryCountsTheirPieces(): void
    {
        $before = YearRecapSeeding::at(self::getContainer()->get(GetYearRecapCommunityFacts::class)->forYear(2026), 'totals', 'pieces');
        self::assertIsInt($before);

        $this->seed();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();

        self::assertSame((string) ($before + 2000), $crawler->filter('[data-testid="puzzled-slide-community"] .pz-odo [data-count]')->attr('data-count'));
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::PALS, $content);
        self::assertStringNotContainsString(self::CREW, $content);
    }

    /**
     * Puzzled 2026, the opt-in public page (docs/features/puzzled-2026.md "The public page"): a guest watching the
     * admin's page gets the same community count - an imported result without a tracker counted, no anonymous team
     * named
     */
    public function testThePuzzledPublicPageCountsTheirPieces(): void
    {
        $before = YearRecapSeeding::at(self::getContainer()->get(GetYearRecapCommunityFacts::class)->forYear(2026), 'totals', 'pieces');
        self::assertIsInt($before);

        $this->seed();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player_year_recap SET public_page_enabled = true WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);

        // While dark the public pages are an admin's only: the admin watches their own page as a visitor does
        $crawler = $this->browser->request('GET', '/en/puzzled/2026/admin');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-public-bar"]'));
        self::assertSame((string) ($before + 2000), $crawler->filter('[data-testid="puzzled-slide-community"] .pz-odo [data-count]')->attr('data-count'));
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::PALS, $content);
        self::assertStringNotContainsString(self::CREW, $content);
    }
}
