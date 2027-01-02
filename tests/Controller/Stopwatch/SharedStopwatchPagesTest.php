<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Message\TapSharedStopwatch;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What the pages and windows show of one clock on several phones: to its owner, to who joined it, and to who may not see everybody in it
 */
final class SharedStopwatchPagesTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string BEN = PlayerFixture::PLAYER_WITH_FAVORITES;

    private const string LEAVE = 'form[action*="/stopwatch-leave/"]';
    private const string TO_ZERO = '[data-action="stopwatch#backToZero"]';

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'everybody');
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheRowSaysWhoDidWhat(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], [$this->code(self::BEN), 'Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        [$owner, $eva, $ben] = [$this->nameOf(self::OWNER), $this->nameOf(self::EVA), $this->nameOf(self::BEN)];

        [$ownersPage, $evasPage] = $this->pages($browser, $id);
        self::assertSame(["With {$ben}, Aunt Zoe and {$eva}", "{$eva} is in, {$ben} not yet"], $this->row($ownersPage));
        self::assertSame(["With {$owner}, {$ben} and Aunt Zoe", "Prepared by {$owner}"], $this->row($evasPage));
        self::assertCount(1, $ownersPage->filter('.swp-with .swp-party-face--waits'), 'who has an account and does not follow it yet. A guest has no phone');
        self::assertCount(0, $ownersPage->filter(self::LEAVE));
        self::assertCount(0, $ownersPage->filter('[data-stopwatch-target="tapLag"]'), 'only for admins');
        self::assertCount(1, $evasPage->filter(self::LEAVE));
        self::assertCount(1, $ownersPage->filter('.swp-prepared'));
        self::assertCount(0, $evasPage->filter('.swp-prepared, ' . self::TO_ZERO), 'deleting it and back to 0:00 are its owner\'s');

        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Start, 3_600_000);
        [$ownersPage, $evasPage] = $this->pages($browser, $id);
        self::assertMatchesRegularExpression('/^Started by you, \d\d:\d\d$/', $this->row($ownersPage)[1]);
        self::assertMatchesRegularExpression('/^Started by ' . preg_quote($owner, '/') . ', \d\d:\d\d$/', $this->row($evasPage)[1]);
        self::assertStringContainsString('d-none', (string) $evasPage->filter(self::LEAVE)->attr('class'));

        $this->tap($id, self::EVA_USER, StopwatchTapAction::Stop, 30_000);
        [$ownersPage, $evasPage] = $this->pages($browser, $id);
        self::assertStringStartsWith("Stopped by {$eva}, ", $this->row($ownersPage)[1]);
        self::assertStringStartsWith('Stopped by you, ', $this->row($evasPage)[1]);
        self::assertSame('Back to 0:00', $ownersPage->filter(self::TO_ZERO)->text());
        self::assertCount(0, $evasPage->filter(self::TO_ZERO));
        self::assertStringNotContainsString('d-none', (string) $evasPage->filter(self::LEAVE)->attr('class'));

        // Both may save it
        foreach ([$ownersPage, $evasPage] as $page) {
            self::assertCount(1, $page->filter('[data-stopwatch-target="finishLink"]'));
            self::assertCount(1, $page->filter('[data-testid="stopwatch-late"].d-none'), 'the question waits for a Stop that comes late');
        }

        $this->tap($id, self::EVA_USER, StopwatchTapAction::Continue);
        self::assertStringStartsWith("Continued by {$eva}, ", $this->row($this->pages($browser, $id)[0])[1]);

        // "Still puzzling, keep going": from the moment of the Stop on, which is no time to say
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Stop);
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Continue);
        [$ownersPage, $evasPage] = $this->pages($browser, $id);
        self::assertSame('Continued by you', $this->row($ownersPage)[1]);
        self::assertSame('Continued by ' . $owner, $this->row($evasPage)[1]);
        self::assertTrue($this->given($evasPage)['clock']['keepsGoing']);
    }

    /**
     * The script goes by what the server says of the clock. Names only as far as this player may read them
     */
    public function testWhatTheScriptIsGiven(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA, self::BEN], ['Aunt Zoe']);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new BlockUser(blockerId: self::EVA, blockedId: self::BEN));
        $this->tap($id, PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, StopwatchTapAction::Start, 60_000);

        [$ownersPage, $evasPage] = $this->pages($browser, $id);
        $owners = $this->given($ownersPage);
        $evas = $this->given($evasPage);
        $ben = $this->nameOf(self::BEN);

        self::assertSame('owner', $owners['me']);
        self::assertSame("/api/stopwatch/{$id}/clock", $owners['askUrl']);
        self::assertSame("/api/stopwatch/{$id}/clock?person={$evas['me']}", $evas['askUrl']);
        self::assertContains($ben, $owners['names']);
        self::assertNotContains($ben, $evas['names']);
        self::assertSame(['running', 60_000], [$evas['clock']['status'], $evas['clock']['serverNowMs'] - (int) $evas['clock']['lastStartAtMs']]);

        // Nobody's name: the moment alone
        self::assertStringStartsWith("Started by {$ben}, ", $this->row($ownersPage)[1]);
        self::assertMatchesRegularExpression('/^Started at \d\d:\d\d$/', $this->row($evasPage)[1]);
        self::assertStringNotContainsString($ben, $evasPage->html());
        self::assertStringContainsString('another puzzler', $this->row($evasPage)[0]);
    }

    /**
     * Who would be missing in the result of who joined is nobody's business: only that the owner saves it
     */
    public function testWhereOnlyTheOwnerSaves(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], [$this->code(PlayerFixture::PLAYER_PRIVATE)]);
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Start, 60_000);
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Stop);
        $line = $this->nameOf(self::OWNER) . ' saves the result of this stopwatch.';

        [$ownersPage, $evasPage] = $this->pages($browser, $id);
        self::assertCount(1, $ownersPage->filter('[data-stopwatch-target="finishLink"]'));
        self::assertCount(0, $ownersPage->filter('[data-testid="stopwatch-saved-only-by"]'));
        self::assertCount(0, $evasPage->filter('[data-stopwatch-target="finishLink"]'));
        self::assertSame($line, $evasPage->filter('[data-testid="stopwatch-saved-only-by"]')->text());
        self::assertCount(1, $evasPage->filter('[data-stopwatch-target="resumeBtn"]'), 'going on is everybody\'s');

        $browser->request('GET', '/en/save-stopwatch/' . $id);
        self::assertResponseRedirects('/en/stopwatch/' . $id);
        // Sent from a form that stood open
        $browser->request('POST', '/en/save-stopwatch/' . $id, ['puzzle_add_form' => ['timeHours' => '1']]);
        self::assertResponseRedirects('/en/stopwatch/' . $id);
        $page = $browser->followRedirect();
        self::assertStringContainsString('Nothing was saved. Your time is still here.', $page->filter('[data-flash="warning"]')->text());
        self::assertSame(1, substr_count($page->filter('main')->text(), $line), 'who saves it stands right under that, once');
    }

    public function testOnceItIsSavedThereIsTheWayToTheResult(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], puzzleId: PuzzleFixture::PUZZLE_500_02);
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Start, 3_605_000);
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Stop, 5_000);
        $this->finish($id, PuzzleSolvingTimeFixture::TIME_01);

        [$ownersPage, $evasPage] = $this->pages($browser, $id);

        foreach ([$ownersPage, $evasPage] as $page) {
            self::assertSame('01:00:00', $page->filter('.stopwatch-digits')->text());
            self::assertSame('Open result', $page->filter('.stopwatch-actions a')->text());
            self::assertStringContainsString(PuzzleSolvingTimeFixture::TIME_01, (string) $page->filter('.stopwatch-actions a')->attr('href'));
            self::assertCount(0, $page->filter('[data-controller~="stopwatch"], ' . self::LEAVE), 'no clock any more');
        }

        self::assertSame($this->nameOf(self::EVA) . ' saved the result', $this->row($ownersPage)[1]);
        self::assertSame('You saved the result', $this->row($evasPage)[1]);

        // "Done" on the other phone a moment later: who saved it, and the way to it
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('GET', '/en/save-stopwatch/' . $id);
        self::assertResponseRedirects('/en/stopwatch/' . $id);
        self::assertStringContainsString($this->nameOf(self::EVA) . ' saved it already.', $browser->followRedirect()->html());

        // Hidden for now, then deleted
        $this->finish($id, $hidden = Uuid::uuid7()->toString());
        $this->hide($hidden);
        $page = $this->pages($browser, $id)[1];
        self::assertSame('The result is saved. It is not shown yet.', $page->filter('.stopwatch-actions')->text());
        self::assertStringNotContainsString($hidden, $page->html());

        $this->finish($id, Uuid::uuid7()->toString());
        self::assertSame('', $this->pages($browser, $id)[1]->filter('.stopwatch-actions')->text());
    }

    public function testInTheListItOnlyOpens(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], ['Aunt Zoe', 'Uncle Max'], PuzzleFixture::PUZZLE_500_02);
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Start, 60_000);

        foreach ([self::OWNER => 'With Aunt Zoe, Uncle Max and ' . $this->nameOf(self::EVA), self::EVA => 'With ' . $this->nameOf(self::OWNER) . ' and 2 more'] as $player => $with) {
            TestingLogin::asPlayer($browser, $player);
            $row = $browser->request('GET', '/en/stopwatch?new=1')->filter('[data-stopwatch-shelf-id="' . $id . '"]');
            self::assertCount(1, $row, 'never twice');
            self::assertCount(0, $row->filter('button'), 'nothing there starts or stops it for everybody');
            self::assertSame('Open', $row->filter('.stopwatch-shelf-open')->text());
            self::assertSame($with, $row->filter('.stopwatch-shelf-with')->text());
            self::assertNotNull($row->attr('data-stopwatch-shelf-shared'));
        }

        // The Stopwatch tab opens what runs, one's own first
        $this->database()->executeStatement("DELETE FROM stopwatch WHERE player_id = ?", [self::EVA]);
        $browser->request('GET', '/en/stopwatch');
        self::assertResponseRedirects('/en/stopwatch/' . $id);
    }

    /**
     * Somebody else stops it, and a locked phone hears of that only by our push: without them (LIVE_CARD_PUSHES) none of its phones has a
     * card on the lock screen, neither from the page nor by a token. Their other stopwatches keep theirs
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testACardOnTheLockScreenOnlyTogetherWithOurPushes(bool $pushes): void
    {
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', $pushes);
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [top-bar push live-card]']);
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $this->tap($id, self::OWNER_USER, StopwatchTapAction::Start, 60_000);
        $withoutCard = $pushes ? null : json_encode([$id]);
        $ofPage = static fn (Crawler $page): null|string => $page->filter('[data-native-live-card-mode-value="stopwatch"]')->attr('data-native-live-card-without-card-value');

        foreach ([self::OWNER, self::EVA] as $player) {
            foreach (['stopwatch-' . $id, 'stopwatch-' . StopwatchFixture::STOPWATCH_PAUSED] as $card) {
                self::getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterLiveCardToken($player, 'iphone-' . $player, PushEnvironment::Sandbox, $card, hash('sha256', $player . $card)));
            }
        }
        $kept = $this->database()->fetchFirstColumn('SELECT card_id FROM live_card_token ORDER BY card_id');
        $own = 'stopwatch-' . StopwatchFixture::STOPWATCH_PAUSED;
        self::assertEqualsCanonicalizing($pushes ? [$own, 'stopwatch-' . $id, 'stopwatch-' . $id] : [$own], $kept);

        foreach ($this->pages($browser, $id) as $page) {
            self::assertSame($withoutCard, $ofPage($page));
        }

        TestingLogin::asPlayer($browser, self::OWNER);
        self::assertSame($withoutCard, $ofPage($browser->request('GET', '/en/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED)), 'the page of another one knows of it too');
    }

    public function testThePeopleAndTheCode(): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], [$this->code(self::BEN), 'Aunt Zoe']);
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];
        $lines = static fn (Crawler $page): array => $page->filter('[data-testid="stopwatch-people"] .swp-row__words')->each(static fn (Crawler $line): string => $line->text());

        TestingLogin::asPlayer($browser, self::OWNER);
        $page = $browser->request('GET', '/en/stopwatch-people/' . $id, server: $window);
        self::assertSame(['You prepared it', $this->nameOf(self::BEN) . ' has not joined yet', 'Aunt Zoe', $this->nameOf(self::EVA) . ' in it'], $lines($page));
        self::assertCount(3, $page->filter('.swp-remove'));
        self::assertCount(1, $page->filter('.swp-row--add'));
        self::assertSame("/en/stopwatch-people/{$id}/code", parse_url((string) $page->filter('[data-testid="stopwatch-show-code"]')->attr('href'), PHP_URL_PATH));

        TestingLogin::asPlayer($browser, self::EVA);
        $page = $browser->request('GET', '/en/stopwatch-people/' . $id, server: $window);
        self::assertSame(['You in it', $this->nameOf(self::OWNER) . ' prepared it', $this->nameOf(self::BEN) . ' has not joined yet', 'Aunt Zoe'], $lines($page));
        self::assertCount(0, $page->filter('.swp-remove, .swp-row--add, [data-testid="stopwatch-show-code"]'));

        // One that nobody has joined has the code too, as soon as it is switched on
        foreach (['everybody' => 1, 'nobody' => 0] as $switch => $codes) {
            $browser = $this->switched($browser, $switch);
            $own = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new PrepareStopwatch($own, self::OWNER_USER, null, ['Aunt Zoe']));
            TestingLogin::asPlayer($browser, self::OWNER);
            self::assertCount($codes, $browser->request('GET', '/en/stopwatch-people/' . $own, server: $window)->filter('[data-testid="stopwatch-show-code"]'), $switch);
            self::assertCount($codes, $browser->request('GET', '/en/stopwatch/' . $own)->filter('[data-controller="stopwatch-first-join"]'), $switch);
            self::assertCount($codes, $browser->request('GET', "/en/stopwatch-people/{$own}/add", server: $window)->filter('[data-swp-silent]'), $switch);
        }
    }

    /**
     * A message only where the button said so
     */
    public function testAddedWithAMessageOrWithout(): void
    {
        $browser = self::createClient();

        foreach (['silent' => [], 'invited' => ['invite' => '1']] as $case => $button) {
            $id = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new PrepareStopwatch($id, self::OWNER_USER, null, ['Aunt Zoe']));
            TestingLogin::asPlayer($browser, self::OWNER);
            $address = "/en/stopwatch-people/{$id}/add";
            $form = $browser->request('GET', $address)->filter('#stopwatch-people');
            $browser->request('POST', $address, ['_token' => $form->filter('[name="_token"]')->attr('value'), 'stopwatch' => $id->toString(), 'kind' => 'own', 'people' => ['Aunt Zoe', $this->code(self::EVA)], ...$button]);
            self::assertResponseRedirects();
            $this->sendInvitations();
            $people = $this->database()->fetchOne('SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = ?', [$id]);
            $invited = $this->database()->fetchOne('SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = ? AND invited_at IS NOT NULL', [$id]);
            self::assertSame([2, $case === 'invited' ? 1 : 0], [$people, $invited], $case);
        }
    }

    /**
     * @return iterable<string, array{null|string, int, string, string}>
     */
    public static function provideWhatItDoes(): iterable
    {
        yield 'prepared' => [null, 0, '00:00:00', '2 at the table, not started yet'];
        yield 'running' => ['running', 90_000, '00:01:30', '2 at the table, the clock is running'];
        yield 'stopped' => ['paused', 90_000, '00:01:20', '2 at the table, the clock is stopped'];
    }

    #[DataProvider('provideWhatItDoes')]
    public function testBeforeJoining(null|string $status, int $agoMs, string $digits, string $words): void
    {
        $browser = self::createClient();
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], puzzleId: PuzzleFixture::PUZZLE_500_02);

        if ($status !== null) {
            $this->tap($id, self::OWNER_USER, StopwatchTapAction::Start, $agoMs);
        }

        if ($status === 'paused') {
            $this->tap($id, self::OWNER_USER, StopwatchTapAction::Stop, 10_000);
        }

        TestingLogin::asPlayer($browser, self::BEN);
        $page = $browser->request('GET', '/s/' . $this->joinCodeOf($id));
        self::assertResponseIsSuccessful();

        self::assertSame($digits, $page->filter('.stopwatch-digits')->text());
        self::assertStringContainsString($this->nameOf(self::OWNER) . ' wants to puzzle with you', $page->filter('.swj-who')->text());
        self::assertStringContainsString($words, $page->filter('.swj-who')->text());
        self::assertStringContainsString('You can just look, nothing happens.', $page->filter('.swj-who')->text());
        self::assertStringNotContainsString($this->nameOf(self::EVA), $page->filter('.stopwatch-page')->html(), 'who else is in it is told to who joins');
    }

    /**
     * @return array{Crawler, Crawler} the owner's and Eva's
     */
    private function pages(KernelBrowser $browser, string $id): array
    {
        $pages = [];

        foreach ([self::OWNER, self::EVA] as $player) {
            TestingLogin::asPlayer($browser, $player);
            $pages[] = $browser->request('GET', '/en/stopwatch/' . $id);
            self::assertResponseIsSuccessful();
        }

        return $pages;
    }

    /**
     * @return array{string, string}
     */
    private function row(Crawler $page): array
    {
        return [$page->filter('.swp-with__names')->text(), $page->filter('.swp-with__when')->text()];
    }

    /**
     * @return array{clock: array{status: string, lastStartAtMs: null|int, keepsGoing: bool, serverNowMs: int}, me: string, names: array<string, string>, askUrl: string}
     */
    private function given(Crawler $page): array
    {
        /** @var array{clock: array{status: string, lastStartAtMs: null|int, keepsGoing: bool, serverNowMs: int}, me: string, names: array<string, string>, askUrl: string} */
        return json_decode((string) $page->filter('[data-stopwatch-shared-value]')->attr('data-stopwatch-shared-value'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function tap(string $id, string $userId, StopwatchTapAction $action, int $agoMs = 0): void
    {
        $last = $this->database()->fetchOne('SELECT tap_id FROM stopwatch WHERE id = ?', [$id]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new TapSharedStopwatch(Uuid::fromString($id), $userId, Uuid::uuid7(), is_string($last) ? Uuid::fromString($last) : null, $action, null, $agoMs));
    }

    private function finish(string $id, string $timeId): void
    {
        $this->database()->executeStatement("UPDATE stopwatch SET status = 'finished', saved_time_id = ?, saved_by_id = ? WHERE id = ?", [$timeId, self::EVA, $id]);
    }

    private function hide(string $timeId): void
    {
        $this->database()->executeStatement(
            "INSERT INTO hidden_result (id, member_player_ids, kind, payload, release_at, status, created_at, player_id, puzzle_id) VALUES (?, '[]', 'finished', '{}', '2099-01-01', 'waiting', '2026-10-14', ?, ?)",
            [$timeId, self::EVA, PuzzleFixture::PUZZLE_500_02],
        );
    }

    private function switched(KernelBrowser $browser, string $switch): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', $switch);

        return $browser;
    }

    private function nameOf(string $playerId): string
    {
        $name = $this->database()->fetchOne('SELECT name FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($name);

        return $name;
    }

    private function code(string $playerId): string
    {
        $code = $this->database()->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
