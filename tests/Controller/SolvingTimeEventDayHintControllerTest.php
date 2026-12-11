<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PopularPuzzlesSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The add/edit-time form's "When was it?" endpoint (docs/features/event-day-hint.md): the event's earlier day for the
 * puzzle with every text the form shows, or `{"hint": null}` - signed-in players only, never cached
 */
final class SolvingTimeEventDayHintControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use PopularPuzzlesSeeding;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAnEarlierEventDayComesWithItsTexts(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $eventId = self::seedPopularEvent('Rowan Hill Classic', day: '-20 days');
        $puzzleId = self::seedPopularPuzzle('Rowan Hill');

        $browser->request('GET', '/en/solving-time-event-day-hint?people=0&competition=' . $eventId . '&puzzle=' . $puzzleId . '&tz=Europe%2FPrague');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        /** @var array{hint: array{day: string, text: string, use: string, keep: string}} $answer */
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $day = TestClock::now()->modify('-20 days');

        self::assertSame($day->format('d.m.Y'), $answer['hint']['day']);
        self::assertStringContainsString('Rowan Hill Classic was on', $answer['hint']['text']);
        self::assertStringContainsString($day->format('Y'), $answer['hint']['use']);
        self::assertSame('Keep my date', $answer['hint']['keep']);
    }

    public function testTheFormsOwnDayOrGarbageAnswersNull(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $eventId = self::seedPopularEvent('Rowan Vale Classic', day: '-20 days');
        $puzzleId = self::seedPopularPuzzle('Rowan Vale');

        foreach (
            [
            '?competition=' . $eventId . '&puzzle=' . $puzzleId . '&date=' . TestClock::now()->modify('-20 days')->format('d.m.Y'),
            '?competition=nonsense&puzzle=' . $puzzleId,
            '?competition=' . $eventId . '&puzzle=nonsense&people=abc&date=99.99.9999&tz=%00',
            '',
            ] as $query
        ) {
            $browser->request('GET', '/en/solving-time-event-day-hint' . $query);

            self::assertResponseIsSuccessful();
            self::assertSame('{"hint":null}', $browser->getResponse()->getContent(), $query);
        }
    }

    public function testTheKillSwitchAnswersNull(): void
    {
        $this->overrideFeatureFlagEnv('EVENT_DAY_HINT', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $eventId = self::seedPopularEvent('Rowan Brook Classic', day: '-20 days');
        $puzzleId = self::seedPopularPuzzle('Rowan Brook');

        $browser->request('GET', '/en/solving-time-event-day-hint?competition=' . $eventId . '&puzzle=' . $puzzleId);

        self::assertResponseIsSuccessful();
        self::assertSame('{"hint":null}', $browser->getResponse()->getContent());

        // The form carries no endpoint URL: the controller stays idle and asks nothing
        $page = $browser->request('GET', '/en/puzzle-add/' . $puzzleId);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-controller~="event-day-hint"]'));
        self::assertCount(0, $page->filter('[data-event-day-hint-url-value]'));
    }

    public function testTheFormCarriesTheEndpointWhileSwitchedOn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', '/en/puzzle-add/' . self::seedPopularPuzzle('Rowan Glen'));

        self::assertResponseIsSuccessful();
        self::assertSame('/en/solving-time-event-day-hint', $page->filter('[data-controller~="event-day-hint"]')->attr('data-event-day-hint-url-value'));
    }

    public function testAGuestGetsNothing(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/solving-time-event-day-hint');

        self::assertFalse($browser->getResponse()->isSuccessful());
    }
}
