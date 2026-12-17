<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * How people take part and how results are confirmed, through the settings page and the internal API
 * (docs/features/online-competitions/join-link.md §3.1, §3.2): the two option cards with the camera's "Beta", the
 * camera's own settings hidden for the simple timer, the lock from the start - and the participant page's simple
 * timer: no photo consent, its intro instead.
 */
final class OnlineTimingModeControllerTest extends WebTestCase
{
    use InternalApiRequests;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    public function testTheSettingsPageOffersBothWaysToTakePart(): void
    {
        $browser = $this->signedIn();

        $crawler = $browser->request('GET', self::url());

        self::assertResponseIsSuccessful();
        self::assertSame('required', $crawler->filter('input[name="online_round_settings_form[cameraMode]"][checked]')->attr('value'));
        self::assertSame('review', $crawler->filter('input[name="online_round_settings_form[confirmation]"][checked]')->attr('value'));
        self::assertCount(2, $crawler->filter('[data-online-camera-option]'));
        self::assertStringContainsString('Beta', $crawler->filter('[data-online-camera-option="required"]')->text());
        self::assertStringContainsString('Simple timer', $crawler->filter('[data-online-camera-option="none"]')->text());
        // A camera round shows its camera settings
        self::assertNull($crawler->filter('[data-camera-only]')->first()->attr('hidden'));
    }

    public function testSavingTheSimpleTimerHidesTheCameraSettings(): void
    {
        $browser = $this->signedIn();

        $browser->request('GET', self::url());
        $browser->submitForm('Save settings', [
            'online_round_settings_form[cameraMode]' => 'none',
            'online_round_settings_form[confirmation]' => 'automatic',
            'online_round_settings_form[detectionMode]' => 'shadow',
        ]);

        self::assertResponseRedirects();
        $row = $this->onlineRoundRow();
        self::assertSame(['none', 'automatic', 'off'], [$row['camera_mode'], $row['confirmation'], $row['detection_mode']]);

        $crawler = $browser->request('GET', self::url());
        self::assertSame('none', $crawler->filter('input[name="online_round_settings_form[cameraMode]"][checked]')->attr('value'));
        self::assertNotNull($crawler->filter('[data-camera-only]')->first()->attr('hidden'));
        // "When time is up" names no photo for the simple timer - the camera's photo line is hidden
        self::assertStringNotContainsString('photo', $crawler->filter('#online_round_settings_form_unfinishedMeasure_help')->text());
        foreach ($crawler->filter('[data-camera-only]') as $element) {
            self::assertTrue($element instanceof \DOMElement && $element->hasAttribute('hidden'));
        }
    }

    public function testTheModeCannotChangeOnceTheStartIsSet(): void
    {
        $browser = $this->signedIn();
        $this->connection()->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '5 minutes' WHERE id = :id",
            ['id' => self::ROUND],
        );

        $crawler = $browser->request('GET', self::url());
        self::assertCount(1, $crawler->filter('[data-camera-mode-locked]'));

        // The disabled radios are not sent - the round keeps its mode, the confirmation still changes
        $browser->submitForm('Save settings', [
            'online_round_settings_form[confirmation]' => 'automatic',
        ]);

        self::assertResponseRedirects();
        $row = $this->onlineRoundRow();
        self::assertSame(['required', 'automatic'], [$row['camera_mode'], $row['confirmation']]);
    }

    /**
     * Choosing the camera suggests "Confirmed by you" in the page. The camera refused (the round was started in another
     * tab), the page comes back with what is stored for both, so the next save changes nothing nobody chose
     */
    public function testARefusedCameraTakesItsSuggestedConfirmationBack(): void
    {
        $browser = $this->signedIn();
        $this->connection()->executeStatement("UPDATE online_round SET camera_mode = 'none', confirmation = 'automatic', detection_mode = 'off' WHERE id = :id", ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        $stale = $browser->request('GET', self::url())->selectButton('Save settings')->form();
        $this->connection()->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '5 minutes' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $stale['online_round_settings_form[cameraMode]'] = 'required';
        $stale['online_round_settings_form[confirmation]'] = 'review';

        $crawler = $browser->submit($stale);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Nothing was changed The round has started', $crawler->filter('#settings-refused')->text());
        self::assertSame(['none', 'automatic', 'left'], self::chosen($crawler));
        self::assertSame('false', $crawler->filter('form[name="online_round_settings_form"]')->attr('data-organizer-edit-form-refused-value'), 'nothing is left unsaved: no bar');

        // The save that stored it: the page as it came back, saved once more
        $browser->submitForm('Save settings');
        self::assertResponseStatusCodeSame(303);
        self::assertSame(['none', 'automatic'], [$this->onlineRoundRow()['camera_mode'], $this->onlineRoundRow()['confirmation']]);

        // Anything else typed stays typed, and is said to be unsaved
        $stale['online_round_settings_form[unfinishedMeasure]'] = 'placed';
        $crawler = $browser->submit($stale);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['none', 'automatic', 'placed'], self::chosen($crawler));
        self::assertSame('true', $crawler->filter('form[name="online_round_settings_form"]')->attr('data-organizer-edit-form-refused-value'));
        self::assertSame('left', $this->onlineRoundRow()['unfinished_measure']);
    }

    public function testTheInternalApiSetsAndReportsTheMode(): void
    {
        $browser = self::createClient();

        $answer = self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . self::ROUND . '/online-timing', [
            'cameraMode' => 'none',
            'confirmation' => 'automatic',
            'detectionMode' => 'on',
        ]);

        self::assertResponseIsSuccessful();
        $timing = $answer['onlineTiming'];
        self::assertIsArray($timing);
        self::assertSame('none', $timing['cameraMode']);
        self::assertSame('automatic', $timing['confirmation']);
        self::assertSame('off', $timing['detectionMode'], 'the simple timer has no detection');

        self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . self::ROUND . '/online-timing', ['cameraMode' => 'sometimes']);
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheInternalApiRefusesAnotherModeOnceTheRoundStarted(): void
    {
        $browser = self::createClient();
        $this->connection()->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW . " - INTERVAL '5 minutes' WHERE id = :id",
            ['id' => self::ROUND],
        );

        self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . self::ROUND . '/online-timing', ['cameraMode' => 'none']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('required', $this->onlineRoundRow()['camera_mode']);

        // The same mode again is no change
        self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . self::ROUND . '/online-timing', ['cameraMode' => 'required', 'confirmation' => 'automatic']);
        self::assertResponseIsSuccessful();
    }

    public function testTheParticipantPageOfTheSimpleTimerAsksForNoPhotos(): void
    {
        $browser = self::createClient();
        $this->connection()->executeStatement(
            "UPDATE online_round SET camera_mode = 'none', confirmation = 'automatic' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO],
        );

        $crawler = $browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED);

        self::assertResponseIsSuccessful();
        self::assertSame('none', $crawler->filter('.compete')->attr('data-camera-mode'));
        // The intro is there, the photo consent is the camera's only (compete.scss hides it by the mode)
        self::assertCount(1, $crawler->filter('.compete-intro-card[data-timer-only] [data-action="compete#continueIntro"]'));
        self::assertCount(1, $crawler->filter('form.compete-consent[data-camera-only]'));
        self::assertSame(['camera' => 'none', 'autoConfirm' => true], array_intersect_key(self::settingsOf($crawler->filter('[data-compete-target="initialState"]')->text()), ['camera' => 1, 'autoConfirm' => 1]));
    }

    public function testACameraRoundsParticipantPageIsTheCameraPage(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED);

        self::assertResponseIsSuccessful();
        self::assertSame('required', $crawler->filter('.compete')->attr('data-camera-mode'));
        self::assertArrayNotHasKey('camera', self::settingsOf($crawler->filter('[data-compete-target="initialState"]')->text()));
    }

    /**
     * @return array<string, mixed> the page's initial state's round.settings
     */
    private static function settingsOf(string $json): array
    {
        $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['round'] ?? null);
        self::assertIsArray($state['round']['settings'] ?? null);

        /** @var array<string, mixed> */
        return $state['round']['settings'];
    }

    /**
     * @return list<null|string> how people take part, how results are recorded, what is counted when time is up
     */
    private static function chosen(Crawler $crawler): array
    {
        return array_map(
            static fn (string $field): null|string => $crawler->filter('input[name="online_round_settings_form[' . $field . ']"][checked]')->attr('value'),
            ['cameraMode', 'confirmation', 'unfinishedMeasure'],
        );
    }

    private static function url(): string
    {
        return '/en/online-rounds/' . self::ROUND . '/settings';
    }

    private function signedIn(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function onlineRoundRow(): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        self::assertIsArray($row);

        return $row;
    }
}
