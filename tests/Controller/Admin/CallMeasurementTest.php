<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Controller\Admin\CallMeasurement\SaveCallMeasurementResultController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The call's measuring page: behind its switch, for admins only, never indexed; a phone and the pictures' computer find
 * each other through one open run, and its end empties the meeting.
 */
final class CallMeasurementTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function setUp(): void
    {
        parent::setUp();
        RealtimeKitHttpMock::reset();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'phone' => ['GET', '/admin/call'];
        yield 'pictures' => ['GET', '/admin/call/pictures'];
        yield 'run' => ['POST', '/admin/call/run'];
        yield 'result' => ['POST', '/admin/call/result'];
        yield 'results' => ['GET', '/admin/call/results'];
    }

    #[DataProvider('addresses')]
    public function testSwitchedOffNobodyFindsIt(string $method, string $address): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request($method, $address);

        self::assertResponseStatusCodeSame(404);
    }

    #[DataProvider('addresses')]
    public function testOnlyAnAdminGetsIn(string $method, string $address): void
    {
        $this->overrideFeatureFlagEnv('ONLINE_CALL_MEASUREMENT', true);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request($method, $address);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], RealtimeKitHttpMock::requests());
    }

    public function testBothPagesOpenAndAreNeverIndexed(): void
    {
        $browser = $this->adminBrowser();

        foreach (['/admin/call' => 'call-measurement-phone', '/admin/call/pictures' => 'call-measurement-pictures'] as $address => $controller) {
            $crawler = $browser->request('GET', $address);

            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
            self::assertCount(1, $crawler->filter(sprintf('[data-controller~="%s"]', $controller)));

            if ($address === '/admin/call') {
                // Shown only when this browser has a finished run
                self::assertCount(1, $crawler->filter('form button[type="button"][data-call-measurement-phone-target="last"][data-action="call-measurement-phone#showLast"][hidden]'));
            }
        }

        // Said only once a run is there and the browser gives no sound
        self::assertCount(1, $crawler->filter('[data-call-measurement-pictures-target="silent"][hidden] button[data-action="call-measurement-pictures#startVoice"]'));
    }

    public function testThePhoneAndThePicturesMeetInOneRun(): void
    {
        $browser = $this->adminBrowser();

        self::assertNull($this->ask($browser, ['do' => 'look', 'from' => 'pictures'])['run']);

        $run = $this->ask($browser, ['do' => 'start', 'from' => 'phone', 'mode' => 'short', 'codec' => 'VP8', 'detection' => true])['run'];
        self::assertIsArray($run);
        self::assertSame(['id', 'mode', 'codec', 'detection'], array_keys($run));

        $seen = $this->ask($browser, ['do' => 'look', 'from' => 'pictures']);
        self::assertSame($run, $seen['run']);
        self::assertNull($seen['other']);

        $host = $this->ask($browser, ['do' => 'key', 'from' => 'pictures', 'run' => $run['id'], 'as' => 'host'])['key'];
        $picture = $this->ask($browser, ['do' => 'key', 'from' => 'pictures', 'run' => $run['id'], 'as' => 'picture'])['key'];
        self::assertIsArray($host);
        self::assertIsArray($picture);
        self::assertIsString($host['identity']);
        self::assertIsString($picture['identity']);
        self::assertStringStartsWith('h:', $host['identity']);
        self::assertStringStartsWith('p:', $picture['identity']);

        $this->ask($browser, ['do' => 'beat', 'from' => 'pictures', 'run' => $run['id'], 'says' => ['identities' => [$host['identity']]]]);
        $phone = $this->ask($browser, ['do' => 'beat', 'from' => 'phone', 'run' => $run['id'], 'says' => ['step' => 'none']]);
        self::assertSame(['identities' => [$host['identity']]], $phone['other']);
        self::assertSame(['step' => 'none'], $this->ask($browser, ['do' => 'look', 'from' => 'pictures'])['other']);

        self::assertNull($this->ask($browser, ['do' => 'end', 'from' => 'phone', 'run' => $run['id']])['run']);
        self::assertNull($this->ask($browser, ['do' => 'look', 'from' => 'pictures'])['run']);
        self::assertCount(2, array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'));
    }

    public function testAForeignPageCannotStartARun(): void
    {
        $browser = $this->adminBrowser();

        $browser->request('POST', '/admin/call/run', server: ['CONTENT_TYPE' => 'application/json'], content: '{"do":"start","mode":"short","codec":"VP8"}');

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], RealtimeKitHttpMock::requests());
    }

    public function testAResultOfARunLongClosedIsSavedAndListedAndSentAgainWipesNothing(): void
    {
        $browser = $this->adminBrowser();
        $result = [
            'runId' => '0123456789ab',
            'mode' => 'short',
            'codec' => 'VP8',
            'detection' => true,
            'startedAtMs' => 1_798_700_000_000,
            'durationSeconds' => 1440,
            'text' => 'Call measurement, the first text <b>',
            'phoneName' => ' The cheap one ',
            'batteryBefore' => 79,
        ];
        self::assertSame(['saved' => true], $this->ask($browser, $result, '/admin/call/result'));
        $again = ['text' => 'the second text', 'phoneName' => '', 'batteryBefore' => null, 'batteryAfter' => 66, 'warmth' => 'warm'];
        self::assertSame(['saved' => true], $this->ask($browser, [...$result, ...$again], '/admin/call/result'));
        self::assertSame(['saved' => true], $this->ask($browser, [...$result, 'runId' => 'ba9876543210', 'startedAtMs' => 1_798_600_000_000, 'phoneName' => null], '/admin/call/result'));

        $crawler = $browser->request('GET', '/admin/call/results');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        $rows = $crawler->filter('[data-testid="call-measurement-result"]');
        self::assertCount(2, $rows);
        self::assertSame('The cheap one', $rows->eq(0)->filter('strong')->text());
        self::assertStringContainsString('24 min', $rows->eq(0)->text());
        self::assertStringContainsString('Battery: 79 % before, 66 % after. Warmth: warm.', $rows->eq(0)->text());
        self::assertSame('the second text', $rows->eq(0)->filter('pre')->text());
        self::assertSame('Phone not told', $rows->eq(1)->filter('strong')->text());
        self::assertSame('Call measurement, the first text <b>', $rows->eq(1)->filter('pre')->text());
        self::assertSame([], RealtimeKitHttpMock::requests(), 'the run is not asked for');
    }

    /**
     * @param array<string, mixed> $wrong
     */
    #[DataProvider('wrongResults')]
    public function testAWrongResultIsRefused(array $wrong): void
    {
        $browser = $this->adminBrowser();
        $this->send($browser, '/admin/call/result', [
            'runId' => '0123456789ab',
            'mode' => 'short',
            'codec' => 'VP8',
            'detection' => true,
            'startedAtMs' => 1_798_700_000_000,
            'durationSeconds' => 1440,
            'text' => 'text',
            ...$wrong,
        ]);

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function wrongResults(): iterable
    {
        yield 'no run id of ours' => [['runId' => 'old-run']];
        yield 'unknown mode' => [['mode' => 'forever']];
        yield 'no text' => [['text' => ' ']];
        yield 'too long' => [['text' => str_repeat('a', SaveCallMeasurementResultController::TEXT_BYTES_AT_MOST + 1)]];
    }

    public function testAForeignPageCannotSaveAResult(): void
    {
        $browser = $this->adminBrowser();

        $browser->request('POST', '/admin/call/result', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertResponseStatusCodeSame(403);
    }

    private function adminBrowser(): KernelBrowser
    {
        $this->overrideFeatureFlagEnv('ONLINE_CALL_MEASUREMENT', true);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        // The pool is on disk: a run that a broken test left open is none of this one's
        self::getContainer()->get('call_measurement_cache')->clear();

        return $browser;
    }

    /**
     * @param array<string, mixed> $what
     *
     * @return array<mixed>
     */
    private function ask(KernelBrowser $browser, array $what, string $address = '/admin/call/run'): array
    {
        $this->send($browser, $address, $what);

        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }

    /**
     * @param array<string, mixed> $what
     */
    private function send(KernelBrowser $browser, string $address, array $what): void
    {
        $browser->request('POST', $address, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_' . str_replace('-', '_', strtoupper(OfficialResultsApi::CSRF_HEADER)) => 'csrf-token',
        ], content: json_encode($what, JSON_THROW_ON_ERROR));
    }
}
