<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling\Google;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\InvalidGooglePlayPush;
use SpeedPuzzling\Web\Services\SocialLogin\CachedJwks;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayPushVerifier;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\MicrosoftIdTokenFactory;
use SpeedPuzzling\Web\Tests\TestDouble\SocialLoginHttpMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * H §12.3 / §18.1: the Pub/Sub push OIDC token - a locally signed RS256 JWT against a fake JWKS (the social-login HTTP
 * mock answers for Google's certs URL).
 */
final class GooglePlayPushVerifierTest extends TestCase
{
    private const string AUDIENCE = 'https://myspeedpuzzling.com/webhooks/google-play';
    private const string PUSH_ACCOUNT = 'pubsub-push@myspeedpuzzling-play.iam.gserviceaccount.com';

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        SocialLoginHttpMock::reset();
        $this->cache = new ArrayAdapter();
    }

    public function testGooglesPushTokenIsAccepted(): void
    {
        SocialLoginHttpMock::queue(MicrosoftIdTokenFactory::jwksResponse());

        $this->verifier()->verify('Bearer ' . $this->token([]));

        self::assertCount(1, SocialLoginHttpMock::sentRequests());
        self::assertSame('https://www.googleapis.com/oauth2/v3/certs', (string) SocialLoginHttpMock::sentRequests()[0]->getUri());
    }

    public function testTheKeysAreCachedAcrossPushes(): void
    {
        SocialLoginHttpMock::queue(MicrosoftIdTokenFactory::jwksResponse());

        $this->verifier()->verify('Bearer ' . $this->token([]));
        $this->verifier()->verify('Bearer ' . $this->token([]));

        self::assertCount(1, SocialLoginHttpMock::sentRequests());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function rejectedClaims(): iterable
    {
        yield 'wrong audience' => [['aud' => 'https://evil.example/webhooks/google-play']];
        yield 'wrong service account' => [['email' => 'someone@evil.example']];
        yield 'e-mail not verified' => [['email_verified' => false]];
        yield 'e-mail verified as a string' => [['email_verified' => 'true']];
        yield 'wrong issuer' => [['iss' => 'https://login.microsoftonline.com/x/v2.0']];
        yield 'expired' => [['exp' => TestClock::timestamp() - 60, 'iat' => TestClock::timestamp() - 3700, 'nbf' => TestClock::timestamp() - 3700]];
        yield 'no expiry' => [['exp' => null]];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('rejectedClaims')]
    public function testATokenThatIsNotOurPushIsRejected(array $claims): void
    {
        SocialLoginHttpMock::queue(MicrosoftIdTokenFactory::jwksResponse());

        $this->expectException(InvalidGooglePlayPush::class);
        $this->verifier()->verify('Bearer ' . $this->token($claims));
    }

    public function testAForgedSignatureIsRejected(): void
    {
        SocialLoginHttpMock::queue(MicrosoftIdTokenFactory::jwksResponse());
        [$header, $payload] = explode('.', $this->token([]));

        $this->expectException(InvalidGooglePlayPush::class);
        $this->verifier()->verify('Bearer ' . $header . '.' . $payload . '.' . rtrim(strtr(base64_encode(random_bytes(256)), '+/', '-_'), '='));
    }

    public function testNoBearerIsRejectedWithoutFetchingKeys(): void
    {
        try {
            $this->verifier()->verify(null);
            self::fail('Accepted a push without a token');
        } catch (InvalidGooglePlayPush) {
            self::assertCount(0, SocialLoginHttpMock::sentRequests());
        }
    }

    public function testAnEmptyConfigurationRejectsEverything(): void
    {
        $this->expectException(InvalidGooglePlayPush::class);
        (new GooglePlayPushVerifier($this->jwks(), new MockClock(TestClock::now()), '', ''))->verify('Bearer ' . $this->token([]));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function token(array $claims): string
    {
        return MicrosoftIdTokenFactory::idToken($claims + [
            'iss' => 'https://accounts.google.com',
            'aud' => self::AUDIENCE,
            'email' => self::PUSH_ACCOUNT,
            'email_verified' => true,
            'sub' => '110000000000000000001',
        ]);
    }

    private function verifier(): GooglePlayPushVerifier
    {
        return new GooglePlayPushVerifier($this->jwks(), new MockClock(TestClock::now()), self::AUDIENCE, self::PUSH_ACCOUNT);
    }

    private function jwks(): CachedJwks
    {
        return new CachedJwks(SocialLoginHttpMock::client(), $this->cache, new MockClock(TestClock::now()));
    }
}
