<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Services\OfficialResultsLiveUpdates;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\CreatesCompetitionDisplays;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Reveal the puzzles" at the stopwatch start, seen from the organiser's pages (docs/features/competitions-management/
 * toolkit/A-round-formats.md §4.3): the checkbox exists only for a round with puzzles waiting for the start and is never
 * ticked in person (with online timing it starts ticked beside "Test start"); ticked it reveals the list confirmed and tells the round's results pages (the reveal push); the public
 * stopwatch topic and state never carry anything of the puzzles; the option on the round puzzles page is the toolkit's.
 */
final class StopwatchRevealPagesTest extends WebTestCase
{
    use CreatesCompetitionDisplays;
    use ReadsRoundAutomaticReveal;

    private const string ROUND = CompetitionApiFixture::ROUND_FUTURE;
    private const string SECRET_NAME = 'Stopwatch Secret Lighthouse';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    public function testAnUntouchedRoundHasNoCheckbox(): void
    {
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-stopwatch-reveal]'));
        self::assertCount(0, $page->filter('[data-stopwatch-reveal-start]'));
        self::assertStringNotContainsString('round-stopwatch-reveal', (string) $this->browser->getResponse()->getContent());
    }

    public function testTheCheckboxIsNeverTickedAndAStartWithoutItRevealsNothing(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);

        self::assertResponseIsSuccessful();
        $checkbox = $page->filter('[data-stopwatch-reveal] input[type="checkbox"]');
        self::assertCount(1, $checkbox);
        self::assertNull($checkbox->attr('checked'));
        // In person it stays unticked on every load - only rounds with online timing start ticked
        self::assertSame('false', $page->filter('[data-round-stopwatch-reveal-preticked-value]')->attr('data-round-stopwatch-reveal-preticked-value'));
        self::assertCount(0, $page->filter('form[data-stopwatch-test-start]'));
        // Nameless until everybody sees it - the page stands on a screen in the hall (ControlRoomSecretPuzzleCanaryTest)
        self::assertStringContainsString('Secret puzzle 4 · 1000 pieces – everywhere on MySpeedPuzzling', $page->filter('[data-stopwatch-reveal]')->text());
        self::assertCount(3, $page->filter('form[data-stopwatch-reveal-start]'), 'Start, Start in 10 s, Start at');

        $this->post('/en/start-round-stopwatch/' . self::ROUND, ['_token' => 'csrf-token']);

        self::assertResponseRedirects('/en/round-stopwatch/' . self::ROUND);
        self::assertNull($this->revealAt($roundPuzzleId));
        // Only the stopwatch's own public update - no reveal push
        self::assertCount(1, self::hub()->getPublishedUpdates());

        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertStringContainsString(': Secret puzzle 4.', $page->filter('[data-stopwatch-reveal-still-hidden]')->text());
    }

    /**
     * A round with online timing (B3 of the February plan, like its control room): the box starts ticked on a page
     * drawn before the start - by its controller (`preticked`), never drawn ticked: the forms post by themselves and
     * only the controller adds the reveal - and "Test start" is a start form of its own (clicked_at) that never
     * carries the reveal (no `data-stopwatch-reveal-start`) and asks first. Drawn during the countdown, nothing is
     * ticked: its hash is of that state.
     */
    public function testAnOnlineRoundsBoxStartsTickedBesideATestStart(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely', reveal_mode = 'stopwatch' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO],
        );
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO);

        self::assertResponseIsSuccessful();
        self::assertNull($page->filter('#round-stopwatch-reveal')->attr('checked'));
        self::assertSame('true', $page->filter('[data-round-stopwatch-reveal-preticked-value]')->attr('data-round-stopwatch-reveal-preticked-value'));
        self::assertStringContainsString('Test start', $page->filter('[data-stopwatch-reveal]')->text());
        $test = $page->filter('form[data-stopwatch-test-start]');
        self::assertCount(1, $test);
        self::assertNull($test->attr('data-stopwatch-reveal-start'));
        self::assertNotNull($test->attr('data-stopwatch-start'), 'the press moment goes with it (clicked_at)');
        self::assertStringEndsWith('/en/round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/schedule', (string) $test->attr('action'));
        self::assertSame('10', $test->filter('input[name="countdown"]')->attr('value'));
        self::assertSame('Test start (the puzzle stays secret)', trim($test->filter('button')->text()));
        self::assertStringContainsString('btn-outline-secondary', (string) $test->filter('button')->attr('class'));
        self::assertStringContainsString('Reset', (string) $test->attr('data-mng-confirm-text'));
        self::assertCount(2, $page->filter('form[data-stopwatch-reveal-start]'), 'Start in 10 s, Start at');

        // Counting down: drawn without the tick
        $connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = :at WHERE id = :id",
            ['at' => TestClock::now()->modify('+1 hour')->format('Y-m-d H:i:s'), 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNull($page->filter('#round-stopwatch-reveal')->attr('checked'));
        self::assertSame('false', $page->filter('[data-round-stopwatch-reveal-preticked-value]')->attr('data-round-stopwatch-reveal-preticked-value'));
    }

    public function testATickedStartRevealsAndPushesWhileThePublicStopwatchCarriesNoPuzzle(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();
        $hash = $this->shownHash();

        $this->post('/en/start-round-stopwatch/' . self::ROUND, ['_token' => 'csrf-token', 'reveal' => '1', 'reveal_hash' => $hash]);

        self::assertResponseRedirects('/en/round-stopwatch/' . self::ROUND);
        self::assertNotNull($this->revealAt($roundPuzzleId));

        $updates = self::hub()->getPublishedUpdates();
        self::assertCount(2, $updates);
        // The public stopwatch topic: the same keys as ever, nothing of the puzzles
        self::assertSame(['/round-stopwatch/' . self::ROUND], $updates[0]->getTopics());
        self::assertFalse($updates[0]->isPrivate());
        $stopwatch = json_decode($updates[0]->getData(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($stopwatch);
        self::assertSame(['roundId', 'status', 'startedAt', 'stoppedAt', 'minutesLimit', 'startedAtMs', 'stoppedAtMs', 'asOfMs', 'stateHash'], array_keys($stopwatch));
        self::assertStringNotContainsString(self::SECRET_NAME, $updates[0]->getData());
        // The reveal push: the round's private results topics fetch the round again
        self::assertSame([OfficialResultsLiveUpdates::topic(self::ROUND), OfficialResultsLiveUpdates::refereesTopic(self::ROUND)], $updates[1]->getTopics());
        self::assertTrue($updates[1]->isPrivate());
        self::assertSame(['type' => 'official_results.refresh', 'roundId' => self::ROUND], json_decode($updates[1]->getData(), true, flags: JSON_THROW_ON_ERROR));

        // The public state endpoint: the same keys, no puzzle
        $this->browser->request('GET', '/round-stopwatch-state/' . self::ROUND);
        $state = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame(['roundId', 'status', 'startedAt', 'stoppedAt', 'minutesLimit', 'startedAtMs', 'stoppedAtMs', 'asOfMs', 'stateHash', 'serverNow', 'serverNowMs'], array_keys($state));
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $this->browser->getResponse()->getContent());

        // Nothing waits any more: no checkbox
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertCount(0, $page->filter('[data-stopwatch-reveal]'));
    }

    /**
     * Competition toolkit D5: the event's displays follow the stopwatch on its public topic, so a plain start tells them
     * nothing more; a start that revealed puzzles also sends their display topic a `puzzles` signal (no puzzle in it).
     */
    public function testATickedStartAlsoTellsTheEventsDisplays(): void
    {
        $this->stopwatchSecret();
        self::createDisplay(CompetitionApiFixture::COMPETITION_API, [['type' => 'timer'], ['type' => 'puzzle']]);
        $hash = $this->shownHash();

        $this->post('/en/start-round-stopwatch/' . self::ROUND, ['_token' => 'csrf-token', 'reveal' => '1', 'reveal_hash' => $hash]);

        self::assertResponseRedirects('/en/round-stopwatch/' . self::ROUND);
        $updates = self::hub()->getPublishedUpdates();
        self::assertCount(3, $updates);
        self::assertSame([OfficialResultsSubscription::displayTopic(CompetitionApiFixture::COMPETITION_API)], $updates[2]->getTopics());
        self::assertTrue($updates[2]->isPrivate());
        self::assertSame(['type' => 'display.signal', 'what' => 'puzzles', 'roundId' => self::ROUND], json_decode($updates[2]->getData(), true, flags: JSON_THROW_ON_ERROR));

        // Stopped: the public stopwatch topic tells the displays, nothing else does
        $this->post('/en/stop-round-stopwatch/' . self::ROUND, ['_token' => 'csrf-token']);
        self::assertCount(1, self::hub()->getPublishedUpdates());
        self::assertSame(['/round-stopwatch/' . self::ROUND], self::hub()->getPublishedUpdates()[0]->getTopics());
    }

    public function testTheControlRoomsStaleListIsAConflict(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();

        $this->post('/en/round-stopwatch/' . self::ROUND . '/schedule', ['_token' => 'csrf-token', 'countdown' => '10', 'reveal' => '1', 'reveal_hash' => str_repeat('0', 64)], json: true);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('{"error":"reveal_changed_meanwhile"}', $this->browser->getResponse()->getContent());
        self::assertSame([], self::hub()->getPublishedUpdates());
        self::assertNull($this->revealAt($roundPuzzleId));
        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne('SELECT stopwatch_status FROM competition_round WHERE id = :id', ['id' => self::ROUND]));

        // The confirmed list: scheduled, revealed at the countdown's end (hidden until then)
        $hash = $this->shownHash();
        $this->post('/en/round-stopwatch/' . self::ROUND . '/schedule', ['_token' => 'csrf-token', 'countdown' => '10', 'reveal' => '1', 'reveal_hash' => $hash], json: true);

        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsArray($answer['stopwatch']);
        self::assertSame('scheduled', $answer['stopwatch']['status']);
        self::assertSame($answer['stopwatch']['startedAt'], (string) new \DateTimeImmutable((string) $this->revealAt($roundPuzzleId), new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM));
        self::assertCount(2, self::hub()->getPublishedUpdates());

        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertStringContainsString(': Secret puzzle 4.', $page->filter('[data-stopwatch-reveal-countdown]')->text());

        // Cancelled: the reveal goes back, so the list the control room still shows is the list again - the tick it
        // gives back (online_control_controller.js) starts with the same hash
        $this->post('/en/round-stopwatch/' . self::ROUND . '/cancel', ['_token' => 'csrf-token'], json: true);
        self::assertResponseIsSuccessful();
        self::assertNull($this->revealAt($roundPuzzleId));
        $this->post('/en/round-stopwatch/' . self::ROUND . '/schedule', ['_token' => 'csrf-token', 'countdown' => '10', 'reveal' => '1', 'reveal_hash' => $hash], json: true);
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->revealAt($roundPuzzleId));
    }

    /**
     * The option is the competition toolkit's (COMPETITION_TOOLKIT_MANAGE: admins, organisers while the flag is on) - a
     * row using it keeps working for every organiser
     */
    public function testTheOptionIsOfferedToEveryOrganiser(): void
    {
        $roundPuzzleId = $this->secret();
        $this->addMaintainer();

        // An organiser (not an admin) chooses it, and gets the checkbox at the start
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . self::ROUND);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('#reveal-stopwatch-' . $roundPuzzleId));

        $this->post('/en/round-puzzle-reveal/' . $roundPuzzleId, $this->revealForm($page, $roundPuzzleId, 'stopwatch'));
        self::assertResponseRedirects('/en/manage-round-puzzles/' . self::ROUND);
        self::assertSame('stopwatch', $this->revealMode($roundPuzzleId));
        // The reveal push of a reveal setting saved
        self::assertCount(1, self::hub()->getPublishedUpdates());

        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . self::ROUND);
        self::assertNotNull($page->filter('#reveal-stopwatch-' . $roundPuzzleId)->attr('checked'));
        self::assertStringContainsString('until the stopwatch starts', $page->filter('#round-puzzle-' . $roundPuzzleId . ' [data-reveal-status]')->text());
        $stopwatchPage = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertCount(1, $stopwatchPage->filter('[data-stopwatch-reveal] input[type="checkbox"]'));
    }

    /**
     * The round's stopwatch reveal delay on the organiser's pages: the checkbox and its confirm name the minutes, the
     * puzzles page names them next to the option (with the link to the round form), and within the delay after a ticked
     * start the stopwatch page says when they come out - never "started without Reveal"
     */
    public function testTheDelayIsNamedOnThePagesAndWithinItNothingSaysTheTickWasMissing(): void
    {
        $roundPuzzleId = $this->stopwatchSecret();

        // 0: the option says "right at the start" and offers the round's delay
        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . self::ROUND);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Right at the start.', $page->filter('#round-puzzle-' . $roundPuzzleId . ' [data-stopwatch-reveal-delay]')->text());
        self::assertStringEndsWith('#stopwatch-reveal-delay', (string) $page->filter('#round-puzzle-' . $roundPuzzleId . ' [data-change-stopwatch-reveal-delay]')->attr('href'));

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $round->changeStopwatchRevealDelay(10);
        $entityManager->flush();
        $entityManager->clear();

        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . self::ROUND);
        self::assertStringContainsString('10 minutes after the start', $page->filter('#round-puzzle-' . $roundPuzzleId . ' [data-stopwatch-reveal-delay]')->text());
        self::assertStringContainsString('10 min after the round\'s stopwatch starts', $page->filter('#reveal-stopwatch-' . $roundPuzzleId)->ancestors()->first()->text());

        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertStringContainsString('Reveal the puzzle 10 min after the stopwatch starts', $page->filter('[data-stopwatch-reveal]')->text());
        self::assertStringContainsString('10 min after the start', (string) $page->filter('[data-round-stopwatch-reveal-confirm-value]')->attr('data-round-stopwatch-reveal-confirm-value'));

        $this->post('/en/start-round-stopwatch/' . self::ROUND, ['_token' => 'csrf-token', 'reveal' => '1', 'reveal_hash' => $this->shownHash()]);
        self::assertResponseRedirects('/en/round-stopwatch/' . self::ROUND);
        self::assertNotNull($this->revealAt($roundPuzzleId));

        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        self::assertStringContainsString(': Secret puzzle 4.', $page->filter('[data-stopwatch-reveal-delayed]')->text());
        self::assertCount(0, $page->filter('[data-stopwatch-reveal-still-hidden]'));

        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . self::ROUND);
        self::assertCount(0, $page->filter('#round-puzzle-' . $roundPuzzleId . ' [data-stopwatch-reveal-missed]'));
    }

    private function secret(): string
    {
        $roundPuzzleId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: self::ROUND,
            userId: PlayerFixture::PLAYER_ADMIN,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: self::SECRET_NAME,
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf(self::ROUND),
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $roundPuzzleId->toString();
    }

    private function stopwatchSecret(): string
    {
        $roundPuzzleId = $this->secret();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeRoundPuzzleReveal($roundPuzzleId, PuzzleHideMode::Entirely, RoundPuzzleReveal::Stopwatch));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $roundPuzzleId;
    }

    private function addMaintainer(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, CompetitionApiFixture::COMPETITION_API);
        $maintainer = $entityManager->find(Player::class, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertNotNull($competition);
        self::assertNotNull($maintainer);
        $competition->maintainers->add($maintainer);
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * The hash the control page renders for the tick
     */
    private function shownHash(): string
    {
        $page = $this->browser->request('GET', '/en/manage-round-stopwatch/' . self::ROUND);
        $hash = $page->filter('[data-round-stopwatch-reveal-hash-value]')->attr('data-round-stopwatch-reveal-hash-value');
        self::assertIsString($hash);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);

        return $hash;
    }

    /**
     * @return array<string, string>
     */
    private function revealForm(Crawler $page, string $roundPuzzleId, string $mode): array
    {
        $form = $page->filter('form[action$="/en/round-puzzle-reveal/' . $roundPuzzleId . '"]');

        return [
            '_token' => (string) $form->filter('input[name="_token"]')->attr('value'),
            'automatic_reveal_at' => (string) $form->filter('input[name="automatic_reveal_at"]')->attr('value'),
            'hide_mode' => 'entirely',
            'reveal_mode' => $mode,
        ];
    }

    private function revealAt(string $roundPuzzleId): null|string
    {
        $revealAt = self::getContainer()->get(Connection::class)->fetchOne('SELECT reveal_at FROM competition_round_puzzle WHERE id = :id', ['id' => $roundPuzzleId]);

        return is_string($revealAt) ? $revealAt : null;
    }

    private function revealMode(string $roundPuzzleId): string
    {
        $mode = self::getContainer()->get(Connection::class)->fetchOne('SELECT reveal_mode FROM competition_round_puzzle WHERE id = :id', ['id' => $roundPuzzleId]);
        self::assertIsString($mode);

        return $mode;
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $url, array $fields, bool $json = false): void
    {
        self::hub()->reset();
        $server = ['HTTP_ORIGIN' => 'http://localhost'];

        if ($json) {
            $server['HTTP_ACCEPT'] = 'application/json';
        }

        $this->browser->request('POST', $url, $fields, [], $server);
    }

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }
}
