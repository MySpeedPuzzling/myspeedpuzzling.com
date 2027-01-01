<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PuzzleReport;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\SubmitPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\ScriptHarnessProcess;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Suggest a change" of a box, the player's window (docs/features/multi-box/README.md "part 8"). The box is A and B unless a
 * test says otherwise.
 */
final class SuggestBoxChangeTest extends WebTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER = PlayerFixture::PLAYER_WITH_STRIPE;

    private const string SCRIPT = __DIR__ . '/../../same-box-harness.mjs';

    private KernelBrowser $browser;
    private MessageBusInterface $messageBus;
    private Connection $database;

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::SCRIPT);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
    }

    public function testTheBoxPageOffersItToPlayersOnly(): void
    {
        $page = '/en/box/' . $this->box();
        $link = '[data-testid="suggest-box-change"]';

        self::assertCount(0, $this->browser->request('GET', $page)->filter($link));

        TestingLogin::asPlayer($this->browser, self::PLAYER);
        self::assertSame($page . '/suggest-change', $this->browser->request('GET', $page)->filter($link)->attr('href'));

        // A moderator changes the box itself
        $this->messageBus->dispatch(new GrantModeratorRole(self::OTHER));
        TestingLogin::asPlayer($this->browser, self::OTHER);
        $moderators = $this->browser->request('GET', $page);
        self::assertCount(0, $moderators->filter($link));
        self::assertCount(1, $moderators->filter('[data-testid="edit-box"]'));
    }

    public function testWhatIsSentIsWhatWasChanged(): void
    {
        $boxId = $this->box();
        $window = $this->window($boxId);
        self::assertSame('', $window->filter('#box-change-count')->attr('value'), 'the stored number could tell of a hidden puzzle');
        self::assertCount(2, $window->filter('.same-box-tile input[type="checkbox"][checked]'));

        // Nothing changed: nothing to look at for anybody
        $this->send($window, []);
        self::assertStringContainsString('No changes were made', (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->waiting($boxId));

        $this->send($window, ['names' => ['name' => 'Happy Days 6'], 'puzzles_count' => '5', 'puzzles' => [self::B, self::C], 'label' => [self::C => 'Day 3']]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="modal-frame"', (string) $this->browser->getResponse()->getContent());

        $row = $this->database->fetchAssociative('SELECT * FROM puzzle_box_change_request WHERE puzzle_box_id = :box', ['box' => $boxId]);
        self::assertIsArray($row);
        self::assertSame(['Happy Days 6', null, 5], [$row['proposed_name'], $row['proposed_alternative_names'], $row['proposed_puzzles_count']]);
        self::assertIsString($row['puzzles_to_add']);
        self::assertIsString($row['puzzles_to_remove']);
        self::assertEquals([['puzzleId' => self::C, 'label' => 'Day 3']], json_decode($row['puzzles_to_add'], true));
        self::assertSame([self::A], json_decode($row['puzzles_to_remove'], true));

        // The same again, by somebody else
        $answer = $this->send($this->window($boxId, self::OTHER), ['puzzles_count' => '5']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('waiting for review already: 5 puzzles inside.', $answer->filter('[data-testid="box-change-answer"]')->text());
    }

    public function testWhatIsWrongIsSaidAndEverythingStays(): void
    {
        $boxId = $this->box();
        $typed = ['names' => ['name' => 'Happy Days 6'], 'puzzles' => [self::B, self::C], 'label' => [self::C => 'Day 3']];

        $page = $this->send($this->window($boxId), ['puzzles_count' => '1'] + $typed);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter a number from 2', $page->filter('#box-change-count-help')->text());
        self::assertSame(['Happy Days 6', '1', 'Day 3'], [
            $page->filter('input[name="names[name]"]')->attr('value'),
            $page->filter('#box-change-count')->attr('value'),
            $page->filter('#same-box-number-' . self::C)->attr('value'),
        ]);
        self::assertSame([self::B, self::C], $page->filter('.same-box-tile input[type="checkbox"][checked]')->each(static fn (Crawler $box): null|string => $box->attr('value')));

        $this->send($this->window($boxId), ['names' => ['name' => '']]);
        self::assertResponseStatusCodeSame(422);

        // Secret by now: neither named nor told from one that does not exist
        $window = $this->window($boxId);
        $name = $this->nameOf(self::C);
        $this->hide(self::C);
        $page = $this->send($window, $typed);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('not available', $page->filter('[data-testid="box-change-problem"]')->text());
        self::assertStringNotContainsString($name, $page->html());

        // Somebody renamed the box meanwhile
        $window = $this->window($boxId);
        $this->database->executeStatement("UPDATE puzzle_box SET name = 'Sunny Days' WHERE id = :box", ['box' => $boxId]);
        $this->send($window, ['puzzles_count' => '4']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->waiting($boxId));
    }

    public function testWhatWaitsStandsUnderItsPartAndOwnIsTakenBack(): void
    {
        $boxId = $this->box();
        $this->suggest($boxId, self::OTHER, puzzlesCount: 6, toRemove: [self::A]);
        $own = $this->suggest($boxId, self::PLAYER, puzzlesCount: 5, toAdd: [self::C]);
        $added = $this->nameOf(self::C);

        $window = $this->window($boxId);
        self::assertSame('Waiting for review: 6', $window->filter('#waiting-count [data-testid="waiting-value"] .cut-text-words')->text());
        self::assertStringContainsString('Your suggestion waits for review: 5.', $window->filter('#waiting-count [data-testid="own-waiting-value"]')->text());
        self::assertSame('Waiting for review: remove ' . $this->nameOf(self::A), $window->filter('#waiting-puzzles [data-testid="waiting-value"] .cut-text-words')->text());
        self::assertStringContainsString('Suggested', $window->filter('#suggested-' . self::C)->text());
        self::assertCount(0, $window->filter('#suggested-' . self::C . ' input'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $window->html(), 'never who');

        $form = $window->filter('#take-back-' . $own);
        self::assertCount(1, $window->filter('[data-controller~="leave-question"] #box-change'));
        self::assertCount(0, $window->filter('[data-controller~="leave-question"] #take-back-' . $own), 'taken back, what is typed is still not sent');
        self::assertStringContainsString('5 puzzles inside, ' . $added, (string) $form->attr('data-turbo-confirm'));
        // Tapped at the number: that line answers, the one at the puzzles goes
        $this->browser->submit($window->filter('#own-waiting-count-' . $own . ' button')->form(), serverParameters: ['HTTP_ACCEPT' => TurboBundle::STREAM_MEDIA_TYPE, 'HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('action="remove" target="suggested-' . self::C . '"', $stream);
        self::assertStringContainsString('action="replace" target="own-waiting-count-' . $own . '"', $stream);
        self::assertStringContainsString('action="remove" target="own-waiting-puzzles-' . $own . '"', $stream);
        self::assertStringContainsString('action="remove" target="take-back-' . $own . '"', $stream);
        self::assertStringContainsString('Your suggestion is taken back.', $stream);
        self::assertStringNotContainsString('toast', $stream, 'it would lie over the buttons');

        // Nobody else takes it back
        $second = $this->suggest($boxId, self::PLAYER, puzzlesCount: 7);
        $form = $this->window($boxId)->filter('#take-back-' . $second)->form();
        TestingLogin::asPlayer($this->browser, self::OTHER);
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(2, $this->waiting($boxId));
    }

    public function testWithFiveWaitingThereIsOnlyTheList(): void
    {
        $boxId = $this->box();
        $window = $this->window($boxId);

        foreach ([3, 4, 5, 6, 7] as $count) {
            $last = $this->suggest($boxId, self::PLAYER, puzzlesCount: $count);
        }

        // The window was open since before
        $page = $this->send($window, ['puzzles_count' => '8']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(5, $this->waiting($boxId));

        foreach ([$page, $this->window($boxId)] as $list) {
            self::assertStringContainsString('5 of your suggestions for this box', $list->filter('[data-testid="box-change-no-room"]')->text());
            self::assertCount(0, $list->filter('#box-change'));
            self::assertCount(5, $list->filter('.box-change-own button'));
            self::assertStringContainsString('3 puzzles inside', $list->filter('.box-change-own li')->eq(0)->text());
        }

        $this->browser->submit($page->filter('#take-back-' . $last)->form(), serverParameters: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseRedirects('/en/box/' . $boxId . '/suggest-change?taken_back=1');
        self::assertCount(1, $this->window($boxId)->filter('#box-change'), 'there is room again');
    }

    /**
     * A hidden puzzle of the box, of somebody's suggestion or of one's own
     */
    public function testTheWindowNeverTellsOfASecretPuzzle(): void
    {
        $secret = $this->nameOf(self::C);

        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C]);
        $this->suggest($boxId, self::OTHER, puzzlesCount: 6);
        $this->hide(self::C);
        $window = $this->window($boxId);
        self::assertStringNotContainsString($secret, $window->html());
        self::assertCount(0, $window->filter('[data-testid="waiting-value"]'));
        self::assertCount(2, $window->filter('.same-box-tile'));

        // Too few of its puzzles left to see: as if there was no box, for what an open window sends too
        $this->hide(self::B);
        $this->browser->request('GET', '/en/box/' . $boxId . '/suggest-change');
        self::assertResponseStatusCodeSame(404);
        $this->send($window, ['puzzles_count' => '4']);
        self::assertResponseStatusCodeSame(404);

        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, approved = true');
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_03], name: 'Sunny Days');
        $this->suggest($boxId, self::PLAYER, toAdd: [self::C]);
        $this->hide(self::C);
        $window = $this->window($boxId);
        self::assertStringNotContainsString($secret, $window->html());
        self::assertStringContainsString('Your suggestion waits for review: a puzzle.', $window->filter('#waiting-puzzles')->text(), 'one that vanished would tell');
        self::assertCount(2, $window->filter('.same-box-tile'));
    }

    public function testABigBoxShowsSixAndWhateverIsNews(): void
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT id FROM puzzle ORDER BY id LIMIT 10');
        $boxId = PuzzleBoxSeeding::box($this->messageBus, array_slice($ids, 0, 9));
        $visible = static fn (Crawler $page): int => $page->filter('.same-box-tile:not([hidden])')->count();

        $window = $this->window($boxId);
        self::assertSame([9, 6], [$window->filter('.same-box-tile')->count(), $visible($window)]);
        self::assertSame('Show all 9', $window->filter('.show-more-button')->text());

        $all = ScriptHarnessProcess::run(self::SCRIPT, ['html' => $window->filter('#box-change')->outerHtml()]);
        self::assertSame(['before' => array_slice($ids, 0, 6), 'after' => array_slice($ids, 0, 9), 'focus' => $ids[6], 'button' => false], $all);

        // The last one unticked, one more ticked, and the number is wrong
        $page = $this->send($window, ['puzzles_count' => '1', 'puzzles' => [...array_slice($ids, 0, 8), $ids[9]]]);
        self::assertSame(8, $visible($page));

        // Somebody says the eighth does not belong
        $this->suggest($boxId, self::OTHER, toRemove: [$ids[7]]);
        self::assertSame(7, $visible($this->window($boxId)));
    }

    private function box(): string
    {
        return PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
    }

    /**
     * @param list<string> $toAdd
     * @param list<string> $toRemove
     */
    private function suggest(string $boxId, string $playerId, null|int $puzzlesCount = null, array $toAdd = [], array $toRemove = []): string
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new SubmitPuzzleBoxChangeRequest(
            changeRequestId: $id,
            boxId: $boxId,
            playerId: $playerId,
            puzzlesCount: $puzzlesCount,
            puzzlesToAdd: array_map(static fn (string $puzzleId): PuzzleBoxPlace => new PuzzleBoxPlace($puzzleId), $toAdd),
            puzzlesToRemove: $toRemove,
        ));

        return $id->toString();
    }

    private function window(string $boxId, string $playerId = self::PLAYER): Crawler
    {
        TestingLogin::asPlayer($this->browser, $playerId);
        $window = $this->browser->request('GET', '/en/box/' . $boxId . '/suggest-change', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();

        return $window;
    }

    /**
     * @param array<string, mixed> $typed Instead of what the window had
     */
    private function send(Crawler $window, array $typed): Crawler
    {
        $form = $window->filter('#box-change')->form();

        return $this->browser->request('POST', $form->getUri(), [...$form->getPhpValues(), ...$typed], server: ['HTTP_ACCEPT' => TurboBundle::STREAM_MEDIA_TYPE . ', text/html', 'HTTP_TURBO_FRAME' => 'modal-frame']);
    }

    private function hide(string $puzzleId): void
    {
        $this->database->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days', approved = false WHERE id = :id", ['id' => $puzzleId]);
    }

    private function nameOf(string $puzzleId): string
    {
        $name = $this->database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsString($name);

        return $name;
    }

    private function waiting(string $boxId): mixed
    {
        return $this->database->fetchOne("SELECT count(*) FROM puzzle_box_change_request WHERE puzzle_box_id = :box AND status = 'pending'", ['box' => $boxId]);
    }
}
