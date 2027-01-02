<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Controller\Native\RegisterPushDeviceController;
use SpeedPuzzling\Web\Controller\PushNotificationSettingsController;
use SpeedPuzzling\Web\Message\EditLockScreenSettings;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Query\GetLockScreenSettings;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\PushPhoneSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\FeatureRequestEmails;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Settings → Notifications (docs/features/notifications.md "Settings"): what arrives where, a line per topic, and each topic
 * with all switches of a kind together - one look per platform, every switch saving as it is flipped (the bell's and the
 * e-mail switches = EditMessagingSettings, the phone's = EditPushSettings).
 */
final class NotificationSettingsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    use PushPhoneSeeding;

    private const string URL = '/en/notification-settings';
    private const string IOS_PUSH = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button top-bar nav-badges push]';
    private const string ANDROID_PUSH = 'Mozilla/5.0 (Linux; Android 15) MySpeedPuzzling Android/1.1.0; Hotwire Native Android; Turbo Native Android; bridge-components: [button top-bar nav-badges push]';
    private const string IOS_CARDS = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.6.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button top-bar nav-badges push app-settings live-card]';
    private const string IOS_OLD = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in]';
    private const string BROWSER = 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Safari/605.1.15';

    private function signedIn(string $userAgent = self::BROWSER, string $playerId = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', $userAgent);
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::URL);
        self::assertResponseRedirects();
    }

    public function testTheFirstPageSaysWhatArrivesWhere(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        self::assertSame('Notification settings', $crawler->filter('h1')->text());
        self::assertCount(1, $crawler->filter('.ns.ns-web'));
        self::assertCount(1, $crawler->filter('body.ns-body-web'));
        self::assertSame(
            ['Topics', 'Devices receiving notifications'],
            $crawler->filter('h2.ns-section-title')->each(static fn (Crawler $node): string => $node->text()),
        );
        $topics = $crawler->filter('[data-testid="notification-topics"] a');
        self::assertSame(
            ['Your events', 'Other puzzlers', 'Your puzzling', 'Puzzles', 'News from us'],
            $topics->filter('.ns-row-label')->each(static fn (Crawler $node): string => $node->text()),
        );
        self::assertSame(
            array_map(static fn (string $topic): string => self::URL . '/' . $topic, ['events', 'puzzlers', 'puzzling', 'puzzles', 'news']),
            $topics->extract(['href']),
        );
        // No phone of theirs receives anything yet: nothing speaks of it but the note where it is switched on
        self::assertSame(
            ['Bell E-mail', 'Bell E-mail', 'Bell E-mail', 'Bell', 'E-mail'],
            $topics->filter('[data-testid="topic-ways"]')->each(static fn (Crawler $node): string => $node->text()),
        );
        self::assertStringContainsString('turn them on in the app', $crawler->filter('[data-testid="push-web-note"]')->text());
        self::assertCount(0, $crawler->filter('[data-controller~="native-push"][data-native-push-mode-value="settings"]'));
        self::assertCount(0, $crawler->filter('[data-testid="push-phone"]'));
        // The switches stand in the topics
        self::assertCount(0, $crawler->filter('main input[type="checkbox"]'));

        // The addresses of the page before: the list, the phone's part, and the topic the feature requests are in
        foreach (['in-app-notifications', 'email-notifications', 'push-notifications'] as $id) {
            self::assertCount(1, $crawler->filter('#' . $id), $id);
        }

        // A link to the whole list marks nothing in it
        self::assertCount(2, $crawler->filter('#in-app-notifications[data-unmarked], #email-notifications[data-unmarked]'));

        self::assertSame(
            '{"feature-request-emails":"\/en\/notification-settings\/news#feature-request-emails"}',
            $crawler->filter('[data-settings-page-moved-value]')->attr('data-settings-page-moved-value'),
        );
    }

    public function testTheWaysFollowWhatThePlayerChose(): void
    {
        $browser = $this->signedIn();
        self::seedPhone(PlayerFixture::PLAYER_REGULAR);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new EditPushSettings(PlayerFixture::PLAYER_REGULAR, ['questions' => false, 'catalogue' => false]));
        $bus->dispatch(new EditMessagingSettings(PlayerFixture::PLAYER_REGULAR, null, null, null, newsletterEnabled: false, resultEmailsEnabled: null, featureRequestEmails: FeatureRequestEmails::None));

        $crawler = $browser->request('GET', self::URL);
        self::assertSame(
            ['Bell Device E-mail', 'Bell Device E-mail', 'Bell Device E-mail', 'Bell', 'Off'],
            $crawler->filter('[data-testid="topic-ways"]')->each(static fn (Crawler $node): string => $node->text()),
        );
        self::assertCount(1, $crawler->filter('[data-testid="push-phone"]'));
        self::assertCount(0, $crawler->filter('[data-testid="push-web-note"]'));
    }

    public function testATopicHasEverySwitchOfAKindTogether(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL . '/puzzlers');
        self::assertResponseIsSuccessful();

        self::assertSame('Other puzzlers', $crawler->filter('h1')->text());
        // Also on a computer, where the list of the settings stands beside it
        self::assertSame(self::URL, $crawler->filter('.settings-back.is-always.web-back a')->attr('href'));
        self::assertCount(1, $crawler->filter('form[data-controller="settings-autosave"]'));
        self::assertSame(
            ['Messages', 'Puzzling together', 'Results added with you', 'Marketplace and lending', 'A puzzle from your wishlist is offered', 'Someone was faster than you', 'New times from people you follow'],
            $crawler->filter('h2.ns-kind-name')->each(static fn (Crawler $node): string => $node->text()),
        );

        // Always in the bell: said, not switchable
        self::assertStringContainsString('In the bell Always on', $crawler->filter('[data-testid="notification-kind-messages"]')->text());
        $faster = $crawler->filter('[data-testid="notification-kind-faster"]');
        self::assertCount(1, $faster->filter('[name="notification_topic[notifyFaster]"][role="switch"][checked]'));
        // A screen reader hears whose switch it is
        self::assertSame('Someone was faster than you: In the bell', $faster->filter('.ns-row-switch .ns-row-label')->text());
        self::assertStringContainsString('Off = no card on Home either.', $faster->text());

        // No phone, no switch of it, and nothing that says so
        self::assertCount(0, $crawler->filter('[name^="categories"], [name="phone_shown"], .ns-off-in-bell, [data-testid="push-state"]'));
        // Each way of it says its own, the card has no line for both
        $followed = $crawler->filter('[data-testid="notification-kind-followed"]');
        self::assertCount(0, $followed->filter('.ns-kind-help'));
        self::assertStringContainsString('always on Home under Following', $followed->filter('.ns-row-way')->text());

        self::seedPhone(PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', self::URL . '/puzzlers');
        self::assertCount(7, $crawler->filter('[name^="categories"][role="switch"]'));
        self::assertCount(1, $crawler->filter('[name="phone_shown"]'));
        self::assertCount(0, $crawler->filter('input[disabled]'), 'a disabled checkbox is missing from the POST');
        // Off in the bell = no push: the phone's line of the same card can say so (CSS :has())
        foreach (['wishlist_offers', 'faster', 'followed'] as $kind) {
            $card = $crawler->filter('[data-testid="notification-kind-' . $kind . '"]');
            self::assertCount(1, $card->filter('.ns-bell-switch'), $kind);
            self::assertCount(1, $card->filter('.ns-row-needs-bell .ns-off-in-bell'), $kind);
        }

        self::assertCount(3, $crawler->filter('.ns-off-in-bell'));
        // Nice to have: off until the player says yes
        self::assertCount(0, $crawler->filter('[data-testid="notification-kind-wishlist_offers"] [checked]'));
        $followed = $crawler->filter('[data-testid="notification-kind-followed"]');
        self::assertCount(0, $followed->filter('.ns-kind-help'));
        self::assertStringNotContainsString('this can be a lot', $followed->filter('.ns-row-way')->eq(0)->text());
        self::assertStringContainsString('this can be a lot', $followed->filter('.ns-row-way')->eq(1)->text());

        // How often applause may come is said beside the phone's switch alone (push_reactions_per_player)
        $reactions = $browser->request('GET', self::URL . '/puzzling')->filter('[data-testid="notification-kind-reactions"]');
        self::assertSame('Applause on your results', $reactions->filter('.ns-kind-help')->text());
        self::assertStringNotContainsString('3 hours', $reactions->filter('.ns-row-way')->eq(0)->text());
        self::assertStringContainsString('At most once every 3 hours.', $reactions->filter('.ns-row-way')->eq(1)->text());
    }

    /**
     * "Puzzling together" said "results others add with you" until that got a switch of its own: whoever switched it off sees the new
     * one off, and from the first tap on either of them each is on its own
     */
    public function testResultsAddedWithYouFollowPuzzlingTogetherUntilOneOfThemIsTouched(): void
    {
        $browser = $this->signedIn();
        self::seedPhone(PlayerFixture::PLAYER_REGULAR);
        $database = self::getContainer()->get(Connection::class);
        $states = function () use ($browser): array {
            $crawler = $browser->request('GET', self::URL . '/puzzlers');

            return [
                $crawler->filter('[name="categories[together]"][checked]')->count() === 1,
                $crawler->filter('[name="categories[added_with_you]"][checked]')->count() === 1,
            ];
        };
        $flip = static fn (string $kind, bool $on): mixed => self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditPushSettings(PlayerFixture::PLAYER_REGULAR, [$kind => $on]));
        $startsWith = static function (null|string $categories) use ($database): void {
            $database->executeStatement('DELETE FROM push_settings');

            if ($categories !== null) {
                $database->insert('push_settings', ['player_id' => PlayerFixture::PLAYER_REGULAR, 'categories' => $categories]);
            }

            self::getContainer()->get(EntityManagerInterface::class)->clear();
        };

        $startsWith(null);
        self::assertSame([true, true], $states());

        $startsWith('{"together": false}');
        self::assertSame([false, false], $states(), 'switched off before there were two');
        $flip('added_with_you', true);
        self::assertSame([false, true], $states());

        $startsWith('{"together": false}');
        $flip('together', true);
        self::assertSame([true, false], $states(), 'nobody touched the new one');

        $startsWith(null);
        $flip('together', false);
        self::assertSame([false, true], $states(), 'the page showed the new one on');
    }

    /**
     * The end of an import is news of "Events and results" in the bell and on the phone, so its e-mail stands there too
     */
    public function testTheSpreadsheetImportStandsInOneTopic(): void
    {
        $browser = $this->signedIn();
        $events = $browser->request('GET', self::URL . '/events')->filter('[data-testid="notification-kind-events"]');
        self::assertStringContainsString('your spreadsheet imports', $events->filter('.ns-kind-help')->text());
        self::assertSame('Events and results: By e-mail: your spreadsheet import', $events->filter('.ns-row-switch .ns-row-label')->text());
        self::assertStringNotContainsString('import', $browser->request('GET', self::URL . '/puzzling')->filter('main form')->text());
    }

    public function testWhatOtherPagesLinkToIsThere(): void
    {
        $browser = $this->signedIn();
        self::assertCount(3, $browser->request('GET', self::URL . '/news')->filter('#feature-request-emails input[type="radio"]'));
        $browser->request('GET', self::URL . '/lock-screen');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheLockScreenHasItsSwitchesOnlyInAnAppWithItsCards(): void
    {
        // An app from before the cards
        $browser = $this->signedIn(self::IOS_PUSH);
        self::assertCount(0, $browser->request('GET', self::URL)->filter('[data-testid="notification-topic-lock-screen"]'));
        $browser->request('GET', self::URL . '/lock-screen');
        self::assertResponseStatusCodeSame(404);

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS_CARDS);
        $topic = $browser->request('GET', self::URL)->filter('[data-testid="notification-topic-lock-screen"]');
        self::assertSame(self::URL . '/lock-screen', $topic->attr('href'));
        // Not a push: said without a phone that receives them
        self::assertSame('Device', $topic->filter('[data-testid="topic-ways"] .ns-way:not([hidden])')->text());

        $crawler = $browser->request('GET', self::URL . '/lock-screen');
        self::assertResponseIsSuccessful();
        // "Your competitions" is stored and shown while our server sends such cards
        self::assertSame(['lock_screen[stopwatch]', 'lock_screen[best_time]'], $crawler->filter('main input[type="checkbox"][checked]')->extract(['name']));
        self::assertCount(1, $crawler->filter('[data-testid="lock-screen-forbidden"][hidden]'), 'only the app knows whether the phone allows it');
        self::assertCount(0, $crawler->filter('[data-testid="push-state"]'));

        $form = $crawler->filter('form[name="notification_topic"]')->form();
        $values = [...$form->getPhpValues(), 'lock_screen' => ['best_time' => '1']];
        $browser->request('POST', self::URL . '/lock-screen', [...$values, 'changed' => ['lock_screen[stopwatch]']], server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertSame('{"saved":true}', (string) $browser->getResponse()->getContent());

        $settings = self::getContainer()->get(GetLockScreenSettings::class)->ofPlayer(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['stopwatch' => false, 'competitions' => true, 'best_time' => true], $settings->all());
        self::assertSame('Off', $browser->request('GET', self::URL)->filter('[data-testid="notification-topic-lock-screen"] [data-testid="topic-ways"]')->text());

        // Without the script, and the one that is not shown stays as it is: stored for the day it is
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new EditLockScreenSettings(PlayerFixture::PLAYER_REGULAR, ['competitions' => false]));
        $browser->request('POST', self::URL . '/lock-screen', [...$values, 'lock_screen' => ['stopwatch' => '1']]);
        self::assertResponseRedirects(self::URL . '/lock-screen');
        self::assertSame(
            ['stopwatch' => true, 'competitions' => false, 'best_time' => false],
            self::getContainer()->get(GetLockScreenSettings::class)->ofPlayer(PlayerFixture::PLAYER_REGULAR)->all(),
        );
    }

    public function testTheCompetitionsHaveTheirSwitchWhileOurServerSendsTheirCards(): void
    {
        $this->overrideFeatureFlagEnv('LIVE_CARD_PUSHES', true);
        $browser = $this->signedIn(self::IOS_CARDS);

        $topic = $browser->request('GET', self::URL)->filter('[data-testid="notification-topic-lock-screen"]');
        self::assertStringContainsString('your competitions', $topic->text());

        $crawler = $browser->request('GET', self::URL . '/lock-screen');
        self::assertSame(
            ['lock_screen[stopwatch]', 'lock_screen[competitions]', 'lock_screen[best_time]'],
            $crawler->filter('main input[type="checkbox"][checked]')->extract(['name']),
        );

        $values = [...$crawler->filter('form[name="notification_topic"]')->form()->getPhpValues(), 'lock_screen' => ['stopwatch' => '1', 'best_time' => '1']];
        $browser->request('POST', self::URL . '/lock-screen', [...$values, 'changed' => ['lock_screen[competitions]']], server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1', 'HTTP_ACCEPT' => 'application/json']);
        self::assertSame('{"saved":true}', (string) $browser->getResponse()->getContent());
        self::assertSame(
            ['stopwatch' => true, 'competitions' => false, 'best_time' => true],
            self::getContainer()->get(GetLockScreenSettings::class)->ofPlayer(PlayerFixture::PLAYER_REGULAR)->all(),
        );
    }

    public function testTheAppsGetTheirOwnLookAndThePhonesStateRow(): void
    {
        foreach (['ios' => self::IOS_PUSH, 'android' => self::ANDROID_PUSH] as $platform => $userAgent) {
            $browser = $this->signedIn($userAgent);
            $crawler = $browser->request('GET', self::URL);
            self::assertResponseIsSuccessful();

            self::assertCount(1, $crawler->filter('.ns.ns-' . $platform), $platform);
            self::assertCount(1, $crawler->filter('body.ns-body-' . $platform), $platform);

            // A phone the server does not know yet: its room kept, nothing shown until the shell answers
            $state = $crawler->filter('[data-testid="push-state"][data-native-push-mode-value="settings"]');
            self::assertCount(1, $state, $platform);
            self::assertStringContainsString('is-pending', (string) $state->attr('class'));
            self::assertCount(1, $crawler->filter('[data-testid="push-turn-on"][data-action="native-push#enable"]:not([hidden])'));
            self::assertCount(1, $crawler->filter('[data-testid="push-open-settings"][data-action="native-push#openSettings"][hidden]'));
            // Fredrik's sentence: phone notifications off, the bell still has everything
            self::assertStringContainsString("Notifications on this device are off. You'll still see everything in the bell, with the count on it.", $state->filter('#push-notifications')->text());
            // "Phone" joins the ways of the four topics it has once it is allowed (native_push_controller.js)
            self::assertCount(4, $state->filter('[data-testid="topic-ways"] [data-native-push-target="way"][hidden]'));
            self::assertCount(1, $crawler->filter('[data-testid="push-phones"]'));
            // The same row on a topic, where the phone's switches are missing until a phone is allowed: never no way forward
            foreach (['events' => 1, 'puzzlers' => 1, 'puzzling' => 1, 'puzzles' => 1, 'news' => 0] as $topic => $rows) {
                $page = $browser->request('GET', self::URL . '/' . $topic);
                self::assertCount(0, $page->filter('[name^="categories"]'), $topic);
                self::assertCount($rows, $page->filter('[data-testid="push-state"][data-native-push-refetch-value="true"]'), $topic);
                self::assertCount($rows, $page->filter('[data-testid="push-state"] [data-testid="push-turn-on"]:not([hidden])'), $topic);
            }

            // The notifications page's offer is never here, and the layout's sync stands down for the state row
            self::assertCount(0, $crawler->filter('[data-testid="push-card"]'));
            self::ensureKernelShutdown();
        }
    }

    public function testAPhoneTheServerKnowsStartsAsAllowed(): void
    {
        $browser = $this->signedIn(self::IOS_PUSH);
        $token = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken(RegisterPushDeviceController::CSRF_TOKEN_ID)->getValue();
        $browser->request('POST', '/native/push/register', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: (string) json_encode([
            'installationId' => '6f1c2a5e-8d3b-4c7a-9e21-0b5d4f3a2c11',
            'token' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90',
            'environment' => 'sandbox',
            'appVersion' => '1.1.0',
        ]));
        self::assertResponseIsSuccessful();

        $crawler = $browser->request('GET', self::URL);
        $state = $crawler->filter('[data-testid="push-state"]');
        self::assertStringNotContainsString('is-pending', (string) $state->attr('class'));
        self::assertCount(1, $crawler->filter('[data-native-push-target="grantedValue"]:not([hidden])'));
        self::assertCount(1, $crawler->filter('[data-testid="push-turn-on"][hidden]'));
        self::assertCount(1, $crawler->filter('[data-testid="push-phone"]'));
        self::assertCount(0, $crawler->filter('[data-native-push-target="way"]'), 'the ways say "Phone" by themselves');

        // A topic has the switches, and nothing to turn on
        $crawler = $browser->request('GET', self::URL . '/events');
        self::assertCount(4, $crawler->filter('[name^="categories"]'));
        self::assertCount(0, $crawler->filter('[data-testid="push-state"]'));
    }

    public function testAnAppBuiltBeforePushIsAskedToUpdate(): void
    {
        $crawler = $this->signedIn(self::IOS_OLD)->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="push-update-app"]'));
        self::assertCount(0, $crawler->filter('[data-controller~="native-push"][data-native-push-mode-value="settings"]'));
    }

    public function testASwitchSavesAsItIsFlippedAndTouchesNothingElse(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL . '/puzzlers');
        $form = $crawler->filter('form[name="notification_topic"]')->form();
        // The page is older than what was changed on the phone meanwhile
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditMessagingSettings(PlayerFixture::PLAYER_REGULAR, null, null, null, null, null, partnerFinderEmails: false));
        $faster = $form['notification_topic[notifyFaster]'];
        self::assertInstanceOf(ChoiceFormField::class, $faster);
        self::assertSame('1', $faster->getValue(), 'on by default');
        $faster->untick();

        // The autosave request: JSON, no redirect, no flash
        $browser->request(
            'POST',
            self::URL . '/puzzlers',
            [...$form->getPhpValues(), 'changed' => ['notification_topic[notifyFaster]']],
            server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1', 'HTTP_ACCEPT' => 'application/json'],
        );
        self::assertResponseIsSuccessful();
        self::assertSame('{"saved":true}', (string) $browser->getResponse()->getContent());

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->partnerFinderEmails, 'only what was flipped is meant');
        self::assertTrue($player->allowDirectMessages, 'the switch of Privacy, untouched');
        self::assertTrue($player->newsletterEnabled);

        $crawler = $browser->request('GET', self::URL . '/puzzlers');
        self::assertCount(1, $crawler->filter('[name="notification_topic[notifyFaster]"]:not([checked])'));
        self::assertCount(0, $crawler->filter('[data-flash="success"]'), 'an autosave leaves no flash behind');
    }

    /**
     * Without the script a page sends all of its switches: whoever flips another one has said nothing about a notice they were
     * never asked about, and is still offered it (docs/features/quiet-notices.md)
     */
    #[DataProvider('provideQuietNotices')]
    public function testAnotherSwitchIsNoAnswerToAQuietNotice(QuietNotice $notice, string $field, string $another): void
    {
        $browser = $this->signedIn();
        $url = self::URL . '/' . $notice->kind()->topic()->value;
        $answer = static fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT is_on FROM quiet_notice_answer WHERE player_id = ? AND notice = ?', [PlayerFixture::PLAYER_REGULAR, $notice->value]);
        $rows = static fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM quiet_notice_answer WHERE player_id = ? AND notice = ?', [PlayerFixture::PLAYER_REGULAR, $notice->value]);
        $save = static function (string $name, bool $isOn) use ($browser, $url): void {
            $form = $browser->request('GET', $url)->filter('form[name="notification_topic"]')->form();
            $switch = $form["notification_topic[$name]"];
            self::assertInstanceOf(ChoiceFormField::class, $switch);
            $isOn ? $switch->tick() : $switch->untick();
            $browser->submit($form);
            self::assertResponseRedirects($url, 303);
        };

        $save($another, false);
        self::assertSame(0, $rows());

        $save($field, true);
        self::assertTrue($answer());

        $save($field, false);
        self::assertFalse($answer());
        self::assertSame(1, $rows(), 'Switched off by them: an answer, never offered again');
    }

    /**
     * @return iterable<string, array{QuietNotice, string, string}>
     */
    public static function provideQuietNotices(): iterable
    {
        yield 'wishlist' => [QuietNotice::WishlistOffers, 'notifyWishlistOffers', 'notifyFaster'];
        yield 'month' => [QuietNotice::MonthReady, 'notifyMonthReady', 'notifyReactions'];
        yield 'a year ago' => [QuietNotice::YearAgo, 'notifyYearAgo', 'notifyReactions'];
    }

    public function testWithoutTheScriptATopicStillSavesWithAFlash(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL . '/news');
        $form = $crawler->filter('form[name="notification_topic"]')->form();
        $newsletter = $form['notification_topic[newsletterEnabled]'];
        self::assertInstanceOf(ChoiceFormField::class, $newsletter);
        $newsletter->untick();
        $browser->submit($form);

        self::assertResponseRedirects(self::URL . '/news', 303);
        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->newsletterEnabled);
        self::assertTrue($player->allowDirectMessages);
        self::assertTrue($player->resultEmailsEnabled);
        self::assertStringContainsString('Saved.', $browser->followRedirect()->filter('[data-flash="success"]')->text());
    }

    public function testAnExpiredFormIsRefused(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', self::URL . '/news');
        $values = $crawler->filter('form[name="notification_topic"]')->form()->getPhpValues();
        self::assertIsArray($values['notification_topic']);
        unset($values['notification_topic']['newsletterEnabled']);
        $values['notification_topic']['_token'] = 'expired';

        // The error stands on the page, the script puts the switch back
        $crawler = $browser->request('POST', self::URL . '/news', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('form[name="notification_topic"] [data-testid="ns-form-error"]'));

        $browser->request('POST', self::URL . '/news', $values, server: ['HTTP_X_SETTINGS_AUTOSAVE' => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('{"saved":false}', (string) $browser->getResponse()->getContent());
        self::assertTrue(self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->newsletterEnabled);
    }

    /**
     * What a topic does not show, it does not save (EditMessagingSettings: null = keep, EditPushSettings: missing = keep).
     * The fixture player has every setting at its default, so first store a value that differs from each default - saving
     * "everything as it was" and saving only its own would look the same otherwise
     */
    public function testATopicNeverWritesWhatItDoesNotShow(): void
    {
        $browser = $this->signedIn();
        self::seedPhone(PlayerFixture::PLAYER_REGULAR);
        $this->storeOtherThanTheDefaults();

        // Without the script everything on the page is sent: both topics, one after the other
        foreach (['events', 'puzzling'] as $topic) {
            $form = $browser->request('GET', self::URL . '/' . $topic)->filter('form[name="notification_topic"]')->form();

            if ($topic === 'events') {
                $events = $form['categories[events]'];
                self::assertInstanceOf(ChoiceFormField::class, $events);
                $events->untick();
            }

            $browser->submit($form);
            self::assertResponseRedirects(self::URL . '/' . $topic, 303);
        }

        $this->assertOtherThanTheDefaultsAreKept();
        self::assertSame(['events' => false, 'marketplace' => false], $this->storedPush());
    }

    /**
     * A page from before the topics, kept open over the change (the apps keep one for the whole session): its three forms are
     * still saved, with the script and without it
     */
    public function testTheFormsOfThePageBeforeStillSave(): void
    {
        $browser = $this->signedIn();
        self::seedPhone(PlayerFixture::PLAYER_REGULAR);
        $phoneToken = $browser->request('GET', self::URL)->filter('[data-testid="push-phone"] input[name="_token"]')->attr('value');
        $this->storeOtherThanTheDefaults();
        $autosave = ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_SETTINGS_AUTOSAVE' => '1'];

        // The e-mail form had the activity e-mail only for who sees it
        $activityEmail = $browser->request('GET', self::URL . '/puzzling')->filter('#activity-email')->count() === 1;

        // One flip, with everything else as the page showed it
        $browser->request('POST', self::URL, [
            PushNotificationSettingsController::FORMER_EMAIL_FORM => [
                'emailNotificationsEnabled' => '1',
                'emailNotificationFrequency' => EmailNotificationFrequency::TwentyFourHours->value,
                'newsletterEnabled' => '1',
                'resultEmailsEnabled' => '1',
                'partnerFinderEmails' => '1',
                'borrowRequestEmails' => '1',
                'listingRequestEmails' => '1',
                'importEmails' => '1',
                'featureRequestEmails' => FeatureRequestEmails::Upvoted->value,
                ...($activityEmail ? ['contentDigestFrequency' => ContentDigestFrequency::Weekly->value] : []),
                '_token' => 'csrf-token',
            ],
            'changed' => ['notification_settings_email[newsletterEnabled]'],
        ], server: $autosave);
        self::assertSame('{"saved":true}', (string) $browser->getResponse()->getContent());
        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->newsletterEnabled);
        self::assertSame(EmailNotificationFrequency::OneWeek, $player->emailNotificationFrequency, 'only what was flipped is meant');
        self::assertFalse($player->resultEmailsEnabled);

        // The phone's form, from a page that did not know the newest kinds yet: they are missing, and stay on
        $browser->request('POST', self::URL, [
            '_token' => $phoneToken,
            'categories' => ['messages' => '1', 'followed' => '1'],
            'changed' => ['categories[followed]'],
        ], server: $autosave);
        self::assertSame('{"saved":true}', (string) $browser->getResponse()->getContent());
        self::assertSame(['followed' => true, 'marketplace' => false], $this->storedPush());

        // All kinds, without the script: what is not ticked is off
        $on = array_filter(PushCategory::cases(), static fn (PushCategory $category): bool => !in_array($category, [PushCategory::Comments, PushCategory::Faster, PushCategory::WishlistOffers, PushCategory::MonthReady, PushCategory::YearAgo], true));
        $browser->request('POST', self::URL, [
            '_token' => $phoneToken,
            'categories' => array_fill_keys(array_map(static fn (PushCategory $category): string => $category->value, $on), '1'),
        ], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects(self::URL, 303);
        $push = ['comments' => false, 'followed' => true, 'marketplace' => true];
        self::assertSame($push, $this->storedPush());

        // The whole form, without the script: everything but "faster" switched off
        $browser->request('POST', self::URL, [
            PushNotificationSettingsController::FORMER_BELL_FORM => ['notifyFaster' => '1', '_token' => 'csrf-token'],
        ], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects(self::URL, 303);
        $settings = self::getContainer()->get(FeedSettingsRepository::class)->find(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($settings);
        self::assertFalse($settings->notifyReactions);
        self::assertFalse(self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->resultEmailsEnabled);

        // Refused: nothing is saved, and the script is told
        $browser->request('POST', self::URL, ['categories' => ['faster' => '1'], '_token' => 'expired'], server: $autosave);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('{"saved":false}', (string) $browser->getResponse()->getContent());
        self::assertSame($push, $this->storedPush());
    }

    private function storeOtherThanTheDefaults(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new EditMessagingSettings(
            PlayerFixture::PLAYER_REGULAR,
            allowDirectMessages: false,
            emailNotificationsEnabled: true,
            emailNotificationFrequency: EmailNotificationFrequency::OneWeek,
            newsletterEnabled: false,
            resultEmailsEnabled: false,
            notifyComments: false,
            notifyFollowedTimes: false,
        ));
        $bus->dispatch(new EditPushSettings(PlayerFixture::PLAYER_REGULAR, [PushCategory::Marketplace->value => false]));
    }

    private function assertOtherThanTheDefaultsAreKept(): void
    {
        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->allowDirectMessages, 'the switch of Privacy is in no topic');
        self::assertSame(EmailNotificationFrequency::OneWeek, $player->emailNotificationFrequency);
        self::assertFalse($player->newsletterEnabled);
        self::assertFalse($player->resultEmailsEnabled, 'shown as off, so its own topic saves it as off');

        $settings = self::getContainer()->get(FeedSettingsRepository::class)->find(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($settings);
        self::assertFalse($settings->notifyComments);
        self::assertFalse($settings->notifyFollowedTimes);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedPush(): array
    {
        $stored = self::getContainer()->get(Connection::class)->fetchOne('SELECT categories FROM push_settings WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($stored);
        $stored = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);
        ksort($stored);

        /** @var array<string, mixed> $stored */
        return $stored;
    }

    public function testPrivacySavesOnlyMessagesFromOthers(): void
    {
        $browser = $this->signedIn();
        $crawler = $browser->request('GET', '/en/settings/privacy');
        $form = $crawler->filter('form[name="messaging_settings_form"]')->form();
        $field = $form['messaging_settings_form[allowDirectMessages]'];
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->untick();
        $browser->submit($form);
        self::assertResponseRedirects();

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->allowDirectMessages);
        self::assertTrue($player->resultEmailsEnabled);
        self::assertTrue($player->newsletterEnabled);
        self::assertTrue($player->importEmails);
    }

    public function testPrivacysSaveKeepsStoredEmailChoices(): void
    {
        $browser = $this->signedIn();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditMessagingSettings(
            PlayerFixture::PLAYER_REGULAR,
            allowDirectMessages: true,
            emailNotificationsEnabled: false,
            emailNotificationFrequency: EmailNotificationFrequency::OneWeek,
            newsletterEnabled: false,
            resultEmailsEnabled: false,
        ));

        $crawler = $browser->request('GET', '/en/settings/privacy');
        $form = $crawler->filter('form[name="messaging_settings_form"]')->form();
        $field = $form['messaging_settings_form[allowDirectMessages]'];
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->untick();
        $browser->submit($form);
        self::assertResponseRedirects();

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->allowDirectMessages);
        self::assertFalse($player->emailNotificationsEnabled);
        self::assertSame(EmailNotificationFrequency::OneWeek, $player->emailNotificationFrequency);
        self::assertFalse($player->newsletterEnabled);
        self::assertFalse($player->resultEmailsEnabled);
    }
}
