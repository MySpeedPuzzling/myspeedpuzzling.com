<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Logging;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Logging\OnlineTokenRedactor;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueCheckInRepeat;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * No personal link's token in what is logged or reported (README §5.4: the token is the access right).
 */
final class OnlineTokenRedactorTest extends TestCase
{
    private const string TOKEN = '2ConnectedTestCupToken';
    private const string PROGRAM_TOKEN = 'aB3_-aB3_-aB3_-aB3_-aB3_-aB3_-aB3_-aB3_-xyz';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'the API' => ['POST https://myspeedpuzzling.com/api/compete/' . self::TOKEN . '/events', 'POST https://myspeedpuzzling.com/api/compete/[redacted]/events'];
        yield 'the page' => ['/en/compete/' . self::TOKEN, '/en/compete/[redacted]'];
        yield 'the page with a query' => ['/de/compete/' . self::TOKEN . '?x=1', '/de/compete/[redacted]?x=1'];
        yield 'the Czech page' => ['https://myspeedpuzzling.com/soutezit/' . self::TOKEN, 'https://myspeedpuzzling.com/soutezit/[redacted]'];
        yield 'the link without a language' => ['https://myspeedpuzzling.com/compete/' . self::TOKEN, 'https://myspeedpuzzling.com/compete/[redacted]'];
        yield 'the link without a language, URL-encoded' => ['/login?return=%2Fcompete%2F' . self::TOKEN, '/login?return=%2Fcompete%2F[redacted]'];
        yield 'the connect' => ['/cs/compete/' . self::TOKEN . '/connect', '/cs/compete/[redacted]/connect'];
        yield 'JSON-escaped' => ['{"url":"https:\/\/x\/api\/compete\/' . self::TOKEN . '\/state"}', '{"url":"https:\/\/x\/api\/compete\/[redacted]\/state"}'];
        yield 'URL-encoded' => ['/login?return=%2Fen%2Fcompete%2F' . self::TOKEN, '/login?return=%2Fen%2Fcompete%2F[redacted]'];
        yield 'a router message' => ['No route found for "GET http://localhost/api/compete/' . self::TOKEN . '/nothing"', 'No route found for "GET http://localhost/api/compete/[redacted]/nothing"'];
        yield 'two of them' => ['/api/compete/' . self::TOKEN . '/state and /en/compete/AnonymousTestCupToken2', '/api/compete/[redacted]/state and /en/compete/[redacted]'];
        yield 'not a token' => ['/api/compete/not-a-token/state', '/api/compete/not-a-token/state'];
        yield 'longer than a token' => ['/api/compete/' . self::TOKEN . 'x/state', '/api/compete/' . self::TOKEN . 'x/state'];
        yield 'another path' => ['/en/puzzle/' . self::TOKEN, '/en/puzzle/' . self::TOKEN];
        // A personal claim link (participant-linking.md §6.5, R4)
        yield 'the claim page' => ['https://myspeedpuzzling.com/en/claim/' . self::TOKEN, 'https://myspeedpuzzling.com/en/claim/[redacted]'];
        yield 'the claim page in Czech' => ['/cs/claim/' . self::TOKEN . '?x=1', '/cs/claim/[redacted]?x=1'];
        yield 'the claim link without a language' => ['https://myspeedpuzzling.com/claim/' . self::TOKEN, 'https://myspeedpuzzling.com/claim/[redacted]'];
        yield 'the answer "I am not playing"' => ['/en/claim/' . self::TOKEN . '/not-playing', '/en/claim/[redacted]/not-playing'];
        yield 'the team behind a personal link' => ['/registrace/' . self::TOKEN . '/tym/018d0005-0000-0000-0000-0000000000c2?do=add', '/registrace/[redacted]/tym/018d0005-0000-0000-0000-0000000000c2?do=add'];
        yield 'the claim page as a sign-in return' => ['/en/login?return=%2Fen%2Fclaim%2F' . self::TOKEN, '/en/login?return=%2Fen%2Fclaim%2F[redacted]'];
        yield 'the claim page JSON-escaped' => ['{"url":"https:\/\/x\/de\/claim\/' . self::TOKEN . '"}', '{"url":"https:\/\/x\/de\/claim\/[redacted]"}'];
        yield 'a router message of the claim page' => ['No route found for "POST http://localhost/claim/' . self::TOKEN . '"', 'No route found for "POST http://localhost/claim/[redacted]"'];
        yield 'another claim path' => ['/en/claim-oauth2-credentials/' . self::TOKEN, '/en/claim-oauth2-credentials/' . self::TOKEN];
        // The event's join link (join-link.md §3.4): locale-free, translated and Czech
        yield 'the join link' => ['https://myspeedpuzzling.com/join/' . self::TOKEN, 'https://myspeedpuzzling.com/join/[redacted]'];
        yield 'the join page' => ['/en/join/' . self::TOKEN . '?joined=x', '/en/join/[redacted]?joined=x'];
        yield 'the Czech join page' => ['/pripojit/' . self::TOKEN, '/pripojit/[redacted]'];
        yield 'the join page URL-encoded' => ['/login?return=%2Fde%2Fjoin%2F' . self::TOKEN, '/login?return=%2Fde%2Fjoin%2F[redacted]'];
        yield 'the private address for solving in advance' => ['/en/solve-ahead/' . self::TOKEN, '/en/solve-ahead/[redacted]'];
        yield 'its wait page' => ['/de/solve-ahead/wait/' . self::TOKEN . '?x', '/de/solve-ahead/wait/[redacted]?x'];
        yield 'the same in Czech' => ['/resit-predem/' . self::TOKEN, '/resit-predem/[redacted]'];
        yield 'its Czech wait page, URL-encoded' => ['/login?return=%2Fresit-predem%2Fcekani%2F' . self::TOKEN, '/login?return=%2Fresit-predem%2Fcekani%2F[redacted]'];
        yield 'another join path' => ['/en/join-us/' . self::TOKEN, '/en/join-us/' . self::TOKEN];
        // The venue's QR code (VenueDoorKeys): its key in the address, wherever the address stands
        yield 'the venue QR address' => ['https://myspeedpuzzling.com/play/riverbend?k=' . self::TOKEN, 'https://myspeedpuzzling.com/play/riverbend?k=[redacted]'];
        yield 'the venue QR key after another parameter' => ['/en/play/riverbend?event=x&k=' . self::TOKEN, '/en/play/riverbend?event=x&k=[redacted]'];
        yield 'the venue QR address URL-encoded' => ['/login?return=%2Fen%2Fplay%2Friverbend%3Fk%3D' . self::TOKEN, '/login?return=%2Fen%2Fplay%2Friverbend%3Fk%3D[redacted]'];
        yield 'the venue QR address encoded twice' => ['/login?return=%2Fx%3Freturn%3D%252Fplay%252Friverbend%253Fk%253D' . self::TOKEN, '/login?return=%2Fx%3Freturn%3D%252Fplay%252Friverbend%253Fk%253D[redacted]'];
        yield 'another parameter ending in k' => ['/en/puzzle?pack=' . self::TOKEN, '/en/puzzle?pack=' . self::TOKEN];
        // The Broadcast's program link for OBS (BroadcastLinkToken: 43 characters of base64url, `-` and `_` too)
        yield 'the program page' => ['https://myspeedpuzzling.com/program/' . self::PROGRAM_TOKEN . '?lang=cs', 'https://myspeedpuzzling.com/program/[redacted]?lang=cs'];
        yield 'its state' => ['GET /program/' . self::PROGRAM_TOKEN . '/state?page=x', 'GET /program/[redacted]/state?page=x'];
        yield 'the program page JSON-escaped' => ['{"programUrl":"https:\/\/x\/program\/' . self::PROGRAM_TOKEN . '"}', '{"programUrl":"https:\/\/x\/program\/[redacted]"}'];
        yield 'the program page URL-encoded' => ['/login?return=%2Fprogram%2F' . self::PROGRAM_TOKEN, '/login?return=%2Fprogram%2F[redacted]'];
        yield 'another program path' => ['/en/program-of-events/' . self::PROGRAM_TOKEN, '/en/program-of-events/' . self::PROGRAM_TOKEN];
        // A commentator seat's link (B3): the same kind of token
        yield 'a commentator seat' => ['https://myspeedpuzzling.com/broadcast-seat/' . self::PROGRAM_TOKEN . '?lang=cs', 'https://myspeedpuzzling.com/broadcast-seat/[redacted]?lang=cs'];
        yield 'its key' => ['POST /broadcast-seat/' . self::PROGRAM_TOKEN . '/key', 'POST /broadcast-seat/[redacted]/key'];
        yield 'a seat link JSON-escaped' => ['{"seatUrl":"https:\/\/x\/broadcast-seat\/' . self::PROGRAM_TOKEN . '"}', '{"seatUrl":"https:\/\/x\/broadcast-seat\/[redacted]"}'];
        // The personal page of a registration without an account (GuestRegistrationLinks)
        yield 'the registration link' => ['https://myspeedpuzzling.com/en/registration/' . self::TOKEN . '?x', 'https://myspeedpuzzling.com/en/registration/[redacted]?x'];
        yield 'the registration link in Czech, URL-encoded' => ['/login?return=%2Fregistrace%2F' . self::TOKEN, '/login?return=%2Fregistrace%2F[redacted]'];
        yield 'every kind of link in one text' => [
            '/ja/registration/' . self::TOKEN . ' /play/riverbend?k=' . self::TOKEN . ' /program/' . self::PROGRAM_TOKEN . ' /g/' . self::TOKEN . ' /delete-account/' . self::TOKEN,
            '/ja/registration/[redacted] /play/riverbend?k=[redacted] /program/[redacted] /g/[redacted] /delete-account/[redacted]',
        ];
    }

    #[DataProvider('texts')]
    public function testTokensInPathsAreRedacted(string $text, string $redacted): void
    {
        self::assertSame($redacted, (new OnlineTokenRedactor(new RequestStack()))->redact($text));
    }

    /**
     * On a link's own request its token is redacted wherever it stands - a statement's parameter, a route parameter
     */
    public function testTheCurrentLinksTokenIsRedactedAnywhere(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/api/compete/' . self::TOKEN . '/state');
        $request->attributes->set('_route', 'compete_api_state');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);
        $redactor = new OnlineTokenRedactor($requestStack);

        self::assertSame('WHERE online_token = [redacted]', $redactor->redact('WHERE online_token = ' . self::TOKEN));
        self::assertSame(
            ['route' => 'compete_api_state', 'route_parameters' => ['token' => '[redacted]', '_route' => 'compete_api_state'], 'id' => 7, 'nested' => ['deep' => ['[redacted]?']]],
            $redactor->redactValue(['route' => 'compete_api_state', 'route_parameters' => ['token' => self::TOKEN, '_route' => 'compete_api_state'], 'id' => 7, 'nested' => ['deep' => [self::TOKEN . '?']]]),
        );
    }

    /**
     * The claim page's own token (`participant_claim*` routes) is redacted wherever it stands too
     */
    public function testTheCurrentClaimLinksTokenIsRedactedAnywhere(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/en/claim/' . self::TOKEN, 'POST');
        $request->attributes->set('_route', 'participant_claim_confirm');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);

        self::assertSame('WHERE cp.claim_token = [redacted]', (new OnlineTokenRedactor($requestStack))->redact('WHERE cp.claim_token = ' . self::TOKEN));
    }

    /**
     * On the join page both its token and the personal link its cookie holds are redacted wherever they stand
     */
    public function testTheJoinPagesTokenAndItsCookiesLinkAreRedactedAnywhere(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/en/join/' . self::TOKEN, 'POST', cookies: [OnlineJoinCookie::NAME => 'AnonymousTestCupToken2']);
        $request->attributes->set('_route', 'online_join_page');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);
        $redactor = new OnlineTokenRedactor($requestStack);

        self::assertSame('WHERE online_join_token = [redacted]', $redactor->redact('WHERE online_join_token = ' . self::TOKEN));
        self::assertSame('WHERE online_token = [redacted]', $redactor->redact('WHERE online_token = AnonymousTestCupToken2'));
    }

    /**
     * Two devices (venue.md §4): the pairing code typed at /pair is in the request body Sentry sends - as typed and as
     * compared
     */
    public function testThePairingCodeTypedAtThePairPageIsRedactedAnywhere(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/en/pair', 'POST', ['code' => 'abc 234', '_token' => 'x']);
        $request->attributes->set('_route', 'online_pair_page');
        $requestStack->push($request);
        $redactor = new OnlineTokenRedactor($requestStack);

        self::assertSame('{"code":"[redacted]"} [redacted]', $redactor->redact('{"code":"abc 234"} ABC234'));

        $other = new RequestStack();
        $elsewhere = Request::create('/en/join/x', 'POST', ['code' => 'abc 234']);
        $elsewhere->attributes->set('_route', 'online_join_page');
        $other->push($elsewhere);
        self::assertSame('abc 234', (new OnlineTokenRedactor($other))->redact('abc 234'), 'only on the pairing page');
    }

    /**
     * The check-in form's secret (VenueCheckInRepeat) finds the check-in it made again: redacted where it was posted
     */
    public function testTheVenueFormsSecretIsRedactedOnItsPages(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/en/play/riverbend', 'POST', [VenueCheckInRepeat::FORM_FIELD => self::TOKEN]);
        $request->attributes->set('_route', 'online_venue_page');
        $requestStack->push($request);

        self::assertSame('WHERE wait_token = [redacted]', (new OnlineTokenRedactor($requestStack))->redact('WHERE wait_token = ' . self::TOKEN));
    }

    /**
     * On the online venue's pages the secrets of its two cookies (a guest's link, a waiting check-in's) are redacted
     * wherever they stand - on another route they are just text
     */
    public function testTheVenuesCookieSecretsAreRedactedOnItsPages(): void
    {
        $cookies = [OnlineVenueCookie::NAME => 'AnonymousTestCupToken2', OnlineVenueCookie::WAIT_NAME => self::TOKEN, OnlineVenueCookie::DEVICE_NAME => 'AnonymousTestCupToken3.0123456789abcdef'];
        $requestStack = new RequestStack();
        $request = Request::create('/en/play/riverbend', 'POST', cookies: $cookies);
        $request->attributes->set('_route', 'online_venue_page');
        $requestStack->push($request);
        $redactor = new OnlineTokenRedactor($requestStack);

        self::assertSame('WHERE online_token = [redacted]', $redactor->redact('WHERE online_token = AnonymousTestCupToken2'));
        self::assertSame('WHERE wait_token = [redacted]', $redactor->redact('WHERE wait_token = ' . self::TOKEN));

        self::assertSame('device [redacted], its number [redacted]', $redactor->redact('device AnonymousTestCupToken3.0123456789abcdef, its number AnonymousTestCupToken3'));

        // The door's two: the QR code's key and the remembered device (its whole value and its signature)
        $known = '0194e7a2-0000-7000-8000-000000000001.1797000000.0123456789abcdef0123456789abcdef';
        $door = new RequestStack();
        $doorRequest = Request::create('/en/play/riverbend', 'POST', cookies: [OnlineVenueCookie::KEY_NAME => 'DxrKeyxfRiverbend12345', OnlineVenueCookie::KNOWN_NAME => $known]);
        $doorRequest->attributes->set('_route', 'online_venue_page');
        $door->push($doorRequest);
        $doorRedactor = new OnlineTokenRedactor($door);
        self::assertSame('key [redacted]', $doorRedactor->redact('key DxrKeyxfRiverbend12345'));
        self::assertSame('cookie [redacted]', $doorRedactor->redact('cookie ' . $known));
        self::assertSame('sig [redacted]', $doorRedactor->redact('sig 0123456789abcdef0123456789abcdef'));

        $elsewhere = new RequestStack();
        $hub = Request::create('/en/hub', cookies: $cookies);
        $hub->attributes->set('_route', 'hub');
        $elsewhere->push($hub);
        self::assertSame('code ' . self::TOKEN, (new OnlineTokenRedactor($elsewhere))->redact('code ' . self::TOKEN));
    }

    /**
     * `?k[]=x`, `msp_venue[]=…`, `code[]=…`: arrays where a string belongs - the request itself is a 400, and its log line
     * must still be written (InputBag::get() would throw inside the logging), with the real secrets beside them redacted
     */
    public function testArraysWhereASecretBelongsNeitherBreakNorLeak(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/en/play/riverbend?k[]=x', 'POST', ['code' => ['abc 234']], cookies: [
            OnlineVenueCookie::NAME => ['AnonymousTestCupToken2'],
            OnlineVenueCookie::KNOWN_NAME => ['a.b.c'],
            OnlineVenueCookie::DEVICE_NAME => ['x'],
            OnlineVenueCookie::WAIT_NAME => self::TOKEN,
        ]);
        $request->attributes->set('_route', 'online_venue_page');
        $requestStack->push($request);
        $redactor = new OnlineTokenRedactor($requestStack);

        self::assertSame('wait [redacted], array AnonymousTestCupToken2', $redactor->redact('wait ' . self::TOKEN . ', array AnonymousTestCupToken2'));

        $pair = new RequestStack();
        $pairRequest = Request::create('/en/pair', 'POST', ['code' => ['abc 234']], cookies: [OnlineJoinCookie::NAME => ['x']]);
        $pairRequest->attributes->set('_route', 'online_pair_page');
        $pair->push($pairRequest);
        self::assertSame('code abc 234', (new OnlineTokenRedactor($pair))->redact('code abc 234'));
    }

    public function testTokensFoundInPathsAreKnownEverywhere(): void
    {
        $redactor = new OnlineTokenRedactor(new RequestStack());
        $known = $redactor->tokensIn(['url' => 'https://x/api/compete/' . self::TOKEN . '/state', 'other' => ['/soutezit/AnonymousTestCupToken2', 'no token here'], 'object' => new \stdClass()]);

        self::assertSame([self::TOKEN, 'AnonymousTestCupToken2'], $known);
        self::assertSame('param [redacted]', $redactor->redact('param ' . self::TOKEN, $known));
    }

    /**
     * On the program page's own requests (`online_program*`) its token is redacted wherever it stands; the token's
     * shape is needed (a 404 for a made-up `short` redacts nothing)
     */
    public function testTheCurrentProgramLinksTokenIsRedactedAnywhere(): void
    {
        foreach ([self::PROGRAM_TOKEN => '[redacted]', 'short' => 'short'] as $token => $redacted) {
            $requestStack = new RequestStack();
            $request = Request::create('/program/' . $token . '/state');
            $request->attributes->set('_route', 'online_program_state');
            $request->attributes->set('token', $token);
            $requestStack->push($request);

            self::assertSame('link ' . $redacted, (new OnlineTokenRedactor($requestStack))->redact('link ' . $token), $token);
        }

        self::assertSame([self::PROGRAM_TOKEN], (new OnlineTokenRedactor(new RequestStack()))->tokensIn(['url' => '/program/' . self::PROGRAM_TOKEN . '/key']));

        // A commentator seat's link (B3): the same on its own routes
        $requestStack = new RequestStack();
        $request = Request::create('/broadcast-seat/' . self::PROGRAM_TOKEN . '/state');
        $request->attributes->set('_route', 'online_broadcast_seat_state');
        $request->attributes->set('token', self::PROGRAM_TOKEN);
        $requestStack->push($request);
        self::assertSame('link [redacted]', (new OnlineTokenRedactor($requestStack))->redact('link ' . self::PROGRAM_TOKEN));
        self::assertSame([self::PROGRAM_TOKEN], (new OnlineTokenRedactor(new RequestStack()))->tokensIn(['url' => '/broadcast-seat/' . self::PROGRAM_TOKEN . '/key']));
    }

    public function testAnExceptionsMessagesTellTheirTokens(): void
    {
        $redactor = new OnlineTokenRedactor(new RequestStack());
        $exception = new \LogicException('Failed', 0, new \RuntimeException('No routes for "/en/compete/' . self::TOKEN . '/x".'));

        self::assertSame([self::TOKEN], $redactor->tokensIn(['context' => ['exception' => $exception]]));

        $redactor->redactThrowable($exception);
        self::assertSame('Failed', $exception->getMessage());
        self::assertSame('No routes for "/en/compete/[redacted]/x".', $exception->getPrevious()?->getMessage());
    }

    public function testATokenOnAnotherRouteIsJustText(): void
    {
        $requestStack = new RequestStack();
        $request = Request::create('/en/hub');
        $request->attributes->set('_route', 'hub');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);

        self::assertSame('code ' . self::TOKEN, (new OnlineTokenRedactor($requestStack))->redact('code ' . self::TOKEN));
    }

    /**
     * The e-mailed account links (account deletion, password reset): their path's 64-hex token is a one-hour power over
     * an account - in a URL, a JSON-escaped or URL-encoded one (a Referer's `?return=`), and known everywhere else
     */
    public function testAnAccountLinksTokenIsRedacted(): void
    {
        $token = str_repeat('ab12', 16);
        $redactor = new OnlineTokenRedactor(new RequestStack());

        self::assertSame('https://myspeedpuzzling.com/delete-account/[redacted]', $redactor->redact('https://myspeedpuzzling.com/delete-account/' . $token));
        self::assertSame('POST /password-reset/[redacted]', $redactor->redact('POST /password-reset/' . $token));
        self::assertSame('POST /undo-email-change/[redacted]', $redactor->redact('POST /undo-email-change/' . $token));
        self::assertSame('{"url":"\/delete-account\/[redacted]"}', $redactor->redact('{"url":"\/delete-account\/' . $token . '"}'));
        self::assertSame('/en/login?return=%2Fdelete-account%2F[redacted]', $redactor->redact('/en/login?return=%2Fdelete-account%2F' . $token));
        // Not a token: the page after a reset request, a shorter value
        self::assertSame('/password-reset/sent', $redactor->redact('/password-reset/sent'));
        self::assertSame('/delete-account/abc', $redactor->redact('/delete-account/abc'));

        $known = $redactor->tokensIn(['url' => 'https://x/delete-account/' . $token]);
        self::assertSame([$token], $known);
        self::assertSame('validate([redacted])', $redactor->redact('validate(' . $token . ')', $known));
    }

    /**
     * The routes take any `[0-9a-zA-Z]{1,128}` (a wrapped or truncated link still reaches them): what reaches them is
     * redacted by that shape - junk appended, a token cut short, a twice-encoded slash - while unrelated paths stay
     */
    public function testAnAccountLinksTokenIsRedactedInEveryShapeTheRouteTakes(): void
    {
        $token = str_repeat('ab12', 16);
        $redactor = new OnlineTokenRedactor(new RequestStack());

        self::assertSame('/delete-account/[redacted]', $redactor->redact('/delete-account/' . $token . 'xyz'), 'junk appended');
        self::assertSame('/delete-account/[redacted]?x=1', $redactor->redact('/delete-account/' . substr($token, 0, 60) . '?x=1'), 'truncated');
        self::assertSame('/password-reset/[redacted]', $redactor->redact('/password-reset/' . strtoupper($token)), 'upper case');
        self::assertSame(
            '/en/login?return=%252Fdelete-account%252F[redacted]',
            $redactor->redact('/en/login?return=%252Fdelete-account%252F' . $token),
            'twice encoded',
        );
        self::assertSame(
            'No route found for "GET /password-reset/[redacted]-x"',
            $redactor->redact('No route found for "GET /password-reset/' . $token . '-x"'),
        );

        // Not an account link's token: unrelated paths and short segments stay
        foreach (['/password-reset/sent', '/password-reset', '/delete-account/abc', '/en/puzzle/' . $token, '/account-deleted', '/request-account-deletion'] as $path) {
            self::assertSame($path, $redactor->redact($path), $path);
        }
    }

    /**
     * On the account links' own requests the route's token is redacted wherever it stands, also in a shape the token
     * itself would not have (the router's "Matched route" context carries it)
     */
    public function testTheCurrentAccountLinksLooseTokenIsRedactedAnywhere(): void
    {
        foreach (['truncated' => str_repeat('cd34', 15), 'junk appended' => str_repeat('cd34', 16) . 'xyz', 'upper case' => str_repeat('CD34', 16)] as $case => $token) {
            $requestStack = new RequestStack();
            $request = Request::create('/delete-account/' . $token);
            $request->attributes->set('_route', 'confirm_account_deletion');
            $request->attributes->set('token', $token);
            $requestStack->push($request);

            self::assertSame(
                ['route' => 'confirm_account_deletion', 'route_parameters' => ['token' => '[redacted]']],
                (new OnlineTokenRedactor($requestStack))->redactValue(['route' => 'confirm_account_deletion', 'route_parameters' => ['token' => $token]]),
                $case,
            );
        }

        // A short value on those routes is no secret worth a blanket replacement
        $requestStack = new RequestStack();
        $request = Request::create('/delete-account/abc');
        $request->attributes->set('_route', 'confirm_account_deletion');
        $request->attributes->set('token', 'abc');
        $requestStack->push($request);
        self::assertSame('abc', (new OnlineTokenRedactor($requestStack))->redact('abc'));
    }

    /**
     * The code of a shared stopwatch, 32 hex, under a path of one letter: what only looks like it stays
     */
    public function testAStopwatchCodeIsRedacted(): void
    {
        $token = str_repeat('ef56', 8);
        $redactor = new OnlineTokenRedactor(new RequestStack());

        foreach (
            [
                'https://myspeedpuzzling.com/s/%s' => 'https://myspeedpuzzling.com/s/[redacted]',
                'GET /s/%s?utm=1' => 'GET /s/[redacted]?utm=1',
                '{"url":"\/s\/%s"}' => '{"url":"\/s\/[redacted]"}',
                '/login?return=/s/%s' => '/login?return=/s/[redacted]',
                '/login?return=%%2Fs%%2F%s' => '/login?return=%2Fs%2F[redacted]',
                '/login?return=%%252Fs%%252F%s' => '/login?return=%252Fs%252F[redacted]',
            ] as $text => $redacted
        ) {
            self::assertSame($redacted, $redactor->redact(sprintf($text, $token)));
        }

        foreach (['/s/short', '/en/puzzles/' . $token, '/images/' . $token, '12 pieces/s/person'] as $text) {
            self::assertSame($text, $redactor->redact($text));
        }

        self::assertSame([$token], $redactor->tokensIn(['url' => 'https://x/s/' . $token]));
    }

    public function testTheCurrentAccountLinksTokenIsRedactedAnywhere(): void
    {
        $token = str_repeat('cd34', 16);

        foreach (['confirm_account_deletion' => '/delete-account/', 'password_reset' => '/password-reset/', 'undo_email_change' => '/undo-email-change/', 'stopwatch_join' => '/s/', 'stopwatch_join_by_code' => '/s/'] as $route => $path) {
            $requestStack = new RequestStack();
            $request = Request::create($path . $token, 'POST');
            $request->attributes->set('_route', $route);
            $request->attributes->set('token', $token);
            $requestStack->push($request);

            self::assertSame('WHERE selector = [redacted]', (new OnlineTokenRedactor($requestStack))->redact('WHERE selector = ' . $token), $route);
        }
    }

    /**
     * A gallery link's token (docs/features/galleries.md §3.4): whoever has it sees the gallery
     *
     * @return iterable<string, array{string, string}>
     */
    public static function galleryTexts(): iterable
    {
        yield 'the short link' => ['https://myspeedpuzzling.com/g/' . self::TOKEN, 'https://myspeedpuzzling.com/g/[redacted]'];
        yield 'the card' => ['GET /g/' . self::TOKEN . '/card-0123456789abcdef.jpg', 'GET /g/[redacted]/card-0123456789abcdef.jpg'];
        yield 'the Czech page' => ['https://myspeedpuzzling.com/galerie/' . self::TOKEN, 'https://myspeedpuzzling.com/galerie/[redacted]'];
        yield 'the English page' => ['/en/gallery/' . self::TOKEN . '?page=2', '/en/gallery/[redacted]?page=2'];
        yield 'the Spanish page' => ['/es/galeria/' . self::TOKEN, '/es/galeria/[redacted]'];
        yield 'the French page' => ['/fr/galerie/' . self::TOKEN, '/fr/galerie/[redacted]'];
        yield 'the German page' => ['/de/galerie/' . self::TOKEN, '/de/galerie/[redacted]'];
        yield 'the Japanese page' => ['/ja/ギャラリー/' . self::TOKEN, '/ja/ギャラリー/[redacted]'];
        yield 'the Japanese page percent-encoded' => ['https://myspeedpuzzling.com/ja/%E3%82%AE%E3%83%A3%E3%83%A9%E3%83%AA%E3%83%BC/' . self::TOKEN, 'https://myspeedpuzzling.com/ja/%E3%82%AE%E3%83%A3%E3%83%A9%E3%83%AA%E3%83%BC/[redacted]'];
        yield 'the Japanese page percent-encoded in lower case' => ['/ja/%e3%82%ae%e3%83%a3%e3%83%a9%e3%83%aa%e3%83%bc/' . self::TOKEN, '/ja/%e3%82%ae%e3%83%a3%e3%83%a9%e3%83%aa%e3%83%bc/[redacted]'];
        yield 'the short link as a sign-in return' => ['/en/login?return=%2Fg%2F' . self::TOKEN, '/en/login?return=%2Fg%2F[redacted]'];
        yield 'the page JSON-escaped' => ['{"url":"https:\/\/x\/en\/gallery\/' . self::TOKEN . '"}', '{"url":"https:\/\/x\/en\/gallery\/[redacted]"}'];
        yield 'a router message' => ['No route found for "GET http://localhost/g/' . self::TOKEN . '/nothing"', 'No route found for "GET http://localhost/g/[redacted]/nothing"'];
        yield 'not a token' => ['/en/gallery/not-a-token', '/en/gallery/not-a-token'];
        yield 'longer than a token' => ['/g/' . self::TOKEN . 'x', '/g/' . self::TOKEN . 'x'];
        yield 'the owner\'s pages carry an id, no token' => ['/en/my-galleries/018d000a-0000-0000-0000-000000000001', '/en/my-galleries/018d000a-0000-0000-0000-000000000001'];
    }

    #[DataProvider('galleryTexts')]
    public function testGalleryTokensInPathsAreRedacted(string $text, string $redacted): void
    {
        self::assertSame($redacted, (new OnlineTokenRedactor(new RequestStack()))->redact($text));
    }

    public function testGalleryTokensFoundInPathsAreKnownEverywhere(): void
    {
        $redactor = new OnlineTokenRedactor(new RequestStack());
        $known = $redactor->tokensIn(['url' => 'https://x/g/' . self::TOKEN, 'other' => ['/ja/%E3%82%AE%E3%83%A3%E3%83%A9%E3%83%AA%E3%83%BC/AnonymousTestCupToken2']]);

        self::assertSame([self::TOKEN, 'AnonymousTestCupToken2'], $known);
        self::assertSame('WHERE share_token = [redacted]', $redactor->redact('WHERE share_token = ' . self::TOKEN, $known));
    }

    /**
     * On a gallery link's own request (the short link, the localised page - `gallery.en` - and the card) its token is
     * redacted wherever it stands
     */
    public function testTheCurrentGalleryLinksTokenIsRedactedAnywhere(): void
    {
        foreach (['gallery_link' => '/g/', 'gallery.en' => '/en/gallery/', 'gallery_card' => '/g/'] as $route => $path) {
            $requestStack = new RequestStack();
            $request = Request::create($path . self::TOKEN);
            $request->attributes->set('_route', $route);
            $request->attributes->set('token', self::TOKEN);
            $requestStack->push($request);

            self::assertSame('WHERE share_token = [redacted]', (new OnlineTokenRedactor($requestStack))->redact('WHERE share_token = ' . self::TOKEN), $route);
        }

        // A route that merely starts alike is not one of them
        $requestStack = new RequestStack();
        $request = Request::create('/en/gallery-something');
        $request->attributes->set('_route', 'gallery_something');
        $request->attributes->set('token', self::TOKEN);
        $requestStack->push($request);
        self::assertSame('code ' . self::TOKEN, (new OnlineTokenRedactor($requestStack))->redact('code ' . self::TOKEN));
    }
}
