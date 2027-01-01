<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\Native\RegisterPushDeviceController;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * The push soft ask (docs/features/mobile-apps/push-notifications.md "Asking for permission"): the sheet's markup is
 * rendered only for an app advertising `push`, only at its moments - a conversation with the other side's messages,
 * after this player's chat message, after a fresh saved time of a player who follows someone. Whether it shows (the OS
 * permission, the 30-day "Not now") is decided on the phone.
 */
final class PushSoftAskTest extends WebTestCase
{
    private const string IOS_UA = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in push]';
    private const string IOS_UA_WITHOUT_PUSH = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in]';
    private const string ANDROID_UA = 'Mozilla/5.0 (Linux; Android 15) MySpeedPuzzling Android/1.1.0; Hotwire Native Android; Turbo Native Android; bridge-components: [social-sign-in push]';
    private const string BROWSER_UA = 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Safari/605.1.15';

    private const string ASK = '[data-testid="push-soft-ask"]';

    private function signedIn(string $userAgent, string $playerId = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', $userAgent);
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    public function testAConversationWithTheOtherSidesMessagesAsksWhenItOpens(): void
    {
        $browser = $this->signedIn(self::IOS_UA);
        $crawler = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED);

        self::assertResponseIsSuccessful();
        $ask = $crawler->filter(self::ASK);
        self::assertCount(1, $ask);
        self::assertSame('conversation_opened', $ask->attr('data-push-soft-ask-moment'));
        self::assertSame('ask', $ask->attr('data-native-push-mode-value'));
        self::assertSame('load', $ask->attr('data-native-push-trigger-value'));
        self::assertNull($ask->attr('data-native-push-followed-url-value'));
        self::assertStringContainsString('Allow notifications', $ask->text());
        self::assertStringContainsString('Not now', $ask->text());

        // The layout's silent sync is still rendered - it stands down in the browser when an ask is on the page
        self::assertCount(1, $crawler->filter('[data-controller="native-push"][data-native-push-mode-value="sync"]'));
    }

    public function testWithoutAReplyYetItAsksAfterThePlayersOwnMessageIsSent(): void
    {
        // PLAYER_WITH_STRIPE started CONVERSATION_PENDING; PLAYER_REGULAR has not accepted it yet
        $browser = $this->signedIn(self::ANDROID_UA, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_PENDING);

        self::assertResponseIsSuccessful();
        $ask = $crawler->filter(self::ASK);
        self::assertCount(1, $ask);
        self::assertSame('chat_sent', $ask->attr('data-push-soft-ask-moment'));
        self::assertSame('chat-send', $ask->attr('data-native-push-trigger-value'));
        self::assertStringContainsString('turbo:submit-end@document->native-push#sent', (string) $ask->attr('data-action'));
        self::assertCount(1, $crawler->filter('form[data-push-ask-after-submit]'));
    }

    public function testPagesWithoutAMomentNeverAsk(): void
    {
        $browser = $this->signedIn(self::IOS_UA, PlayerFixture::PLAYER_WITH_FAVORITES);

        foreach (['/en/messages', '/en/notifications'] as $path) {
            $crawler = $browser->request('GET', $path);

            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter(self::ASK), $path);
        }
    }

    public function testTheRecipientOfAnUnansweredRequestIsNotAsked(): void
    {
        $browser = $this->signedIn(self::IOS_UA);
        $crawler = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_PENDING);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::ASK));
    }

    public function testNeverOnTheWebNorInAnAppThatCannotPush(): void
    {
        foreach ([self::BROWSER_UA, self::IOS_UA_WITHOUT_PUSH] as $userAgent) {
            $browser = $this->signedIn($userAgent);
            $crawler = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED);

            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter(self::ASK), $userAgent);
            self::assertCount(0, $crawler->filter('form[data-push-ask-after-submit]'), $userAgent);
            self::ensureKernelShutdown();
        }
    }

    public function testTheFirstMessageOfANewConversationAsksInTheApp(): void
    {
        $browser = $this->signedIn(self::IOS_UA);
        $browser->request('POST', '/en/messages/new/' . PlayerFixture::PLAYER_WITH_FAVORITES, [
            'message' => 'Hello, is the puzzle still available?',
        ], server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="append" targets="body">', $content);
        self::assertStringContainsString('data-push-soft-ask-moment="chat_sent"', $content);
        self::assertStringContainsString('data-native-push-trigger-value="load"', $content);
    }

    public function testTheFirstMessageOfANewConversationNeverAsksOnTheWeb(): void
    {
        $browser = $this->signedIn(self::BROWSER_UA);
        $browser->request('POST', '/en/messages/new/' . PlayerFixture::PLAYER_WITH_FAVORITES, [
            'message' => 'Hello, is the puzzle still available?',
        ], server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('push-soft-ask', (string) $browser->getResponse()->getContent());
    }

    public function testAFreshTimeOfAPlayerWhoFollowsSomeoneAsks(): void
    {
        $browser = $this->signedIn(self::IOS_UA, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->savedJustNow(PuzzleSolvingTimeFixture::TIME_04);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_04);

        self::assertResponseIsSuccessful();
        $ask = $crawler->filter(self::ASK);
        self::assertCount(1, $ask);
        self::assertSame('result_saved', $ask->attr('data-push-soft-ask-moment'));
        self::assertSame('/native/push/followed-on', $ask->attr('data-native-push-followed-url-value'));
        self::assertStringContainsString("We'll tell you when a friend adds a solve", $ask->text());
    }

    /**
     * The sheet promises the times of followed puzzlers - never to who switched them off in the bell (no bell row, no push)
     */
    public function testNoAskAfterATimeOfAPlayerWhoSwitchedFollowedTimesOff(): void
    {
        $browser = $this->signedIn(self::IOS_UA, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new EditMessagingSettings(PlayerFixture::PLAYER_WITH_FAVORITES, null, null, null, null, null, notifyFollowedTimes: false),
        );
        $this->savedJustNow(PuzzleSolvingTimeFixture::TIME_04);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_04);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::ASK));
    }

    public function testNoAskAfterATimeOfAPlayerWhoFollowsNobodyNorForAnOldTimeNorOnTheWeb(): void
    {
        // PLAYER_REGULAR has no favorites
        $browser = $this->signedIn(self::IOS_UA);
        $this->savedJustNow(PuzzleSolvingTimeFixture::TIME_01);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_01);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::ASK));
        self::ensureKernelShutdown();

        // An old time (the recap opened again later)
        $browser = $this->signedIn(self::IOS_UA, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_04);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::ASK));
        self::ensureKernelShutdown();

        $browser = $this->signedIn(self::BROWSER_UA, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->savedJustNow(PuzzleSolvingTimeFixture::TIME_04);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_04);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::ASK));
    }

    public function testAllowAfterASavedTimeSwitchesOnFollowedTimesAndLeavesTheOtherSwitches(): void
    {
        $browser = $this->signedIn(self::IOS_UA, PlayerFixture::PLAYER_WITH_FAVORITES);

        // The player had turned the marketplace off; nothing stored about the followed times (= its default, off)
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO push_settings (player_id, categories) VALUES (:player, :categories)',
            ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'categories' => '{"marketplace": false}'],
        );

        $this->switchOnFollowed($browser);

        self::assertResponseIsSuccessful();
        $settings = self::getContainer()->get(GetPushTargets::class)->settingsOf(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertTrue($settings['followed']);
        self::assertFalse($settings['marketplace']);
        self::assertTrue($settings['messages']);
    }

    public function testFollowedTimesTheyTurnedOffStayOff(): void
    {
        $browser = $this->signedIn(self::IOS_UA, PlayerFixture::PLAYER_WITH_FAVORITES);

        // Saved on the Push notifications page with the followed times off
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditPushSettings(PlayerFixture::PLAYER_WITH_FAVORITES, [
            'messages' => true,
            'marketplace' => false,
            'together' => true,
            'events' => true,
            'catalogue' => true,
            'followed' => false,
        ]));

        $this->switchOnFollowed($browser);

        self::assertResponseIsSuccessful();
        $settings = self::getContainer()->get(GetPushTargets::class)->settingsOf(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($settings['followed']);
        self::assertFalse($settings['marketplace']);
        self::assertTrue($settings['messages']);
    }

    public function testFollowedTimesTheyNeverTouchedComeOnAfterAnotherSwitch(): void
    {
        $browser = $this->signedIn(self::IOS_UA, PlayerFixture::PLAYER_WITH_FAVORITES);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditPushSettings(PlayerFixture::PLAYER_WITH_FAVORITES, ['marketplace' => false]));

        $this->switchOnFollowed($browser);

        self::assertResponseIsSuccessful();
        $settings = self::getContainer()->get(GetPushTargets::class)->settingsOf(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertTrue($settings['followed']);
        self::assertFalse($settings['marketplace']);
    }

    public function testFollowedOnWithoutASettingsRowKeepsTheDefaults(): void
    {
        $browser = $this->signedIn(self::ANDROID_UA);
        $this->switchOnFollowed($browser);

        self::assertResponseIsSuccessful();
        $settings = self::getContainer()->get(GetPushTargets::class)->settingsOf(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($settings['followed']);
        self::assertTrue($settings['messages']);
        self::assertTrue($settings['marketplace']);
    }

    public function testFollowedOnIsRefusedOutsideAPushAppAndWithoutCsrf(): void
    {
        $browser = $this->signedIn(self::BROWSER_UA);
        $this->switchOnFollowed($browser);
        self::assertResponseStatusCodeSame(404);

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS_UA_WITHOUT_PUSH);
        $this->switchOnFollowed($browser);
        self::assertResponseStatusCodeSame(404);

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS_UA);
        $this->switchOnFollowed($browser, 'not-a-token');
        self::assertResponseStatusCodeSame(403);

        $settings = self::getContainer()->get(GetPushTargets::class)->settingsOf(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($settings['followed']);
    }

    private function switchOnFollowed(KernelBrowser $browser, null|string $csrfToken = null): void
    {
        $token = $csrfToken ?? self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken(RegisterPushDeviceController::CSRF_TOKEN_ID)->getValue();

        $browser->request('POST', '/native/push/followed-on', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: '{}');
    }

    private function savedJustNow(string $timeId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE id = :time",
            ['time' => $timeId],
        );
    }
}
