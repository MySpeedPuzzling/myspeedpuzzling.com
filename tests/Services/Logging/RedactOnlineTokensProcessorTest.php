<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Logging;

use SpeedPuzzling\Web\Tests\TestClock;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Logging\OnlineTokenRedactor;
use SpeedPuzzling\Web\Services\Logging\RedactOnlineTokensProcessor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A log record of a link's request keeps no token - the router's "Matched route" is the usual one.
 */
final class RedactOnlineTokensProcessorTest extends TestCase
{
    private const string TOKEN = 'AnonymousTestCupToken2';

    public function testTheRoutersRecordOfALinksRequest(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/api/compete/' . self::TOKEN . '/heartbeat', 'POST');
        $request->attributes->set('_route', 'compete_api_heartbeat');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);
        $exception = new \RuntimeException('kept as it is');

        $record = (new RedactOnlineTokensProcessor(new OnlineTokenRedactor($requestStack)))(new LogRecord(
            datetime: TestClock::now(),
            channel: 'request',
            level: Level::Info,
            message: 'Matched route "compete_api_heartbeat" for /api/compete/' . self::TOKEN . '/heartbeat.',
            context: [
                'route' => 'compete_api_heartbeat',
                'route_parameters' => ['_route' => 'compete_api_heartbeat', 'token' => self::TOKEN],
                'request_uri' => 'http://localhost/api/compete/' . self::TOKEN . '/heartbeat',
                'exception' => $exception,
            ],
            extra: ['url' => '/api/compete/' . self::TOKEN . '/heartbeat'],
        ));

        self::assertSame('Matched route "compete_api_heartbeat" for /api/compete/[redacted]/heartbeat.', $record->message);
        self::assertSame(['_route' => 'compete_api_heartbeat', 'token' => '[redacted]'], $record->context['route_parameters']);
        self::assertSame('http://localhost/api/compete/[redacted]/heartbeat', $record->context['request_uri']);
        self::assertSame($exception, $record->context['exception']);
        self::assertSame(['url' => '/api/compete/[redacted]/heartbeat'], $record->extra);
    }

    /**
     * The personal link of a registration without an account (competitions-management/registration.md), in both spellings
     */
    public function testARegistrationLinkKeepsNoTokenInAnyLanguage(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/registrace/' . self::TOKEN);
        $request->attributes->set('_route', 'guest_registration_link');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);

        $record = (new RedactOnlineTokensProcessor(new OnlineTokenRedactor($requestStack)))(new LogRecord(
            datetime: TestClock::now(),
            channel: 'request',
            level: Level::Info,
            message: 'Matched route "guest_registration_link".',
            context: ['route_parameters' => ['token' => self::TOKEN]],
            extra: ['url' => '/registrace/' . self::TOKEN, 'referrer' => 'https://example.com/ja/registration/' . self::TOKEN],
        ));

        self::assertStringNotContainsString(self::TOKEN, (string) json_encode($record->toArray()));
    }

    /**
     * A pattern that fails (PCRE's limits) leaves a note, never the text with its token and never nothing at all
     */
    public function testATextThePatternsFailOnIsLeftOut(): void
    {
        $limit = (string) ini_get('pcre.backtrack_limit');
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $text = new OnlineTokenRedactor(new RequestStack())->redact('Open https://example.com/en/registration/' . self::TOKEN . ' to confirm.');
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }

        self::assertSame(OnlineTokenRedactor::UNREADABLE, $text);
    }

    /**
     * The claim page's request (participant-linking.md §6.5, R4) - its route is one of `participant_claim*`
     */
    public function testTheRoutersRecordOfAClaimLinksRequest(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/en/claim/' . self::TOKEN);
        $request->attributes->set('_route', 'participant_claim');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);

        $record = (new RedactOnlineTokensProcessor(new OnlineTokenRedactor($requestStack)))(new LogRecord(
            datetime: TestClock::now(),
            channel: 'request',
            level: Level::Info,
            message: 'Matched route "participant_claim".',
            context: [
                'route' => 'participant_claim',
                'route_parameters' => ['_route' => 'participant_claim', 'token' => self::TOKEN],
                'request_uri' => 'http://localhost/en/claim/' . self::TOKEN,
            ],
        ));

        self::assertSame(['_route' => 'participant_claim', 'token' => '[redacted]'], $record->context['route_parameters']);
        self::assertSame('http://localhost/en/claim/[redacted]', $record->context['request_uri']);
    }

    /**
     * An exception in the context stays the same object - its class decides the log level and whether Sentry wants it
     * - only its message and its previous ones' lose the token
     */
    public function testTheExceptionsOfARecordLoseTheTokenInPlace(): void
    {
        $previous = new \RuntimeException('No routes for "/api/compete/' . self::TOKEN . '/nothing".');
        $exception = new NotFoundHttpException('No route found for "GET http://localhost/api/compete/' . self::TOKEN . '/nothing"', $previous);
        $error = new \TypeError('The lookup of ' . self::TOKEN . ' failed');

        $record = (new RedactOnlineTokensProcessor(new OnlineTokenRedactor(new RequestStack())))(new LogRecord(
            datetime: TestClock::now(),
            channel: 'request',
            level: Level::Error,
            message: 'Uncaught PHP Exception Symfony\\Component\\HttpKernel\\Exception\\NotFoundHttpException: "No route found for "GET http://localhost/api/compete/' . self::TOKEN . '/nothing"" at RouterListener.php line 156',
            context: ['exception' => $exception, 'nested' => ['error' => $error]],
        ));

        self::assertSame($exception, $record->context['exception']);
        self::assertSame('No route found for "GET http://localhost/api/compete/[redacted]/nothing"', $exception->getMessage());
        self::assertSame('No routes for "/api/compete/[redacted]/nothing".', $previous->getMessage());
        // Known from a link's path elsewhere in the record
        self::assertSame('The lookup of [redacted] failed', $error->getMessage());
        self::assertStringNotContainsString(self::TOKEN, $record->message);
    }

    public function testARecordWithoutATokenIsTheSameRecord(): void
    {
        $record = new LogRecord(TestClock::now(), 'app', Level::Warning, 'Recording an online heartbeat failed', ['round_id' => 'x']);

        self::assertSame($record, (new RedactOnlineTokensProcessor(new OnlineTokenRedactor(new RequestStack())))($record));
    }
}
