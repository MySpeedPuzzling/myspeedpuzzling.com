<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Events\EventResultSlotClaimed;
use SpeedPuzzling\Web\Message\ClaimEventResultSlot;
use SpeedPuzzling\Web\MessageHandler\NotifyWhenEventResultSlotClaimed;
use SpeedPuzzling\Web\Services\EventResultsImport\EventResultClaimMark;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TrackerlessTimeSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "This was my team", "Remove from my profile" and "Not on our team" over the web
 * (docs/features/event-results-import/README.md "Claiming a spot", "Gates"): the buttons only for whom they are, the
 * modals, a success closes the modal and refreshes the page, a refusal answers 422 in the modal, a failed CSRF check
 * changes nothing, the edit and delete links of an imported result lead to the release, the notifications render.
 */
final class EventResultClaimControllersTest extends WebTestCase
{
    use TrackerlessTimeSeeding;

    private const string SAME_ORIGIN = 'http://localhost';
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;
    private const array MODAL = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html', 'HTTP_ORIGIN' => self::SAME_ORIGIN];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheButtonIsOfferedOnlyToASignedInPlayerWithoutASpotInTheRound(): void
    {
        [$pals] = $this->seed();
        $roundUrl = '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG;

        $this->browser->request('GET', $roundUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-testid="event-result-claim-button"]'), 'Guests get no button');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $roundUrl);
        self::assertCount(2, $this->browser->getCrawler()->filter('[data-testid="event-result-claim-button"]'));

        $this->bus()->dispatch(new ClaimEventResultSlot($pals->id->toString(), PlayerFixture::PLAYER_REGULAR));

        // One spot per round: neither team is offered any more
        $this->browser->request('GET', $roundUrl);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-testid="event-result-claim-button"]'));
        // Partly claimed: the claimer and "+3"
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, (string) $this->browser->getResponse()->getContent());
        self::assertSame('+3', trim($this->browser->getCrawler()->filter('[data-testid="anonymous-more"]')->text()));

        // Somebody else still gets it on the team with a spot left
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', $roundUrl);
        self::assertCount(2, $this->browser->getCrawler()->filter('[data-testid="event-result-claim-button"]'));
    }

    public function testTheClaimModalShowsTheResultAndTheFirstTryQuestion(): void
    {
        [$pals] = $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/event-result/' . $pals->id->toString() . '/claim', server: self::MODAL);

        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-frame id="modal-frame">', $content);
        self::assertStringContainsString('Puzzle Pals', $content);
        self::assertStringContainsString(self::TRACKERLESS_EVENT_NAME, $content);
        self::assertCount(1, $crawler->filter('[data-testid="event-result-claim-form"]'));
        self::assertCount(1, $crawler->filter('input[name="first_try"]'));
        $this->assertTheFootSends($crawler, 'event-result-claim-form');
        self::assertCount(0, $crawler->filter('[data-testid="event-result-same-result"]'), 'No own result near the event day - no question');
    }

    public function testTheClaimModalOfAnUnfinishedTeamShowsItsPiecesPlaced(): void
    {
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_500_02);
        $outOfTime = $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_500_02, 'Out of Time', 0, piecesPlaced: 412);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/event-result/' . $outOfTime->id->toString() . '/claim', server: self::MODAL);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('412 / 500 pcs', $crawler->filter('[data-testid="event-result-summary"] [data-testid="unfinished-result"]')->text());
    }

    public function testAClaimFromTheModalClosesItAndRefreshesThePage(): void
    {
        [$pals] = $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/en/event-result/' . $pals->id->toString() . '/claim', ['_token' => 'csrf-token', 'first_try' => '1'], server: self::MODAL);

        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', $content);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->trackerOf($pals));

        // Theirs already: nothing to send, so no foot
        $crawler = $this->browser->request('GET', '/en/event-result/' . $pals->id->toString() . '/claim', server: self::MODAL);
        self::assertCount(1, $crawler->filter('.modal-body [data-testid="event-result-already-yours"]'));
        self::assertCount(0, $crawler->filter('.modal-footer'));
        self::assertTrue($this->database()->fetchOne('SELECT first_attempt FROM puzzle_solving_time WHERE id = :id', ['id' => $pals->id->toString()]));
    }

    public function testAClaimWithoutTheModalLeadsToTheResult(): void
    {
        [$pals] = $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/en/event-result/' . $pals->id->toString() . '/claim', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN]);

        self::assertResponseRedirects('/en/result/' . $pals->id->toString(), 303);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->trackerOf($pals));
    }

    public function testARefusedClaimIsAnsweredInTheModalWith422(): void
    {
        [$pals] = $this->seed();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player);
        $player->blockEventClaims(TestClock::now());
        $entityManager->flush();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('POST', '/en/event-result/' . $pals->id->toString() . '/claim', ['_token' => 'csrf-token'], server: self::MODAL);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('<turbo-frame id="modal-frame">', (string) $this->browser->getResponse()->getContent());
        self::assertStringContainsString('can no longer claim', $crawler->filter('[data-testid="event-result-claim-error"]')->text());
        self::assertNull($this->trackerOf($pals));
    }

    public function testAFailedCsrfCheckChangesNothing(): void
    {
        [$pals] = $this->seed();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/en/event-result/' . $pals->id->toString() . '/claim', ['_token' => 'csrf-token'], server: [
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_SEC_FETCH_SITE' => 'cross-site',
            'HTTP_ORIGIN' => 'https://evil.example',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->trackerOf($pals));
    }

    public function testAGuestIsSentToSignIn(): void
    {
        [$pals] = $this->seed();

        $this->browser->request('GET', '/en/event-result/' . $pals->id->toString() . '/claim');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    public function testAnOrdinaryResultHasNoClaimPage(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $this->browser->request('GET', '/en/event-result/' . PuzzleSolvingTimeFixture::TIME_12 . '/claim');

        self::assertResponseStatusCodeSame(404);
    }

    public function testPairsAndTeamsCountsTheUnclaimedSpotsInTheTeamAndShowsNobodyWithoutAName(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        self::assertSame('4 puzzlers', $this->membersOfPuzzlePals());

        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ', +2', $this->membersOfPuzzlePals());

        // A new time of a team that is not whole would be saved smaller: no "Add time" on the card or on the team's page,
        // and an old address of it opens the form with nobody filled in - each of them is there for a whole team
        $teamId = $this->database()->fetchOne('SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsString($teamId);
        self::assertSame([false, false, 0], $this->newTimeOf($teamId));
        // Renamed away, the heading says who is known and how many more
        $this->database()->executeStatement('UPDATE puzzling_team SET name = NULL WHERE id = :id', ['id' => $teamId]);
        self::assertStringEndsWith(', +2', trim($this->browser->request('GET', '/en/teams/' . $teamId)->filter('h1')->text()));

        $this->database()->executeStatement("UPDATE puzzling_team_member SET guest_name = 'Guest ' || position, member_key = 'g:guest ' || position WHERE team_id = :id AND player_id IS NULL", ['id' => $teamId]);
        self::assertSame([true, true, 3], $this->newTimeOf($teamId));
        $this->database()->executeStatement("UPDATE puzzling_team_member SET guest_name = NULL, member_key = 'a:' || position WHERE team_id = :id AND player_id IS NULL", ['id' => $teamId]);

        // Nobody to rename or link among those without an account
        $guests = $this->browser->request('GET', '/en/pairs-and-teams?show=guests');
        self::assertResponseIsSuccessful();
        self::assertNotContains('', $guests->filter('[data-testid="guest-name"]')->each(static fn (Crawler $name): string => trim($name->text())));
        self::assertCount(0, $guests->filter('[data-guest-key^="a:"]'));
    }

    /**
     * The people nobody has claimed yet have no name and no code: the add form's picker offers none of them (it would put
     * an empty place into its sentences and save a smaller team), while the result keeps their spots - no edit reaches it
     */
    public function testTheUnclaimedSpotsAreNobodyToPickAndTheResultKeepsThem(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));
        $snapshot = $this->database()->fetchOne('SELECT team::text FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/my-co-puzzlers.json');
        self::assertResponseIsSuccessful();
        /** @var array{teams: list<array{name: null|string, members: list<string>}>, people: list<array{key: string, label: string}>} $payload */
        $payload = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertNotContains('', array_map(trim(...), array_column($payload['people'], 'label')));
        // The picker sees by the three keys it knows nobody for that the team is not whole
        $members = array_column($payload['teams'], 'members', 'name')['Puzzle Pals'] ?? [];
        self::assertCount(3, $members);
        self::assertSame([], array_intersect($members, array_column($payload['people'], 'key')));

        // Saving is refused before anything is read from the form, the spots stay as they were
        $this->browser->request('POST', '/en/edit-time/' . $timeId, ['group_players' => []]);
        self::assertResponseRedirects();
        self::assertStringContainsString($timeId, (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame($snapshot, $this->database()->fetchOne('SELECT team::text FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertSame(3, $this->anonymousCount($timeId));
    }

    public function testEditAndDeleteOfAnImportedResultLeadToRemoveFromMyProfile(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/edit-time/' . $timeId);
        self::assertResponseRedirects('/en/event-result/' . $timeId . '/remove-from-profile');

        $this->browser->request('POST', '/en/delete-time/' . $timeId);
        self::assertResponseRedirects('/en/event-result/' . $timeId . '/remove-from-profile');
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->trackerOf($pals), 'Nothing was deleted');

        // The result detail offers no edit button, only the release
        $crawler = $this->browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href*="/edit-time/' . $timeId . '"]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-result-release-link"]'));
    }

    public function testRemoveFromMyProfile(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/event-result/' . $timeId . '/remove-from-profile', server: self::MODAL);
        self::assertResponseIsSuccessful();
        $this->assertTheFootSends($crawler, 'event-result-release-form');

        $this->browser->request('POST', '/en/event-result/' . $timeId . '/remove-from-profile', ['_token' => 'csrf-token'], server: self::MODAL);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $this->browser->getResponse()->getContent());
        self::assertNull($this->trackerOf($pals));

        // Not theirs any more - nothing to release
        $this->browser->request('GET', '/en/event-result/' . $timeId . '/remove-from-profile', server: self::MODAL);
        self::assertResponseStatusCodeSame(404);
    }

    public function testNotOnOurTeamAndTheNotificationsOfBothSides(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_WITH_FAVORITES));
        // The claim's notification is async - run it
        self::getContainer()->get(NotifyWhenEventResultSlotClaimed::class)(new EventResultSlotClaimed($pals->id, Uuid::fromString(PlayerFixture::PLAYER_WITH_FAVORITES)));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ' joined Puzzle Pals at ' . self::TRACKERLESS_EVENT_NAME,
            $this->browser->getCrawler()->filter('[data-testid="event-result-notification"]')->text(),
        );

        $crawler = $this->browser->request('GET', '/en/result/' . $timeId);
        $link = $crawler->filter('[data-testid="event-result-remove-link"]');
        self::assertCount(1, $link, 'Next to the other claimer');
        self::assertSame($this->removeUrl($timeId, PlayerFixture::PLAYER_WITH_FAVORITES), $link->attr('href'));

        $this->browser->request('POST', (string) $link->attr('href'), ['_token' => 'csrf-token', 'reason' => 'Not at the event'], server: self::MODAL);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $this->browser->getResponse()->getContent());
        self::assertSame(
            'removed',
            $this->database()->fetchOne("SELECT action FROM result_claim_log WHERE solving_time_id = :id AND player_id = :player AND action = 'removed'", ['id' => $timeId, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES]),
        );

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', '/en/notifications');
        $text = $this->browser->getCrawler()->filter('[data-testid="event-result-notification"]')->text();
        self::assertStringContainsString('Your spot in Puzzle Pals at ' . self::TRACKERLESS_EVENT_NAME . ' was removed', $text);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $text, 'Never by whom');
    }

    /**
     * The page of a claim's removal is there for whom may remove it only - opened and sent, by its true address
     */
    public function testAStrangerGetsNoRemoveLinkAndNoSuchPage(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/result/' . $timeId);
        self::assertCount(0, $crawler->filter('[data-testid="event-result-remove-link"]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-result-claim-button"]'));

        $url = $this->removeUrl($timeId, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', $url, server: self::MODAL);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', $url, ['_token' => 'csrf-token'], server: self::MODAL);
        self::assertResponseStatusCodeSame(404);
        // With or without the form's token
        $this->browser->request('POST', $url, server: self::MODAL);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->trackerOf($pals));
    }

    /**
     * An address names one claim of one result: none by a player, none of another result, and the claimer's own is
     * "Remove from my profile"
     */
    public function testOnlyTheAddressOfTheClaimOpensItsRemoval(): void
    {
        [$pals, $crew] = $this->seed();
        $timeId = $pals->id->toString();
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->browser->request('GET', $this->removeUrl($timeId, PlayerFixture::PLAYER_REGULAR));
        self::assertResponseIsSuccessful();

        foreach (
            [
            '/en/event-result/' . $timeId . '/not-on-our-team/' . PlayerFixture::PLAYER_REGULAR,
            str_replace($crew->id->toString(), $timeId, $this->removeUrl($crew->id->toString(), PlayerFixture::PLAYER_REGULAR)),
            $this->removeUrl($timeId, PlayerFixture::PLAYER_WITH_STRIPE),
            ] as $url
        ) {
            foreach (['GET', 'POST'] as $method) {
                $this->browser->request($method, $url, $method === 'POST' ? ['_token' => 'csrf-token'] : [], server: self::MODAL);
                self::assertResponseStatusCodeSame(404, $method . ' ' . $url);
            }
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $this->removeUrl($timeId, PlayerFixture::PLAYER_REGULAR));
        self::assertResponseStatusCodeSame(404);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->trackerOf($pals));
    }

    /**
     * A relay team's claim is one for all its results (solo-and-relays.md §2) - the address of each of them opens it
     */
    public function testARelayTeamsClaimIsRemovedThroughAnyOfItsResults(): void
    {
        $round = $this->seedTrackerlessEvent(self::PUZZLE, secondPuzzleId: PuzzleFixture::PUZZLE_1500_02);
        [$first, $second] = $this->seedTrackerlessRelay($round, [self::PUZZLE, PuzzleFixture::PUZZLE_1500_02], 'Relay Rockets', 5025, size: 3);
        $this->bus()->dispatch(new ClaimEventResultSlot($first->id->toString(), PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $link = $this->browser->request('GET', '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG)
            ->filter('[data-testid="round-result-organizer-menu"] [data-testid="event-result-remove-link"]');
        self::assertCount(1, $link);
        $urls = array_map(fn (PuzzleSolvingTime $time): string => $this->removeUrl($time->id->toString(), PlayerFixture::PLAYER_REGULAR), [$first, $second]);
        self::assertContains($link->attr('href'), $urls);

        foreach ($urls as $url) {
            $action = $this->browser->request('GET', $url, server: self::MODAL)->filter('[data-testid="event-result-remove-form"]')->attr('action');
            self::assertContains($action, $urls);
        }

        $this->browser->request('POST', $urls[1], ['_token' => 'csrf-token'], server: self::MODAL);
        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->anonymousCount($first->id->toString()));
    }

    /**
     * A block between the viewer and somebody already in a result, either way: no "This was my team" on that result, and a
     * claim sent anyway is refused with words that never tell a block exists.
     */
    public function testABlockBetweenTheViewerAndAClaimerHidesTheButtonAndRefusesNeutrally(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $roundUrl = '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG;
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));

        // The claimer blocks the viewer - the viewer still sees the claimer, but only the other team is offered
        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', $roundUrl);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-testid="event-result-claim-button"]'));

        $crawler = $this->browser->request('POST', '/en/event-result/' . $timeId . '/claim', ['_token' => 'csrf-token'], server: self::MODAL);
        self::assertResponseStatusCodeSame(422);
        $error = $crawler->filter('[data-testid="event-result-claim-error"]')->text();
        self::assertStringNotContainsStringIgnoringCase('block', $error);
        self::assertStringContainsString('organizer', $error);
        self::assertSame(3, $this->anonymousCount($timeId));
    }

    /**
     * "Not on our team" in the ⋯ menu of a result row on the round's results - for the event's team (here its creator)
     * and admins, next to every claimer; nobody else gets the menu.
     */
    public function testTheOrganizerRemovesAClaimFromTheRoundResults(): void
    {
        [$pals] = $this->seed();
        $timeId = $pals->id->toString();
        $roundUrl = '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG;
        $this->bus()->dispatch(new ClaimEventResultSlot($timeId, PlayerFixture::PLAYER_REGULAR));
        $this->database()->executeStatement('UPDATE competition SET added_by_player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'id' => $pals->competition?->id->toString()]);

        $this->browser->request('GET', $roundUrl);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-testid="round-result-organizer-menu"]'), 'Guests get no menu');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', $roundUrl);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-testid="round-result-organizer-menu"]'), 'Nor a stranger');

        // The claimer themselves: their own spot is "Remove from my profile", not here
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $roundUrl);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-testid="round-result-organizer-menu"]'));

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $organizer) {
            TestingLogin::asPlayer($this->browser, $organizer);
            $crawler = $this->browser->request('GET', $roundUrl);
            self::assertCount(1, $crawler->filter('[data-testid="round-result-organizer-menu"]'), 'Only the row with a claimer');
            $link = $crawler->filter('[data-testid="round-result-organizer-menu"] [data-testid="event-result-remove-link"]');
            self::assertCount(1, $link);
            self::assertSame($this->removeUrl($timeId, PlayerFixture::PLAYER_REGULAR), $link->attr('href'));
            self::assertSame('modal-frame', $link->attr('data-turbo-frame'));
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $url = $this->removeUrl($timeId, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', $url, server: self::MODAL);
        self::assertResponseIsSuccessful();
        self::assertSame($url, $crawler->filter('[data-testid="event-result-remove-form"]')->attr('action'));
        self::assertCount(1, $crawler->filter('textarea[name="reason"]'));
        $this->assertTheFootSends($crawler, 'event-result-remove-form');

        $this->browser->request('POST', $url, ['_token' => 'csrf-token', 'reason' => 'Not on the sheet'], server: self::MODAL);
        self::assertResponseIsSuccessful();
        self::assertNull($this->trackerOf($pals));
        self::assertSame(4, $this->anonymousCount($timeId));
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
            $this->seedTrackerlessTime($round, self::PUZZLE, 'Puzzle Pals', 3600),
            $this->seedTrackerlessTime($round, self::PUZZLE, 'Corner Crew', 3000),
        ];
    }

    private function membersOfPuzzlePals(): string
    {
        $crawler = $this->browser->request('GET', '/en/pairs-and-teams?show=teams');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('.pairs-and-teams-card')->reduce(static fn (Crawler $card): bool => trim($card->filter('[data-testid="team-title"]')->text()) === 'Puzzle Pals');
        self::assertCount(1, $card);

        return trim($card->filter('[data-testid="team-members"]')->text());
    }

    /**
     * @return array{bool, bool, int} "Add time" on the card, on the team's page, and how many people its address fills in
     */
    private function newTimeOf(string $teamId): array
    {
        $address = '/puzzle-add?team=' . $teamId;
        $card = $this->browser->request('GET', '/en/pairs-and-teams?show=teams')->filter('.pairs-and-teams-card[data-team-id="' . $teamId . '"]');
        self::assertCount(1, $card);
        $page = $this->browser->request('GET', '/en/teams/' . $teamId);
        self::assertResponseIsSuccessful();
        $form = $this->browser->request('GET', '/en' . $address);
        self::assertResponseIsSuccessful();

        return [
            $card->filter('a[href$="' . $address . '"]')->count() === 1,
            $page->filter('a[href$="' . $address . '"]')->count() >= 1,
            $form->filter('input[name="group_players[]"]')->count(),
        ];
    }

    /** The window is as high as what is in it, and its button, outside the form, sends the form of its body */
    private function assertTheFootSends(Crawler $crawler, string $form): void
    {
        self::assertCount(1, $crawler->filter('[data-modal-scrollable]:not([data-modal-sheet])'));
        self::assertSame(
            $crawler->filter('.modal-body [data-testid="' . $form . '"]')->attr('id'),
            $crawler->filter('.modal-footer button[type="submit"]')->attr('form'),
        );
        self::assertCount(1, $crawler->filter('button[type="submit"]'), 'Not once more under the text');
    }

    private function removeUrl(string $timeId, string $playerId): string
    {
        return '/en/event-result/' . $timeId . '/not-on-our-team/' . self::getContainer()->get(EventResultClaimMark::class)->of($timeId, $playerId);
    }

    private function trackerOf(PuzzleSolvingTime $time): null|string
    {
        $tracker = $this->database()->fetchOne('SELECT player_id FROM puzzle_solving_time WHERE id = :id', ['id' => $time->id->toString()]);

        return is_string($tracker) ? $tracker : null;
    }

    private function anonymousCount(string $timeId): int
    {
        $count = $this->database()->fetchOne(
            "SELECT COUNT(*) FROM puzzle_solving_time pst, json_array_elements(pst.team -> 'puzzlers') AS slot(puzzler) WHERE pst.id = :id AND slot.puzzler ->> 'anonymous_slot' IS NOT NULL",
            ['id' => $timeId],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
