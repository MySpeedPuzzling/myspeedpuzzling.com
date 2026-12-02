<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Sentry;

use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\Stacktrace;
use SpeedPuzzling\Web\Services\Sentry\NativeAuthSentryScrubber;

/**
 * An event raised during the apps' social sign-in carries neither half of a hand-off - the token (body) nor the
 * verifier (cookie) - nor the confirmation cookie, nonce or challenge (docs/features/mobile-apps/social-sign-in.md)
 */
final class NativeAuthSentryScrubberTest extends TestCase
{
    private const string TOKEN = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b6c7d8e9f0a1b2';

    private const string VERIFIER = 'VerifierVerifierVerifierVerifierVerifier123';

    private const string CONFIRMATION_ID = 'ffeeddccbbaa99887766554433221100ffeeddccbbaa99887766554433221100';

    private const string CHALLENGE = 'ChallengeChallengeChallengeChallengeChall12';

    public function testTheCompleteRequestLosesTokenVerifierAndQuery(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/native/auth/complete?x=' . self::CHALLENGE,
            'method' => 'POST',
            'query_string' => 'x=' . self::CHALLENGE,
            'data' => ['provider' => 'google', 'token' => self::TOKEN, 'return' => '/en/marketplace'],
            'cookies' => ['__Host-msp_native_auth' => self::VERIFIER, 'msp_locale' => 'en'],
            'headers' => [
                'Cookie' => ['__Host-msp_native_auth=' . self::VERIFIER . '; msp_locale=en'],
                'Referer' => ['https://myspeedpuzzling.com/native/auth/google/start?challenge=' . self::CHALLENGE],
            ],
        ]);

        $scrubbed = (new NativeAuthSentryScrubber())->scrub($event);
        $request = $scrubbed->getRequest();
        $everything = (string) json_encode($request, JSON_UNESCAPED_SLASHES);

        foreach ([self::TOKEN, self::VERIFIER, self::CHALLENGE] as $secret) {
            self::assertStringNotContainsString($secret, $everything);
        }

        // What helps to debug stays
        $data = $request['data'] ?? null;
        $cookies = $request['cookies'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($cookies);
        self::assertSame('google', $data['provider'] ?? null);
        self::assertSame('/en/marketplace', $data['return'] ?? null);
        self::assertSame('en', $cookies['msp_locale'] ?? null);
        self::assertSame('https://myspeedpuzzling.com/native/auth/complete?' . NativeAuthSentryScrubber::WITHHELD, $request['url']);
    }

    public function testTheConfirmationCookieAndNonceAreWithheld(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/native/auth/google/confirm',
            'method' => 'POST',
            'data' => ['_nonce' => self::CHALLENGE, 'action' => 'continue'],
            'cookies' => ['__Host-msp_native_confirm' => self::CONFIRMATION_ID],
        ]);

        $everything = (string) json_encode((new NativeAuthSentryScrubber())->scrub($event)->getRequest());

        self::assertStringNotContainsString(self::CONFIRMATION_ID, $everything);
        self::assertStringNotContainsString(self::CHALLENGE, $everything);
        self::assertStringContainsString('continue', $everything);
    }

    public function testTheVerifierCookieIsWithheldOnAnyPage(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/en/marketplace?page=2',
            'data' => ['token' => 'not-ours'],
            'cookies' => ['msp_native_auth' => self::VERIFIER],
        ]);

        $request = (new NativeAuthSentryScrubber())->scrub($event)->getRequest();

        $cookies = $request['cookies'] ?? null;
        self::assertIsArray($cookies);
        self::assertSame(NativeAuthSentryScrubber::WITHHELD, $cookies['msp_native_auth'] ?? null);
        // Other pages keep their own URL and body
        self::assertSame('https://myspeedpuzzling.com/en/marketplace?page=2', $request['url']);
        self::assertSame(['token' => 'not-ours'], $request['data']);
    }

    public function testFramesOfTheHandOffCodeLoseTheirArguments(): void
    {
        $frame = new Frame('peek', 'src/Services/Native/NativeAuthHandoffStore.php', 50, 'SpeedPuzzling\\Web\\Services\\Native\\NativeAuthHandoffStore::peek');
        $frame->setVars(['token' => self::TOKEN]);
        $other = new Frame('handle', 'src/Other.php', 10, 'SpeedPuzzling\\Web\\Other::handle');
        $other->setVars(['id' => 'keep']);

        $exception = new ExceptionDataBag(new \RuntimeException('boom'), new Stacktrace([$other, $frame]));
        $event = Event::createEvent();
        $event->setExceptions([$exception]);

        (new NativeAuthSentryScrubber())->scrub($event);

        self::assertSame(['token' => NativeAuthSentryScrubber::WITHHELD], $frame->getVars());
        self::assertSame(['id' => 'keep'], $other->getVars());
    }
}
