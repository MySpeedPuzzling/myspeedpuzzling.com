<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\Native\RegisterLiveCardTokenController;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * An iPhone tells where its lock screen cards can be changed (docs/features/mobile-apps/lock-screen.md "Tokens"): through the
 * page under the session, and by itself with the secret it got there.
 */
final class LiveCardTokenTest extends WebTestCase
{
    private const string IOS = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [push live-card]';
    private const string ANDROID = 'Mozilla/5.0 (Linux; Android 15) MySpeedPuzzling Android/1.6.0; Hotwire Native Android; Turbo Native Android; bridge-components: [push live-card]';
    private const string INSTALLATION = '6f1c2a5e-8d3b-4c7a-9e21-0b5d4f3a2c11';
    private const string CARD = 'stopwatch-' . StopwatchFixture::STOPWATCH_RUNNING;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient([], ['HTTP_USER_AGENT' => self::IOS]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
    }

    public function testThePageGivesTheAppsSecretAndTheAppTellsACardByItself(): void
    {
        $this->register(self::call(null));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame(self::INSTALLATION, $this->browser->getCookieJar()->get(PushInstallationCookie::NAME)?->getValue(), 'the phone a later tap comes from');
        $secret = $this->answer()['secret'] ?? null;
        self::assertIsString($secret);
        self::assertSame([['card_id' => 'start', 'secret_hash' => hash('sha256', $secret)]], $this->rows(), 'only its hash is kept');

        // A card's own token gets no secret
        $this->register(self::call(self::CARD));
        self::assertSame(['registered' => true], $this->answer());

        // The app itself: no cookies, no user's page
        $this->browser->getCookieJar()->clear();
        $other = 'stopwatch-' . StopwatchFixture::STOPWATCH_PAUSED;
        $this->tell(self::call($other), $secret);
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->browser->getResponse()->headers->getCookies());
        self::assertSame(['start', self::CARD, $other], $this->cardIds());

        // Taken, but not kept: nobody's card, asked again it would be the same
        $this->tell(self::call('stopwatch-019b2a00-0000-7000-8000-0000000000ff'), $secret);
        self::assertResponseStatusCodeSame(204);
        self::assertCount(3, $this->rows());

        foreach (['0' . substr($secret, 1) . 'x', str_repeat('0', 64), '', hash('sha256', $secret)] as $wrong) {
            $this->tell(self::call(self::CARD), $wrong);
            self::assertResponseStatusCodeSame(401);
        }
        $this->tell(['installationId' => 'another-installation'] + self::call(self::CARD), $secret);
        self::assertResponseStatusCodeSame(401, 'a secret is of one phone');

        // The phone's start token again: a new secret, the old one is over
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->register(self::call(null));
        self::assertNotSame($secret, $this->answer()['secret'] ?? null);
        $this->tell(self::call(self::CARD), $secret);
        self::assertResponseStatusCodeSame(401);
    }

    public function testSigningOutForgetsThePhonesCards(): void
    {
        $this->register(self::call(null));
        $secret = $this->answer()['secret'] ?? null;
        self::assertIsString($secret);
        $this->register(self::call(self::CARD));
        self::assertCount(2, $this->rows());

        $this->browser->request('GET', '/logout');
        self::assertSame([], $this->rows());
        $this->tell(self::call(self::CARD), $secret);
        self::assertResponseStatusCodeSame(401);
    }

    public function testWhatIsRefused(): void
    {
        foreach (
            [
            ['token' => 'not hex'],
            ['token' => 'abc'],
            ['token' => str_repeat('a', 1025)],
            ['environment' => 'somewhere'],
            ['installationId' => 'a b'],
            ['cardId' => 'Stopwatch <b>'],
            ['cardId' => 7],
            ] as $wrong
        ) {
            $this->register($wrong + self::call(self::CARD));
            self::assertResponseStatusCodeSame(422, (string) json_encode($wrong));
        }

        $this->register(self::call(self::CARD), 'wrong');
        self::assertResponseStatusCodeSame(403);

        // Android has no card tokens: its cards are found through its push device
        $this->browser->setServerParameter('HTTP_USER_AGENT', self::ANDROID);
        $this->register(self::call(self::CARD));
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->rows());

        $element = $this->browser->request('GET', '/en/hub')->filter('[data-controller~="native-live-card"]');
        self::assertNull($element->attr('data-native-live-card-register-url-value'));
        $this->browser->setServerParameter('HTTP_USER_AGENT', self::IOS);
        $element = $this->browser->request('GET', '/en/hub')->filter('[data-controller~="native-live-card"]');
        self::assertSame('/native/live-card/register', $element->attr('data-native-live-card-register-url-value'));
        self::assertNotEmpty($element->attr('data-native-live-card-csrf-token-value'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function call(null|string $cardId): array
    {
        return ['installationId' => self::INSTALLATION, 'environment' => 'sandbox', 'cardId' => $cardId, 'token' => str_repeat('0a1b', 40)];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function register(array $body, null|string $csrfToken = null): void
    {
        $token = $csrfToken ?? self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken(RegisterLiveCardTokenController::CSRF_TOKEN_ID)->getValue();

        $this->browser->request('POST', '/native/live-card/register', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: (string) json_encode($body));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function tell(array $body, string $secret): void
    {
        $this->browser->request('POST', '/native/live-card/token', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $secret,
        ], content: (string) json_encode($body));
    }

    /**
     * @return array<mixed>
     */
    private function answer(): array
    {
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);

        return $answer;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT card_id, secret_hash FROM live_card_token ORDER BY id');
    }

    /**
     * @return list<mixed>
     */
    private function cardIds(): array
    {
        return array_column($this->rows(), 'card_id');
    }
}
