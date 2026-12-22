<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\TwoFactor;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\TwoFactor;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCookie;
use SpeedPuzzling\Web\Services\TwoFactor\TwoFactorCrypto;
use SpeedPuzzling\Web\Services\TwoFactor\Totp;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

final class TotpTest extends TestCase
{
    public function testCodesAreThoseOfTheRfc(): void
    {
        // RFC 6238 appendix B, SHA-1 (its 8 digits end with our 6)
        $secret = Totp::base32('12345678901234567890');
        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);

        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $time => $code) {
            self::assertSame($code, Totp::code($secret, Totp::stepAt($time)));
        }
    }

    public function testACodeIsGoodForAMomentAndOnce(): void
    {
        $secret = Totp::newSecret();
        $now = 1_800_000_000;
        $step = Totp::stepAt($now);
        $code = Totp::code($secret, $step);

        self::assertSame($step, Totp::matchingStep($secret, $code, $now, 0));
        self::assertSame($step, Totp::matchingStep($secret, $code, $now + 30, 0));
        self::assertNull(Totp::matchingStep($secret, $code, $now + 90, 0));
        self::assertNull(Totp::matchingStep($secret, $code, $now, $step));
    }

    public function testTheSecretNeedsTheSameAppSecret(): void
    {
        $crypto = new TwoFactorCrypto('one');
        $encrypted = $crypto->encrypt('SECRET');

        self::assertStringNotContainsString('SECRET', (string) base64_decode($encrypted, true));
        self::assertSame('SECRET', $crypto->decrypt($encrypted));
        self::assertNull((new TwoFactorCrypto('two'))->decrypt($encrypted));
        self::assertNull($crypto->decrypt('broken'));
    }

    public function testBackupCodesMayBeTypedLoosely(): void
    {
        $crypto = new TwoFactorCrypto('one');
        $codes = $crypto->newBackupCodes();

        self::assertCount(10, array_unique($codes));
        self::assertMatchesRegularExpression('/^[a-z2-7]{5}-[a-z2-7]{5}$/', $codes[0]);
        self::assertSame($crypto->hashBackupCode($codes[0]), $crypto->hashBackupCode(' ' . strtoupper(str_replace('-', ' ', $codes[0]))));
    }

    public function testTheQrCodeNamesTheSitesDomain(): void
    {
        // Apple's Passwords finds the site's login by the issuer - without it no code is offered above the keyboard
        self::assertSame(
            'otpauth://totp/MySpeedPuzzling:me%40example.com?secret=ABC&issuer=myspeedpuzzling.com',
            Totp::setupUrl('ABC', 'me@example.com', 'MySpeedPuzzling', 'myspeedpuzzling.com'),
        );
    }

    public function testADeviceIsTrustedForThirtyDaysAndForOneSetUp(): void
    {
        $crypto = new TwoFactorCrypto('one');
        $clock = new MockClock(TestClock::now());
        $cookie = new TwoFactorCookie($crypto, $clock);
        $account = new UserAccount(Uuid::uuid7(), 'msp|two-factor', 'admin@example.com', TestClock::now());
        $twoFactor = new TwoFactor(Uuid::uuid7(), $account, '', [], TestClock::now(), 0);
        $setUpAgain = new TwoFactor(Uuid::uuid7(), $account, '', [], TestClock::now(), 0);
        $request = Request::create('https://localhost/admin');
        $issued = $cookie->issue($twoFactor, $request);
        self::assertTrue($issued->isSecure());
        $request->cookies->set(TwoFactorCookie::nameFor($twoFactor), (string) $issued->getValue());

        $clock->sleep(30 * 86400 - 1);
        self::assertTrue($cookie->isValid($twoFactor, $request));
        self::assertFalse($cookie->isValid($setUpAgain, $request));

        // The set-up's id is signed too, not only in the cookie's name
        $request->cookies->set(TwoFactorCookie::nameFor($setUpAgain), (string) $issued->getValue());
        self::assertFalse($cookie->isValid($setUpAgain, $request));

        // What an open page does is accepted for one more day
        $clock->sleep(1);
        self::assertFalse($cookie->isValid($twoFactor, $request));
        self::assertTrue($cookie->isValid($twoFactor, $request, opensPage: false));
        $clock->sleep(86400);
        self::assertFalse($cookie->isValid($twoFactor, $request, opensPage: false));
    }
}
