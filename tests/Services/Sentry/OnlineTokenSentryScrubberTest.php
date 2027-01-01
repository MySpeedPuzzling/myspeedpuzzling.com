<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use PHPUnit\Framework\TestCase;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\TransactionContext;
use SpeedPuzzling\Web\Services\Logging\OnlineTokenRedactor;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCookie;
use SpeedPuzzling\Web\Services\Sentry\OnlineTokenSentryScrubber;
use Symfony\Component\HttpFoundation\RequestStack;

use function Sentry\startTransaction;

/**
 * Nothing sent to Sentry carries a personal link's token - `send_default_pii` sends the URL, the headers (the phone's
 * Referer is its competition page) and the body.
 */
final class OnlineTokenSentryScrubberTest extends TestCase
{
    private const string TOKEN = '2ConnectedTestCupToken';

    public function testAnErrorEventIsScrubbedEverywhere(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/api/compete/' . self::TOKEN . '/events',
            'method' => 'POST',
            'headers' => ['Referer' => ['https://myspeedpuzzling.com/en/compete/' . self::TOKEN], 'Accept' => ['application/json']],
        ]);
        $event->setMessage('Failed for /api/compete/%s/media', [self::TOKEN], 'Failed for /api/compete/' . self::TOKEN . '/media');
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException('No route found for "GET /api/compete/' . self::TOKEN . '/x"'))]);
        $event->setExtra(['url' => '/soutezit/' . self::TOKEN]);
        $event->setTags(['route_path' => '/en/compete/' . self::TOKEN]);
        $event->setContext('trace', ['data' => ['http.url' => '/api/compete/' . self::TOKEN . '/state']]);
        $event->setTransaction('GET /api/compete/' . self::TOKEN . '/state');
        $event->setBreadcrumb([
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', 'GET /en/compete/' . self::TOKEN, ['url' => '/api/compete/' . self::TOKEN . '/heartbeat']),
        ]);

        $scrubbed = (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($event, null);

        $everything = (string) json_encode([
            $scrubbed->getRequest(),
            $scrubbed->getMessage(),
            $scrubbed->getMessageParams(),
            $scrubbed->getMessageFormatted(),
            array_map(static fn (ExceptionDataBag $exception): string => $exception->getValue(), $scrubbed->getExceptions()),
            $scrubbed->getExtra(),
            $scrubbed->getTags(),
            $scrubbed->getContexts(),
            $scrubbed->getTransaction(),
            array_map(static fn (Breadcrumb $breadcrumb): array => [$breadcrumb->getMessage(), $breadcrumb->getMetadata()], $scrubbed->getBreadcrumbs()),
        ], JSON_UNESCAPED_SLASHES);

        self::assertStringNotContainsString(self::TOKEN, $everything);
        self::assertStringContainsString('/api/compete/[redacted]/events', $everything);
        self::assertStringContainsString('/en/compete/[redacted]', $everything);
        self::assertStringContainsString('application/json', $everything);
    }

    /**
     * A personal claim link (participant-linking.md §6.5, R4): the page, the link without a language and the sign-in page
     * coming back to it - in the request, the Referer, the transaction and wherever else the token stands
     */
    public function testAClaimLinksEventIsScrubbedEverywhere(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/en/claim/' . self::TOKEN,
            'method' => 'POST',
            'headers' => ['Referer' => ['https://myspeedpuzzling.com/en/login?return=%2Fen%2Fclaim%2F' . self::TOKEN]],
        ]);
        $event->setTransaction('GET /claim/' . self::TOKEN);
        $event->setExtra(['token' => self::TOKEN]);

        $scrubbed = (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($event, null);

        $everything = (string) json_encode([$scrubbed->getRequest(), $scrubbed->getTransaction(), $scrubbed->getExtra()], JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString(self::TOKEN, $everything);
        self::assertStringContainsString('/en/claim/[redacted]', $everything);
        self::assertSame('GET /claim/[redacted]', $scrubbed->getTransaction());
    }

    /**
     * The event's join link (join-link.md §3.4): its token in the path, and the personal link the join cookie holds -
     * the cookie, and that token wherever else it stands (a statement, the extra)
     */
    public function testAJoinPagesEventIsScrubbedEverywhere(): void
    {
        $personal = 'AnonymousTestCupToken2';
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/en/join/' . self::TOKEN,
            'method' => 'POST',
            'cookies' => [OnlineJoinCookie::NAME => $personal],
            'headers' => ['Referer' => ['https://myspeedpuzzling.com/join/' . self::TOKEN]],
        ]);
        $event->setTransaction('POST /pripojit/' . self::TOKEN);
        $event->setExtra(['sql' => 'WHERE online_token = ' . $personal]);

        $scrubbed = (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($event, null);

        $everything = (string) json_encode([$scrubbed->getRequest(), $scrubbed->getTransaction(), $scrubbed->getExtra()], JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString(self::TOKEN, $everything);
        self::assertStringNotContainsString($personal, $everything);
        self::assertStringContainsString('/en/join/[redacted]', $everything);
    }

    /**
     * The venue's QR code (venue.md §3 "As built: the door"): its key in the address (`?k=`, also in the query string and a
     * Referer), and that key wherever else it stands - the cookie it went into, a statement - even with no request on
     * the stack (a worker, a late flush)
     */
    public function testAVenueQrCodesKeyIsScrubbedEverywhere(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/play/riverbend?k=' . self::TOKEN,
            'method' => 'GET',
            'query_string' => 'k=' . self::TOKEN,
            'cookies' => ['msp_venue_key' => self::TOKEN],
            'headers' => ['Referer' => ['https://myspeedpuzzling.com/en/play/riverbend?event=x&k=' . self::TOKEN]],
        ]);
        $event->setTransaction('GET /play/{slug}');
        $event->setExtra(['sql' => 'door key ' . self::TOKEN]);

        $scrubbed = (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($event, null);

        $everything = (string) json_encode([$scrubbed->getRequest(), $scrubbed->getTransaction(), $scrubbed->getExtra()], JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString(self::TOKEN, $everything);
        self::assertStringContainsString('/play/riverbend?k=[redacted]', $everything);
    }

    /**
     * The e-mailed account deletion and password reset links: `send_default_pii` sends their URL (the token is the path)
     * and a Referer pointing at them
     */
    public function testAnAccountLinksEventIsScrubbedEverywhere(): void
    {
        foreach (['/delete-account/', '/password-reset/', '/s/'] as $path) {
            $token = bin2hex(random_bytes(32));
            $event = Event::createEvent();
            $event->setRequest([
                'url' => 'https://myspeedpuzzling.com' . $path . $token,
                'method' => 'POST',
                'headers' => ['Referer' => ['https://myspeedpuzzling.com' . $path . $token]],
                'data' => ['_token' => 'csrf-token', 'confirm' => '1'],
            ]);
            $event->setTransaction('POST ' . $path . $token);
            $event->setExceptions([new ExceptionDataBag(new \RuntimeException('Failed for ' . $path . $token))]);
            $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', 'GET ' . $path . $token)]);

            $scrubbed = (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($event, null);

            $everything = (string) json_encode([
                $scrubbed->getRequest(),
                $scrubbed->getTransaction(),
                array_map(static fn (ExceptionDataBag $exception): string => $exception->getValue(), $scrubbed->getExceptions()),
                array_map(static fn (Breadcrumb $breadcrumb): null|string => $breadcrumb->getMessage(), $scrubbed->getBreadcrumbs()),
            ], JSON_UNESCAPED_SLASHES);

            self::assertStringNotContainsString($token, $everything, $path);
            self::assertStringContainsString($path . '[redacted]', $everything, $path);
            self::assertSame('POST ' . $path . '[redacted]', $scrubbed->getTransaction(), $path);
        }
    }

    public function testATransactionsSpansAreScrubbed(): void
    {
        $span = startTransaction(TransactionContext::make())->startChild(
            SpanContext::make()
                ->setDescription('POST /api/compete/' . self::TOKEN . '/heartbeat')
                ->setData(['url' => 'https://myspeedpuzzling.com/api/compete/' . self::TOKEN . '/heartbeat']),
        );
        $transaction = Event::createTransaction();
        $transaction->setSpans([$span]);

        (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($transaction, null);

        self::assertSame('POST /api/compete/[redacted]/heartbeat', $span->getDescription());
        self::assertSame(['url' => 'https://myspeedpuzzling.com/api/compete/[redacted]/heartbeat'], $span->getData());
    }

    /**
     * PHP keeps the arguments of every frame (`zend.exception_ignore_args` is off) and Sentry sends them: the
     * controller's and OnlineAccess::forToken()'s `$token` among them
     */
    public function testTheArgumentsOfAnExceptionsFramesAreScrubbed(): void
    {
        $frames = new Stacktrace([
            new Frame('Symfony\\Component\\HttpKernel\\HttpKernel::handleRaw', 'vendor/symfony/http-kernel/HttpKernel.php', 181, vars: ['request' => 'Object Symfony\\Component\\HttpFoundation\\Request']),
            new Frame('SpeedPuzzling\\Web\\Controller\\Compete\\ApiStateController::__invoke', 'src/Controller/Compete/ApiStateController.php', 60, vars: ['request' => 'Object Symfony\\Component\\HttpFoundation\\Request', 'token' => self::TOKEN]),
            new Frame('SpeedPuzzling\\Web\\Services\\OnlineRounds\\OnlineAccess::forToken', 'src/Services/OnlineRounds/OnlineAccess.php', 40, vars: ['token' => self::TOKEN, 'nested' => ['path' => '/en/compete/' . self::TOKEN]]),
        ]);
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://myspeedpuzzling.com/api/compete/' . self::TOKEN . '/state']);
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException('Connection refused'), $frames)]);

        (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($event, null);

        self::assertSame(
            [
                ['request' => 'Object Symfony\\Component\\HttpFoundation\\Request'],
                ['request' => 'Object Symfony\\Component\\HttpFoundation\\Request', 'token' => '[redacted]'],
                ['token' => '[redacted]', 'nested' => ['path' => '/en/compete/[redacted]']],
            ],
            array_map(static fn (Frame $frame): array => $frame->getVars(), $frames->getFrames()),
        );
    }

    /**
     * Captured after the response (kernel.terminate, a worker) the event has no request - a link's path in a frame
     * tells the token, a message's own stack trace is scrubbed too
     */
    public function testATokenKnownOnlyFromAFramesPathIsRedactedInTheOtherFrames(): void
    {
        $frames = new Stacktrace([
            new Frame('Symfony\\Component\\Routing\\Matcher\\UrlMatcher::match', 'vendor/symfony/routing/Matcher/UrlMatcher.php', 80, vars: ['pathinfo' => '/api/compete/' . self::TOKEN . '/media']),
            new Frame('SpeedPuzzling\\Web\\Services\\OnlineRounds\\OnlineAccess::forToken', 'src/Services/OnlineRounds/OnlineAccess.php', 40, vars: ['token' => self::TOKEN]),
        ]);
        $event = Event::createEvent();
        $event->setMessage('Something slow');
        $event->setStacktrace($frames);

        (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeSend()($event, null);

        self::assertSame(
            [['pathinfo' => '/api/compete/[redacted]/media'], ['token' => '[redacted]']],
            array_map(static fn (Frame $frame): array => $frame->getVars(), $frames->getFrames()),
        );
    }

    public function testABreadcrumbIsScrubbedOnItsWay(): void
    {
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'request', 'Matched route for /api/compete/' . self::TOKEN . '/state', ['request_uri' => '/api/compete/' . self::TOKEN . '/state']);

        $scrubbed = (new OnlineTokenSentryScrubber(new OnlineTokenRedactor(new RequestStack())))->beforeBreadcrumb()($breadcrumb);

        self::assertSame('Matched route for /api/compete/[redacted]/state', $scrubbed->getMessage());
        self::assertSame(['request_uri' => '/api/compete/[redacted]/state'], $scrubbed->getMetadata());
    }
}
