<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Message\ResetStopwatch;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchToJoin;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A stopwatch where everybody has their own time, over its addresses
 */
final class StopwatchPartyControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;
    use StopwatchesToJoin;

    /** Who is asking, and the stopwatch. Every phone that waits asks every few seconds: one more is a bug to explain */
    private const int STATEMENTS = 2;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testAPhoneThatWaitsHearsOfTheStartAndFindsItsOwnClock(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $browser = self::createClient();
        [$id, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new JoinStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, StopwatchJoinCode::hashOf($code)));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $now = (int) TestClock::now()->format('Uv');

        $waiting = $this->asked($browser, $id . '/party');
        self::assertSame(['stopwatchId', 'startsAtMs', 'ownStopwatchId', 'mark', 'serverNowMs'], array_keys($waiting), 'no name, no puzzle');
        self::assertSame([$id, null, null, $now], [$waiting['stopwatchId'], $waiting['startsAtMs'], $waiting['ownStopwatchId'], $waiting['serverNowMs']]);
        self::assertStringContainsString('no-store, private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame(self::STATEMENTS, $this->queryCount($browser));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_REGULAR_USER_ID, null));

        $started = $this->asked($browser, $id . '/party');
        self::assertSame($now + 4000, $started['startsAtMs']);
        self::assertNotSame($waiting['mark'], $started['mark']);
        self::assertSame(self::STATEMENTS, $this->queryCount($browser));
        $own = $started['ownStopwatchId'];
        self::assertIsString($own);

        // The address the code led to leads on to it, and the button of the code's own page to that. It is an ordinary stopwatch, with a solo result
        $already = $browser->request('GET', '/s/' . $code)->filter('[data-testid="stopwatch-joined-already"] a');
        self::assertSame('/en/stopwatch/' . $id, $already->attr('href'));
        $browser->request('GET', '/en/stopwatch/' . $id);
        self::assertResponseRedirects('/en/stopwatch/' . $own);
        $browser->followRedirect();
        self::assertResponseIsSuccessful();
    }

    /**
     * A phone that slept, or has no live topic, knows only the old stopwatch: who joined is still in it. For everybody else, and once it is
     * over, the answer is the same one whatever happened
     */
    public function testWhoJoinedIsLedOnAfterBackToZero(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $browser = self::createClient();
        $browser->disableReboot();
        [$id, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['Aunt Zoe']);
        $uuid = Uuid::fromString($id);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new JoinStopwatch($uuid, PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, StopwatchJoinCode::hashOf($code)));
        $person = self::getContainer()->get(GetStopwatchToJoin::class)->byId($id, PlayerFixture::PLAYER_WITH_STRIPE)?->personId;
        $zoe = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id IS NULL', [$id]);
        self::assertIsString($zoe);
        $bus->dispatch(new SetStopwatchBackToZero($uuid, $new = Uuid::uuid7(), PlayerFixture::PLAYER_REGULAR_USER_ID));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame($new->toString(), $this->asked($browser, $id . '/party?person=' . $person)['stopwatchId']);
        self::assertSame(self::STATEMENTS, $this->queryCount($browser), implode("\n---\n", $this->executedSql($browser)));

        // The page has its live cookie for as long as a sign-in lasts: a stopwatch set up in the morning still hears of the start at night
        self::assertNull($this->liveCookie($browser));
        $browser->request('GET', '/en/stopwatch/' . $new->toString());
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(29 * 86_400, $this->liveCookie($browser)?->getMaxAge());

        $nothing = [];
        $ask = static function (string $address) use ($browser, &$nothing): void {
            $browser->request('GET', '/api/stopwatch/' . $address);
            $nothing[] = $browser->getResponse()->getStatusCode() . $browser->getResponse()->getContent();
        };
        $ask($id . '/party');
        $ask($id . '/party?person=' . $zoe);
        $ask(Uuid::uuid7()->toString() . '/party');
        $ask($id . '/party?person=nobody');
        // Another account with the right id, outside of it, and the owner, who is in it
        foreach ([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR] as $somebodyElse) {
            TestingLogin::asPlayer($browser, $somebodyElse);
            $ask($id . '/party?person=' . $person);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $bus->dispatch(new RemoveStopwatchPerson($new, PlayerFixture::PLAYER_REGULAR_USER_ID, (string) $person));
        $ask($id . '/party?person=' . $person);
        $bus->dispatch(new ResetStopwatch($new, PlayerFixture::PLAYER_REGULAR_USER_ID));
        $ask($id . '/party?person=' . $person);

        self::assertSame(['404{"ok":false}'], array_values(array_unique($nothing)));
    }

    public function testTheOwnersTimeIsASoloResultToo(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $browser = self::createClient();
        [$id] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE stopwatch SET status = \'paused\', laps = \'[{"start": "2026-01-01 10:00:00.000", "end": "2026-01-01 11:00:00.000"}]\' WHERE id = ?', [$id]);

        foreach (['each' => false, 'own' => true] as $kind => $isGroup) {
            $database->executeStatement('UPDATE stopwatch SET kind = ? WHERE id = ?', [$kind, $id]);
            $browser->request('GET', '/en/save-stopwatch/' . $id);
            self::assertResponseIsSuccessful();
            self::assertSame($isGroup, str_contains((string) $browser->getResponse()->getContent(), 'Aunt Zoe'), $kind);
        }
    }

    public function testTheOwnerStopsSomebodyAndGoesBackToZero(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $browser = self::createClient();
        [$id, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['Aunt Zoe']);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new JoinStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, StopwatchJoinCode::hashOf($code)));
        $bus->dispatch(new StartStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_REGULAR_USER_ID, null, 60_000));
        $database = self::getContainer()->get(Connection::class);
        $zoe = $database->fetchOne('SELECT id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id IS NULL', [$id]);
        self::assertIsString($zoe);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $done = '/api/stopwatch/' . $id . '/people/' . $zoe . '/done';

        foreach (['{"doneAfterMs": 40500}' => 40_500, '{"doneAfterMs": null}' => null] as $body => $stored) {
            self::assertSame(200, $this->send($browser, $done, $body));
            self::assertSame($stored, $database->fetchOne('SELECT done_after_milliseconds FROM stopwatch_person WHERE id = ?', [$zoe]));
        }

        foreach (['{}', '{"doneAfterMs": "1"}', 'nonsense'] as $body) {
            self::assertSame(400, $this->send($browser, $done, $body), $body);
        }

        // 56 seconds after the start it still goes back, once she has stopped it does not
        $database->executeStatement("UPDATE stopwatch SET status = 'paused' WHERE id = (SELECT own_stopwatch_id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id IS NOT NULL)", [$id]);
        $back = (string) json_encode(['newStopwatchId' => Uuid::uuid7()->toString()]);
        self::assertSame(409, $this->send($browser, '/api/stopwatch/' . $id . '/back-to-zero', $back));
        $database->executeStatement("UPDATE stopwatch SET status = 'running' WHERE id = (SELECT own_stopwatch_id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id IS NOT NULL)", [$id]);
        self::assertSame(200, $this->send($browser, '/api/stopwatch/' . $id . '/back-to-zero', $back));
    }

    private function liveCookie(KernelBrowser $browser): null|Cookie
    {
        return array_find($browser->getResponse()->headers->getCookies(), static fn (Cookie $cookie): bool => str_ends_with($cookie->getName(), 'mercure_access_token'));
    }

    /**
     * @return array{stopwatchId: string, startsAtMs: null|int, ownStopwatchId: null|string, mark: string, serverNowMs: int}
     */
    private function asked(KernelBrowser $browser, string $address): array
    {
        $this->startCountingQueries($browser);
        $browser->request('GET', '/api/stopwatch/' . $address);
        self::assertResponseIsSuccessful();
        /** @var array{stopwatchId: string, startsAtMs: null|int, ownStopwatchId: null|string, mark: string, serverNowMs: int} $answer */
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }

    private function send(KernelBrowser $browser, string $address, string $body): int
    {
        $browser->request('POST', $address, server: ['CONTENT_TYPE' => 'application/json'], content: $body);

        return $browser->getResponse()->getStatusCode();
    }
}
