<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Controller\InternalApi\ListPuzzleImagesController;
use SpeedPuzzling\Web\Controller\InternalApi\RecordPuzzleDifficultyEstimateModelController;
use SpeedPuzzling\Web\Controller\InternalApi\RecordPuzzleDifficultyEstimatesController;
use SpeedPuzzling\Web\Security\InternalApiAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

final class InternalApiAuthenticatorTest extends TestCase
{
    public function testSupportsReturnsTrueForBearerHeaderWhenTokenConfigured(): void
    {
        $authenticator = new InternalApiAuthenticator('secret-token');
        $request = $this->createRequestWithAuthHeader('Bearer secret-token');

        self::assertTrue($authenticator->supports($request));
    }

    public function testSupportsReturnsFalseForOtherSchemes(): void
    {
        $authenticator = new InternalApiAuthenticator('secret-token');

        self::assertFalse($authenticator->supports($this->createRequestWithAuthHeader('Token msp_pat_xxx')));
        self::assertFalse($authenticator->supports($this->createRequestWithAuthHeader('Basic dXNlcjpwYXNz')));
        self::assertFalse($authenticator->supports($this->createRequestWithAuthHeader('')));
    }

    public function testSupportsReturnsFalseWhenTokenEnvIsEmpty(): void
    {
        $authenticator = new InternalApiAuthenticator('');
        $request = $this->createRequestWithAuthHeader('Bearer anything');

        // Closed-by-default: empty env must never authenticate, even with a Bearer header present.
        self::assertFalse($authenticator->supports($request));
    }

    public function testAuthenticateReturnsPassportWithInternalApiRoleOnTokenMatch(): void
    {
        $authenticator = new InternalApiAuthenticator('secret-token');
        $request = $this->createRequestWithAuthHeader('Bearer secret-token');

        $passport = $authenticator->authenticate($request);

        self::assertInstanceOf(SelfValidatingPassport::class, $passport);

        $user = $passport->getUser();
        self::assertInstanceOf(InMemoryUser::class, $user);
        self::assertSame(InternalApiAuthenticator::USER_IDENTIFIER, $user->getUserIdentifier());
        self::assertSame([InternalApiAuthenticator::ROLE], $user->getRoles());
    }

    public function testAuthenticateThrowsOnTokenMismatch(): void
    {
        $authenticator = new InternalApiAuthenticator('secret-token');
        $request = $this->createRequestWithAuthHeader('Bearer wrong-token');

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $authenticator->authenticate($request);
    }

    public function testAiTokenIsAcceptedUnderTheAiPrefix(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token');
        $request = $this->createRequestWithAuthHeader('Bearer ai-token', '/internal-api/ai/exports/solves');

        self::assertTrue($authenticator->supports($request));
        $user = $authenticator->authenticate($request)->getUser();
        self::assertSame(InternalApiAuthenticator::AI_USER_IDENTIFIER, $user->getUserIdentifier());
        self::assertSame([InternalApiAuthenticator::ROLE], $user->getRoles());
    }

    public function testAiTokenIsAcceptedUnderAnEncodedAiPrefix(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token');

        $user = $authenticator->authenticate($this->createRequestWithAuthHeader('Bearer ai-token', '/internal-api/%61i/exports/solves'))->getUser();
        self::assertSame(InternalApiAuthenticator::AI_USER_IDENTIFIER, $user->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsOutsideTheAiPrefix(): iterable
    {
        yield 'feature request' => ['/internal-api/feature-requests/018d0000-0000-0000-0000-000000000001/mark-in-progress'];
        yield 'puzzles' => ['/internal-api/puzzles'];
        yield 'prefix without slash' => ['/internal-api/ai'];
        yield 'look-alike' => ['/internal-api/aix/exports/solves'];
    }

    #[DataProvider('pathsOutsideTheAiPrefix')]
    public function testAiTokenIsRefusedOutsideTheAiPrefix(string $path): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token');

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $authenticator->authenticate($this->createRequestWithAuthHeader('Bearer ai-token', $path));
    }

    public function testMainTokenWorksUnderTheAiPrefixToo(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token', '10.0.0.0/8');
        $request = $this->createRequestWithAuthHeader('Bearer main-token', '/internal-api/ai/exports/solves', '203.0.113.7');

        $user = $authenticator->authenticate($request)->getUser();
        self::assertSame(InternalApiAuthenticator::USER_IDENTIFIER, $user->getUserIdentifier());
    }

    public function testAiTokenAloneKeepsTheFirewallOpenForItButNeverMatchesAnEmptyMainToken(): void
    {
        $authenticator = new InternalApiAuthenticator('', 'ai-token');
        $request = $this->createRequestWithAuthHeader('Bearer ', '/internal-api/feature-requests/x/mark-in-progress');

        self::assertTrue($authenticator->supports($request));
        $this->expectException(CustomUserMessageAuthenticationException::class);

        $authenticator->authenticate($request);
    }

    public function testEmptyAiTokenNeverMatchesAnEmptyHeader(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', '');

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $authenticator->authenticate($this->createRequestWithAuthHeader('Bearer ', '/internal-api/ai/exports/solves'));
    }

    public function testAiTokenIsAcceptedFromInsideTheNetwork(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token', '172.30.0.0/16, fd00::/8');

        foreach (['172.30.4.2', 'fd00::12'] as $peer) {
            $user = $authenticator->authenticate($this->createRequestWithAuthHeader('Bearer ai-token', '/internal-api/ai/exports/solves', $peer))->getUser();
            self::assertSame(InternalApiAuthenticator::AI_USER_IDENTIFIER, $user->getUserIdentifier());
        }
    }

    public function testAiTokenIsRefusedFromOutsideTheNetwork(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token', '172.30.0.0/16');

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $authenticator->authenticate($this->createRequestWithAuthHeader('Bearer ai-token', '/internal-api/ai/exports/solves', '203.0.113.7'));
    }

    public function testForwardedForHeaderCannotSmuggleTheAiTokenIntoTheNetwork(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token', '172.30.0.0/16');
        $trustedProxies = Request::getTrustedProxies();
        $trustedHeaderSet = Request::getTrustedHeaderSet();
        self::assertGreaterThanOrEqual(0, $trustedHeaderSet);
        self::assertLessThanOrEqual(63, $trustedHeaderSet);
        Request::setTrustedProxies(['0.0.0.0/0'], Request::HEADER_X_FORWARDED_FOR);

        try {
            $request = $this->createRequestWithAuthHeader('Bearer ai-token', '/internal-api/ai/exports/solves', '203.0.113.7');
            $request->headers->set('X-Forwarded-For', '172.30.4.2');
            self::assertSame('172.30.4.2', $request->getClientIp());

            $this->expectException(CustomUserMessageAuthenticationException::class);
            $authenticator->authenticate($request);
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaderSet);
        }
    }

    public function testEmptyNetworkMeansNoAddressCheck(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token', '');

        $user = $authenticator->authenticate($this->createRequestWithAuthHeader('Bearer ai-token', '/internal-api/ai/exports/solves', '203.0.113.7'))->getUser();
        self::assertSame(InternalApiAuthenticator::AI_USER_IDENTIFIER, $user->getUserIdentifier());
    }

    public function testVisionTokenIsAcceptedOnItsRoutesOnly(): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token', '', 'vision-token', '10.200.120.0/24');

        $request = $this->createRequestWithAuthHeader('Bearer vision-token', '/internal-api/puzzle-difficulty-estimates', '10.200.120.7', 'PUT');
        $request->attributes->set('_controller', RecordPuzzleDifficultyEstimatesController::class);
        self::assertTrue($authenticator->supports($request));
        self::assertSame(InternalApiAuthenticator::VISION_USER_IDENTIFIER, $authenticator->authenticate($request)->getUser()->getUserIdentifier());

        $invoke = $this->createRequestWithAuthHeader('Bearer vision-token', '/internal-api/puzzle-images', '10.200.120.7');
        $invoke->attributes->set('_controller', ListPuzzleImagesController::class . '::__invoke');
        self::assertSame(InternalApiAuthenticator::VISION_USER_IDENTIFIER, $authenticator->authenticate($invoke)->getUser()->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{null|string, string, string}>
     */
    public static function refusedVisionRequests(): iterable
    {
        yield 'model record write' => [RecordPuzzleDifficultyEstimateModelController::class, 'POST', '10.200.120.7'];
        yield 'right controller, wrong method' => [RecordPuzzleDifficultyEstimatesController::class, 'GET', '10.200.120.7'];
        yield 'unrouted' => [null, 'GET', '10.200.120.7'];
        yield 'from outside the network' => [RecordPuzzleDifficultyEstimatesController::class, 'PUT', '203.0.113.7'];
    }

    #[DataProvider('refusedVisionRequests')]
    public function testVisionTokenIsRefusedElsewhere(null|string $controller, string $method, string $peer): void
    {
        $authenticator = new InternalApiAuthenticator('main-token', 'ai-token', '', 'vision-token', '10.200.120.0/24');
        $request = $this->createRequestWithAuthHeader('Bearer vision-token', '/internal-api/x', $peer, $method);

        if ($controller !== null) {
            $request->attributes->set('_controller', $controller);
        }

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $authenticator->authenticate($request);
    }

    public function testVisionTokenAloneKeepsTheFirewallOpenButAnEmptyOneNeverMatches(): void
    {
        self::assertTrue((new InternalApiAuthenticator('', '', '', 'vision-token'))->supports($this->createRequestWithAuthHeader('Bearer x')));

        $authenticator = new InternalApiAuthenticator('main-token');
        $request = $this->createRequestWithAuthHeader('Bearer ', '/internal-api/puzzle-images');
        $request->attributes->set('_controller', ListPuzzleImagesController::class);

        $this->expectException(CustomUserMessageAuthenticationException::class);

        $authenticator->authenticate($request);
    }

    public function testOnAuthenticationFailureReturns401Json(): void
    {
        $authenticator = new InternalApiAuthenticator('secret-token');
        $exception = new CustomUserMessageAuthenticationException('Invalid internal API token.');

        $response = $authenticator->onAuthenticationFailure(Request::create('/internal-api/whatever'), $exception);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString(
            '{"error":"Invalid internal API token."}',
            (string) $response->getContent(),
        );
    }

    private function createRequestWithAuthHeader(string $authorization, string $path = '/internal-api/whatever', string $peer = '127.0.0.1', string $method = 'GET'): Request
    {
        $request = Request::create($path, $method, server: ['REMOTE_ADDR' => $peer]);
        $request->headers->set('Authorization', $authorization);

        return $request;
    }
}
