<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\MarkStopwatchPersonDone;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Everybody at their own pace, on the pages: the choice, the code, the others under one's own clock, what is left once it is saved
 */
final class StopwatchOwnPacePagesTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string EVA_NAME = PlayerFixture::PLAYER_WITH_STRIPE_NAME;
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost'];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /** The choice stands first in the window, and for a clock each nobody has to be chosen: they come with the code */
    public function testItIsChosenInTheWindowAndShowsTheCode(): void
    {
        $browser = $this->browser();
        $window = $browser->request('GET', '/en/stopwatch-people/new', server: self::WINDOW);
        self::assertSame(['own', 'each'], $window->filter('.swp-kind input')->extract(['value']));
        self::assertSame(['own'], $window->filter('.swp-kind input[checked]')->extract(['value']));

        $browser->submit($window->filter('#stopwatch-people')->form(), serverParameters: self::WINDOW);
        self::assertStringContainsString('Choose at least one person.', (string) $browser->getResponse()->getContent());
        $browser->submit($window->filter('#stopwatch-people')->form(['kind' => 'each']), serverParameters: self::WINDOW);
        $id = $this->database()->fetchOne("SELECT id FROM stopwatch WHERE kind = 'each' AND player_id = ?", [self::OWNER]);
        self::assertIsString($id);

        $page = $browser->request('GET', '/en/stopwatch/' . $id);
        self::assertSame('Nobody is in yet Show them the code below', $this->row($page));
        self::assertCount(0, $page->filter('#stopwatch-people-row, a.swp-with'), 'no window without anybody in it');
        self::assertSame('4', $page->filter('[data-controller="stopwatch"]')->attr('data-stopwatch-countdown-value'));

        $address = '/en/stopwatch-people/' . $id . '/code';
        $browser->submit($page->filter('[data-testid="stopwatch-code"] form')->form(), serverParameters: ['HTTP_TURBO_FRAME' => 'stopwatch-code', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $answer = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<svg', $answer);
        self::assertStringNotContainsString($this->joinCodeOf($id), $answer, 'the address of the code is in its picture only');
        self::assertStringContainsString('no-store, private', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // With an old token nothing is shown and nothing becomes valid
        $validUntil = $this->database()->fetchOne('SELECT join_token_expires_at FROM stopwatch WHERE id = ?', [$id]);
        $this->clock()->sleep(60);
        $browser->request('POST', $address, ['_token' => 'old'], server: ['HTTP_TURBO_FRAME' => 'stopwatch-code']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('<svg', (string) $browser->getResponse()->getContent());
        self::assertSame($validUntil, $this->database()->fetchOne('SELECT join_token_expires_at FROM stopwatch WHERE id = ?', [$id]));

        // Back to one puzzle together, as long as it has not started: the code is over
        $window = $browser->request('GET', '/en/stopwatch-people/' . $id . '/add', server: self::WINDOW);
        self::assertSame(['each'], $window->filter('.swp-kind input[checked]')->extract(['value']));
        // The script writes the chosen people into the form, here the test does: one puzzle together needs somebody
        $form = $window->filter('#stopwatch-people')->form(['kind' => 'own']);
        $browser->request('POST', $form->getUri(), ['people' => ['Anna']] + $form->getPhpValues(), server: self::WINDOW);
        self::assertSame(['own', null], array_values((array) $this->database()->fetchAssociative('SELECT kind, join_nonce FROM stopwatch WHERE id = ?', [$id])));
        self::assertSame('With Anna', $browser->request('GET', '/en/stopwatch/' . $id)->filter('.swp-with__names')->text());

        // Somebody else's: as if it had never been
        TestingLogin::asPlayer($browser, self::EVA);
        foreach (['GET', 'POST'] as $method) {
            $browser->request($method, $address);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testTheOthersUnderTheOwnClock(): void
    {
        $browser = $this->browser();
        [$id, $mine] = $this->started(startedAgo: 0);
        $party = '/en/stopwatch-party/' . $id;

        // Counted down to
        $page = $browser->request('GET', '/en/stopwatch/' . $id);
        self::assertSame('Everybody starts together Aunt Zoe and ' . self::EVA_NAME, $this->row($page));
        self::assertGreaterThan(0, (int) $page->filter('[data-begins-in]')->attr('data-begins-in'));
        self::assertCount(0, $page->filter('[data-stopwatch-target="code"]'));

        $this->clock()->sleep(1804);
        self::assertSame('You are all puzzling Started together, 14:00', str_replace("\u{202f}", ' ', $this->row($browser->request('GET', '/en/stopwatch/' . $id))));

        // Eva looks: the same, on her own clock
        TestingLogin::asPlayer($browser, self::EVA);
        $page = $browser->request('GET', '/en/stopwatch/' . $mine);
        self::assertSame("I\u{2019}m done", $page->filter('[data-stopwatch-target="pauseBtn"]')->text());
        self::assertStringEndsWith('?person=' . $this->personOf($id, self::EVA), (string) $page->filter('[data-controller="stopwatch-party"]')->attr('data-stopwatch-party-ask-url-value'));
        self::assertCount(0, $page->filter('[data-stopwatch-target="mistake"]'), 'only the owner sets everybody back');

        // Zoe is done: said, and no time while Eva puzzles
        $this->bus()->dispatch(new MarkStopwatchPersonDone(Uuid::fromString($id), self::OWNER_USER, $this->personOf($id, null), 1_799_000));
        $frame = $browser->request('GET', $party, server: ['HTTP_TURBO_FRAME' => 'stopwatch-party']);
        self::assertSame('Aunt Zoe is done ' . PlayerFixture::PLAYER_REGULAR_NAME . ' is still puzzling', $this->row($frame));
        $window = $browser->request('GET', $party, server: self::WINDOW);
        self::assertSame(['You still puzzling', 'Aunt Zoe no phone done', PlayerFixture::PLAYER_REGULAR_NAME . ' still puzzling'], $this->lines($window));
        self::assertStringNotContainsString('29:59', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $window->filter('[data-controller="stopwatch-person-done"]'), 'only the owner stops her');
        self::assertSame(['replace'], $window->filter('form[action*="/stopwatch-leave/"]')->extract(['data-turbo-action']), 'Back does not show the same clock again');
        $browser->request('GET', $party);
        self::assertResponseRedirects('/en/stopwatch/' . $id);

        // Eva is done too: now everybody's time
        $this->stop($mine, 1_500);
        $page = $browser->request('GET', '/en/stopwatch/' . $mine);
        self::assertSame(['You fastest 25:00', 'Aunt Zoe no phone 29:59', PlayerFixture::PLAYER_REGULAR_NAME . ' still puzzling'], $this->lines($page));
        self::assertSame('Add my time', $page->filter('[data-stopwatch-target="finishLink"]')->text());

        // The owner stops who has no phone
        TestingLogin::asPlayer($browser, self::OWNER);
        $window = $browser->request('GET', $party, server: self::WINDOW);
        self::assertSame('/api/stopwatch/' . $id . '/people/' . $this->personOf($id, null) . '/done', $window->filter('[data-controller="stopwatch-person-done"]')->attr('data-stopwatch-person-done-url-value'));
        self::assertSame(['/en/stopwatch-people/' . $id . '/code', '/en/stopwatch-people/' . $id], $window->filter('.swp-party-ways a')->extract(['href']));

        // Nobody's business
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', $party, server: self::WINDOW);
        self::assertResponseStatusCodeSame(404);
        $frame = $browser->request('GET', $party, server: ['HTTP_TURBO_FRAME' => 'stopwatch-party']);
        self::assertSame('', $frame->filter('turbo-frame')->text());
    }

    /** Saved, there is no clock any more: the list stays, and the page of a fresh stopwatch leads back while anybody puzzles */
    public function testWhatIsLeftOnceItIsSaved(): void
    {
        $browser = $this->browser();
        [$id, $mine] = $this->started(startedAgo: 3600);
        $this->bus()->dispatch(new MarkStopwatchPersonDone(Uuid::fromString($id), self::OWNER_USER, $this->personOf($id, null), 3_000_000));
        $this->stop($id, 2_700);
        $timeId = Uuid::uuid7();
        $this->bus()->dispatch(new AddPuzzleSolvingTime($timeId, self::OWNER_USER, PuzzleFixture::PUZZLE_500_02, null, '00:45:00', null, null, [], null, false, false));
        $this->database()->executeStatement("UPDATE stopwatch SET status = 'finished' WHERE id = ?", [$id]);

        $page = $browser->request('GET', '/en/stopwatch/' . $id);
        self::assertSame('You are done ' . self::EVA_NAME . ' is still puzzling', $page->filter('[data-testid="stopwatch-party-head"]')->text());
        self::assertSame(['You fastest 45:00', 'Aunt Zoe no phone 50:00', self::EVA_NAME . ' still puzzling'], $this->lines($page));
        self::assertSame('/en/result/' . $timeId->toString(), $page->filter('.swp-party-end .btn')->attr('href'));
        self::assertCount(0, $page->filter('[data-controller="stopwatch"]'));

        $shelf = static fn (): array => $browser->request('GET', '/en/stopwatch?new=1')->filter('[data-testid="stopwatch-going-on"] .stopwatch-shelf-status')->each(static fn (Crawler $row): string => $row->text());
        self::assertSame(['2 of 3 are done'], $shelf());

        // Secret meanwhile: the list stays, its puzzle is named nowhere
        $name = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = ?', [PuzzleFixture::PUZZLE_500_02]);
        self::assertIsString($name);
        $named = static fn (string $address): bool => str_contains($browser->request('GET', $address)->filter('.stopwatch-page')->html(), $name);
        self::assertTrue($named('/en/stopwatch/' . $id));
        self::assertTrue($named('/en/stopwatch?new=1'));
        $this->database()->executeStatement("UPDATE puzzle SET hide_until = '2100-01-01', approved = false, added_by_user_id = NULL WHERE id = ?", [PuzzleFixture::PUZZLE_500_02]);
        self::assertFalse($named('/en/stopwatch/' . $id));
        self::assertCount(1, $browser->getCrawler()->filter('[data-testid="stopwatch-saved"] [data-testid="stopwatch-party-list"]'));
        self::assertFalse($named('/en/stopwatch?new=1'));
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = NULL, approved = true WHERE id = ?', [PuzzleFixture::PUZZLE_500_02]);

        $this->stop($mine, 3_500);
        self::assertSame([], $shelf());
        self::assertSame('Everybody is done! Well puzzled, all of you.', $browser->request('GET', '/en/stopwatch/' . $id)->filter('[data-testid="stopwatch-party-head"]')->text());

        // Who comes late still gets in when the owner has saved
        $browser->request('GET', '/en/stopwatch-people/' . $id . '/code', server: self::WINDOW);
        self::assertResponseIsSuccessful();
        $this->clock()->sleep(12 * 3600);
        $browser->request('GET', '/en/stopwatch-people/' . $id . '/code', server: self::WINDOW);
        self::assertResponseStatusCodeSame(404);
    }

    public function testWhoComesLateSeesTheClockRun(): void
    {
        $browser = $this->browser();
        [$id] = $this->started(startedAgo: 240);
        $code = $this->joinCodeOf($id);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $page = $browser->request('GET', '/s/' . $code);
        self::assertResponseIsSuccessful();
        self::assertSame('00:04:00', $page->filter('.stopwatch-digits')->text());
        self::assertSame('240000', $page->filter('[data-controller="stopwatch-waiting"]')->attr('data-stopwatch-waiting-runs-for-value'));
        self::assertSame(
            PlayerFixture::PLAYER_REGULAR_NAME . ' and 2 more are puzzling Started together, 14:00 Your clock counts from the same start.',
            str_replace("\u{202f}", ' ', implode(' ', $page->filter('.swj-who__words')->children()->each(static fn (Crawler $line): string => $line->text()))),
        );
    }

    /** Deleted, blocked, never there: one sentence, it must not tell which */
    public function testAStopwatchThatIsNotThereSaysOneSentence(): void
    {
        $browser = $this->browser();
        [$blocked, $mine] = $this->started(startedAgo: 60);
        $this->bus()->dispatch(new BlockUser(blockerId: self::OWNER, blockedId: self::EVA));
        TestingLogin::asPlayer($browser, self::EVA);
        $said = [];

        foreach ([$blocked, Uuid::uuid7()->toString()] as $id) {
            $browser->request('GET', '/en/stopwatch/' . $id);
            self::assertResponseRedirects('/en/stopwatch');
            $browser->followRedirect();
            // Her own clock runs, so the Stopwatch page leads on to it
            self::assertResponseRedirects('/en/stopwatch/' . $mine);
            $said[] = $browser->followRedirect()->filter('[data-flash="info"]')->text();
        }

        self::assertCount(1, array_unique($said));
        self::assertStringContainsString('This stopwatch is no longer there.', $said[0]);

        // Her own clock goes on, without the others
        $page = $browser->request('GET', '/en/stopwatch/' . $mine);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-controller="stopwatch-party"]'));
    }

    /**
     * The owner, Aunt Zoe without a phone, and Eva with hers
     *
     * @return array{string, string} the stopwatch, and Eva's own one
     */
    private function started(int $startedAgo): array
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        $this->bus()->dispatch(new JoinStopwatch(Uuid::fromString($id), self::EVA_USER, StopwatchJoinCode::hashOf($code)));
        $this->bus()->dispatch(new StartStopwatch(Uuid::fromString($id), self::OWNER_USER, null));
        $this->clock()->sleep($startedAgo === 0 ? 0 : $startedAgo + 4);
        $own = $this->database()->fetchOne('SELECT own_stopwatch_id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id = ?', [$id, self::EVA]);
        self::assertIsString($own);

        return [$id, $own];
    }

    private function stop(string $stopwatchId, int $afterSeconds): void
    {
        $this->database()->executeStatement(
            "UPDATE stopwatch SET status = 'paused', laps = jsonb_build_array(jsonb_build_object('start', laps->0->>'start', 'end', to_char((laps->0->>'start')::timestamp + make_interval(secs => ?), 'YYYY-MM-DD HH24:MI:SS.MS'))) WHERE id = ?",
            [$afterSeconds, $stopwatchId],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function personOf(string $stopwatchId, null|string $playerId): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id IS NOT DISTINCT FROM ?', [$stopwatchId, $playerId]);
        self::assertIsString($id);

        return $id;
    }

    private function row(Crawler $page): string
    {
        $row = $page->filter('[data-testid="stopwatch-party-row"]');

        return $row->filter('.swp-with__names')->text() . ' ' . $row->filter('.swp-with__when')->text();
    }

    /**
     * @return list<string> what a line shows, its words apart
     */
    private function lines(Crawler $page): array
    {
        return $page->filter('[data-testid="stopwatch-party-list"] .swp-row')->each(static fn (Crawler $line): string => implode(' ', $line->filter('.swp-row__name, .swp-row__meta, .swp-pace')->each(static fn (Crawler $part): string => trim($part->text()))));
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function clock(): MockClock
    {
        /** @var MockClock $clock the test environment's clock (config/services_test.php) */
        $clock = self::getContainer()->get(ClockInterface::class);

        return $clock;
    }

    private function browser(): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, self::OWNER);

        return $browser;
    }
}
