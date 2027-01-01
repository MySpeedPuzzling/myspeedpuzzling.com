<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\MonthRecap;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use SpeedPuzzling\Web\Query\GetMonthRecapCardAnswers;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapAvailability;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\MonthRecapSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The month recap on the site (docs/features/month-recap.md): whose card is on which page on which day, how it goes away, and
 * what the editor is given. The days themselves are in MonthRecapCalendarTest, the counting in GetPlayerMonthRecapTest.
 */
final class MonthRecapPagesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use MonthRecapSeeding;
    use QueryCountAssertions;

    private const string PROFILE = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;
    private const string STATISTICS = '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR;
    private const string CALENDAR = '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR;

    public function testTheCardComesOnNewYearsDayAndLeavesOnTheEleventh(): void
    {
        $browser = $this->browserOn('2026-12-31 22:59');
        $this->solvedOn('2026-12-14 10:00:00');
        $this->solvedOn('2026-11-14 10:00:00');
        self::assertNoTrace($browser, '/en/hub', 'the last evening of the year in Prague');
        self::assertNoTrace($browser, self::PROFILE, 'nor there');
        self::assertNoTrace($browser, self::STATISTICS . '?year=2026&month=11', 'nor for a month that is over: the recap begins on 1 January');
        self::assertNoTrace($browser, self::CALENDAR . '?year=2026&month=11', 'nor in the calendar');
        $browser->request('GET', '/en/my-month/2026-11');
        self::assertResponseRedirects(self::STATISTICS . '?year=2026&month=11', 303);
        $browser->request('GET', '/en/my-month/2026-11/card');
        self::assertResponseStatusCodeSame(404);

        $this->itIs('2026-12-31 23:00');
        $hub = $browser->request('GET', '/en/hub');
        $card = $hub->filter('[data-testid="month-card-hub"]');
        self::assertCount(1, $card);
        self::assertSame('Your December is ready', trim($card->filter('a')->text()));
        self::assertSame('/en/my-month/2026-12', $card->filter('a')->attr('href'));
        self::assertSame(['/en/my-month/2026-12/card', 'lazy'], [$card->filter('turbo-frame')->attr('src'), $card->filter('turbo-frame')->attr('loading')], 'after the page, never in its way');
        self::assertCount(0, $hub->filter('[data-testid="puzzled-entry-hub"]'), 'one card at a time, the month first');
        self::assertNoTrace($browser, self::PROFILE, 'Home only');

        // An app before 1.2.0 takes one picture at a time: nothing of it there, and Puzzled keeps its place
        $app = ['HTTP_USER_AGENT' => NativeChromeTest::ios('share', 'image-actions')];
        self::assertNoTrace($browser, '/en/hub', 'in the app', $app);
        self::assertCount(1, $browser->getCrawler()->filter('[data-testid="puzzled-entry-hub"]'));
        self::assertNoTrace($browser, self::STATISTICS . '?year=2026&month=12', 'Statistics in the app', $app);
        self::assertNoTrace($browser, self::CALENDAR . '?year=2026&month=12', 'the calendar in the app', $app);
        $browser->request('GET', '/en/my-month/2026-12', server: $app);
        self::assertResponseRedirects(self::STATISTICS . '?year=2026&month=12', 303, 'a link somebody sent');

        $this->itIs('2027-01-10 22:59');
        self::assertCount(1, $browser->request('GET', '/en/hub')->filter('[data-testid="month-card-hub"]'));

        $this->itIs('2027-01-10 23:00');
        self::assertNoTrace($browser, '/en/hub', 'the 11th');
        self::assertCount(1, $browser->getCrawler()->filter('[data-testid="puzzled-entry-hub"]'), 'Puzzled comes back');
        self::assertCount(1, $browser->request('GET', self::STATISTICS . '?year=2026&month=12')->filter('[data-testid="month-recap-link"]'), 'the month stays in Statistics');
    }

    /**
     * docs/features/month-recap.md "The way back": whatever was answered to the card, and however one comes to the month
     */
    public function testAFinishedMonthKeepsItsButtonInStatisticsAndInTheCalendar(): void
    {
        $browser = $this->browserOn('2027-01-02 12:00');
        $this->solvedOn('2026-12-14 10:00:00');
        $this->solvedOn('2026-11-14 10:00:00');
        $button = static fn (string $page, string $month): Crawler => $browser->request('GET', $page . '?year=2026&month=' . $month)->filter('a.btn[data-testid="month-recap-link"]');

        foreach (['hidden', 'shared'] as $answer) {
            $browser->getContainer()->get(Connection::class)->executeStatement('DELETE FROM month_recap_card');
            self::answer($browser, self::card($browser), '/en/my-month/2026-12/' . $answer);
            self::assertNoTrace($browser, '/en/hub', $answer);

            foreach ([self::STATISTICS, self::CALENDAR] as $page) {
                self::assertSame(['Share your December', '/en/my-month/2026-12'], [trim($button($page, '12')->text()), $button($page, '12')->attr('href')], $page . ' ' . $answer);
                self::assertSame('Share your November', trim($button($page, '11')->text()), 'a month before the first card as well');
            }
        }

        // Both pages open on January: back with the arrow
        self::assertNoTrace($browser, self::CALENDAR, 'a month still running');
        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'year' => 2027, 'month' => 1], $browser);
        $calendar->call('prevMonth');
        self::assertSame('Share your December', trim($calendar->render()->crawler()->filter('[data-testid="month-recap-link"]')->text()));
    }

    /** docs/features/quiet-notices.md "Your month is ready" */
    public function testTheCardOffersToTellOfTheNextOneOnce(): void
    {
        $browser = $this->browserOn('2027-01-01 12:00');
        $this->solvedOn('2026-12-14 10:00:00');
        $offer = static fn (): Crawler => $browser->request('GET', '/en/hub')->filter('[data-testid="quiet-notice-month_ready"]');
        self::assertStringContainsString('Shall we tell you when your next month is ready?', $offer()->text());

        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET content_digest_frequency = 'monthly' WHERE id = ?", [PlayerFixture::PLAYER_REGULAR]);
        self::assertCount(0, $offer(), 'their e-mail of the month says it already');
        $connection->executeStatement("UPDATE player SET content_digest_frequency = 'weekly' WHERE id = ?", [PlayerFixture::PLAYER_REGULAR]);

        $browser->submit($offer()->filter('button[value="yes"]')->form(), [], ['HTTP_TURBO_FRAME' => 'quiet-notice-month_ready']);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $offer());
        self::assertCount(1, $browser->getCrawler()->filter('[data-testid="month-card-hub"]'));
    }

    /** docs/features/mobile-apps/share-studio.md: the apps from 1.2.0 share and save several pictures at once */
    public function testAnAppThatTakesSeveralPicturesHasTheSameRecap(): void
    {
        $browser = $this->browserOn('2026-12-31 22:59');
        $this->solvedOn('2026-12-14 10:00:00');
        $apps = ['iOS' => NativeChromeTest::ios('share', 'image-actions', 'picture-share'), 'Android' => NativeChromeTest::android('share', 'image-actions', 'picture-share')];

        foreach ($apps as $agent) {
            self::assertNoTrace($browser, '/en/hub', 'not before 1 January there either', ['HTTP_USER_AGENT' => $agent]);
        }

        $this->itIs('2026-12-31 23:00');

        foreach ($apps as $platform => $agent) {
            $app = ['HTTP_USER_AGENT' => $agent];
            self::assertSame('/en/my-month/2026-12', $browser->request('GET', '/en/hub', server: $app)->filter('[data-testid="month-card-hub"] a')->attr('href'), $platform);
            self::assertCount(1, $browser->request('GET', self::STATISTICS . '?year=2026&month=12', server: $app)->filter('[data-testid="month-recap-link"]'), $platform);

            $editor = $browser->request('GET', '/en/my-month/2026-12', server: $app);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $editor->filter('.rpe.rpe--app[data-native-prevent-pull-to-refresh] [data-testid="month-recap-save"]'), $platform);
            self::assertCount(0, $editor->filter('.rpe-head .web-back'), 'the app has its own way out');
            self::assertCount(1, $editor->filter('.rpe > script:first-child'), 'the room over the phone\'s own bar, before the first paint');
            self::assertSame($platform === 'iOS' ? 'image/*' : null, $editor->filter('[data-month-recap-target="file"]')->attr('accept'));
            /** @var array{saved: list<string>} $texts */
            $texts = self::value($editor, 'texts');
            self::assertSame([10, '1 picture saved to your photos. You can find the month in Statistics any time.', '10 pictures saved to your photos. You can find the month in Statistics any time.'], [count($texts['saved']), $texts['saved'][0] ?? null, $texts['saved'][9] ?? null]);
        }

        self::assertCount(0, $browser->request('GET', '/en/my-month/2026-12', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0'])->filter('[data-testid="month-recap-save"]'), 'a browser has one way');

        // Nothing finished in December: nothing of it in the app either
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNoTrace($browser, '/en/hub', 'a player without a solve', ['HTTP_USER_AGENT' => $apps['iOS']]);
    }

    public function testNobodyElseSeesIt(): void
    {
        $browser = $this->browserOn('2027-01-02 12:00', PlayerFixture::PLAYER_WITH_STRIPE);
        $this->solvedOn('2026-12-14 10:00:00');

        // This player finished nothing in December: no card, no address, no link, no editor
        self::assertNoTrace($browser, '/en/hub', 'a player without a solve in December');
        self::assertNoTrace($browser, self::PROFILE, 'somebody else\'s profile');
        self::assertNoTrace($browser, self::STATISTICS . '?year=2026&month=12', 'somebody else\'s Statistics');
        self::assertNoTrace($browser, self::CALENDAR . '?year=2026&month=12', 'somebody else\'s calendar');
        $browser->request('GET', '/en/my-month/2026-12');
        self::assertResponseRedirects('/en/player-statistics/' . PlayerFixture::PLAYER_WITH_STRIPE . '?year=2026&month=12', 303);
        $browser->request('GET', '/en/my-month/2026-12/card');
        self::assertResponseStatusCodeSame(404);

        // Nor does a guest
        $browser->restart();
        $browser->request('GET', '/en/my-month/2026-12');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
        $browser->request('GET', '/en/my-month/2026-12/card');
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', '/en/my-month/2026-12/hidden');
        self::assertResponseStatusCodeSame(401);
        self::assertNoTrace($browser, self::PROFILE, 'a guest');
        self::assertNoTrace($browser, self::CALENDAR . '?year=2026&month=12', 'a guest in the calendar');
    }

    /**
     * Here and not in PrivateProfileCanaryTest / BlocklistCanaryTest: their clock stands before the first recap, where these
     * pages are closed. The teammate is private and blocked by the player at once (PlayerFixture, UserBlockFixture), and one
     * of the results is saved by them: their id is in the stored path of its photos.
     */
    public function testATeammateIsCountedAndNeverNamed(): void
    {
        $browser = $this->browserOn('2027-01-02 12:00');
        $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_12, ['finished_at' => '2026-12-14 10:00:00', 'tracked_at' => '2026-12-14 10:00:00', 'suspicious' => false]);
        $photo = 'players/' . PlayerFixture::PLAYER_PRIVATE . '/finished.webp';
        $theirs = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_12, [
            'player_id' => PlayerFixture::PLAYER_PRIVATE, 'finished_at' => '2026-12-15 10:00:00', 'tracked_at' => '2026-12-15 10:00:00', 'suspicious' => false, 'finished_puzzle_photo' => $photo,
        ]);
        $database = self::getContainer()->get(Connection::class);
        $database->insert('result_photo', ['id' => Uuid::uuid7()->toString(), 'path' => str_replace('finished', 'extra', $photo), 'position' => 1, 'created_at' => '2026-12-15 10:00:00', 'puzzle_solving_time_id' => $theirs]);
        $database->executeStatement("UPDATE puzzle SET image = 'tests/month-box.png', hide_image_until = NULL");

        /** @var array{covers: list<array{small: string, large: string}>, photos: list<array{small: string, large: string}>} $facts */
        $facts = self::value($browser->request('GET', '/en/my-month/2026-12'), 'facts');
        self::assertSame([2, 2], [count($facts['covers']), count($facts['photos'])], 'the photos of a result saved by the teammate are offered');

        // CrowdSec bans whoever asks for some forty addresses without a static file's ending: .jpg, whatever the file is
        foreach ([...$facts['covers'], ...$facts['photos']] as $picture) {
            self::assertMatchesRegularExpression('~^/en/my-month/picture/small/[\w-]+\.jpg$~', $picture['small']);
            self::assertMatchesRegularExpression('~^/en/my-month/picture/large/[\w-]+\.jpg$~', $picture['large']);
        }

        self::assertSame($facts['photos'], self::value($browser->request('GET', '/en/my-month/2026-12'), 'facts')['photos'], 'the same address every time, or no browser could keep a picture');

        foreach (['/en/my-month/2026-12' => 'puzzles with friends', '/en/my-month/2026-12/card' => '2 puzzles'] as $url => $said) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $page = (string) $browser->getResponse()->getContent();
            self::assertStringContainsStringIgnoringCase($said, $page, 'both pairs are in the month');

            foreach (['Jane Smith', 'player2', PlayerFixture::PLAYER_PRIVATE] as $teammate) {
                self::assertStringNotContainsStringIgnoringCase($teammate, $page, $url);
            }
        }
    }

    public function testHidingSharingAndComingBack(): void
    {
        $browser = $this->browserOn('2027-01-02 12:00');

        foreach (['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'] as $month) {
            $this->solvedOn($month . '-14 10:00:00');
        }

        // Sharing an older month says nothing about the card, nor does a request without the page's token
        $card = self::card($browser);
        self::answer($browser, $card, '/en/my-month/2026-11/shared');
        self::assertResponseStatusCodeSame(204);
        $browser->request('POST', '/en/my-month/2026-12/hidden', ['_token' => 'made up']);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, self::card($browser));

        self::answer($browser, $card, '/en/my-month/2026-12/shared');
        self::assertResponseStatusCodeSame(204);
        self::assertNoTrace($browser, '/en/hub', 'shared: it has done its work');
        self::assertNoTrace($browser, self::PROFILE, 'on both places');

        foreach (['2027-02-02' => '2027-01', '2027-03-02' => '2027-02'] as $day => $month) {
            $this->itIs($day . ' 12:00');
            self::answer($browser, self::card($browser), '/en/my-month/' . $month . '/hidden');
            self::assertNoTrace($browser, '/en/hub', $month . ' hidden');
        }

        // Two hidden after a shared one: it comes again. The third in a row is the last
        $this->itIs('2027-04-02 12:00');
        self::answer($browser, self::card($browser), '/en/my-month/2027-03/hidden');
        // ... and stays the last: the month shared from Statistics all the same is no wish for the card
        self::answer($browser, $card, '/en/my-month/2027-03/shared');
        $this->itIs('2027-05-02 12:00');
        self::assertNoTrace($browser, '/en/hub', 'left in peace');

        $statistics = $browser->request('GET', self::STATISTICS . '?year=2027&month=4');
        self::assertCount(1, $statistics->filter('[data-testid="month-recap-link"]'));
        $browser->submit($statistics->filter('[data-testid="month-card-off"] button')->form());
        self::assertResponseRedirects(self::STATISTICS, 303);
        self::assertCount(1, self::card($browser), 'asked back');
        self::assertCount(0, $browser->request('GET', self::STATISTICS . '?year=2027&month=4')->filter('[data-testid="month-card-off"]'));
    }

    public function testTheEditorAndTheCardsLettersAreGivenWhatTheyDraw(): void
    {
        $browser = $this->browserOn('2027-01-02 12:00');
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE puzzle SET image = CASE WHEN id = :first THEN 'tests/month-box.png' END, image_ratio = 1.4, hide_image_until = NULL", ['first' => PuzzleFixture::PUZZLE_500_01]);
        $picture = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        self::getContainer()->get(Filesystem::class)->write('tests/month-box.png', $picture);
        $this->solvedOn('2026-12-03 10:00:00', 3000);
        $this->solvedOn('2026-12-04 10:00:00', 1600);
        $this->solvedOn('2026-12-04 12:00:00', 4000, PuzzleFixture::PUZZLE_500_02);

        $crawler = $browser->request('GET', '/en/my-month/2026-12');
        self::assertResponseIsSuccessful();
        self::assertSame(['no-store', 'noindex'], [str_contains((string) $browser->getResponse()->headers->get('Cache-Control'), 'no-store') ? 'no-store' : null, $browser->getResponse()->headers->get('X-Robots-Tag')]);
        self::assertSame('December 2026', trim($crawler->filter('h1')->text()));
        self::assertCount(0, $crawler->filter('footer, [data-testid="month-card-hub"]'));
        self::assertSame(self::STATISTICS . '?year=2026&month=12', $crawler->filter('[data-testid="month-recap-fallback"] a')->attr('href'));

        /** @var array{solves: list<array{day: null|int}>, covers: list<array{small: string, solve: int}>, stats: array<string, array{line: string}>, calendar: array{offset: int, days: int, weekdays: list<string>}} $facts */
        $facts = self::value($crawler, 'facts');
        self::assertSame(['3 puzzles', '1500 pieces', '2 h 23 min'], [$facts['stats']['puzzles']['line'], $facts['stats']['pieces']['line'], $facts['stats']['hours']['line']]);
        self::assertSame([3, 4, 4], array_column($facts['solves'], 'day'));
        self::assertSame([0, 1], array_column($facts['covers'], 'solve'), 'a puzzle without a picture is in the numbers alone');
        self::assertSame([1, 31, 7], [$facts['calendar']['offset'], $facts['calendar']['days'], count($facts['calendar']['weekdays'])]);
        // Every count the script may need has its own words
        /** @var array{share: list<string>, save: list<string>, fits: list<string>} $texts */
        $texts = self::value($crawler, 'texts');
        self::assertSame([10, 10, 9, "Share 1\u{a0}page", "Share 10\u{a0}pages"], [count($texts['share']), count($texts['save']), count($texts['fits']), $texts['share'][0] ?? null, $texts['share'][9] ?? null]);

        // The picture from this site, or no browser would let the canvas out again - and only for the one it was given to
        $address = $facts['covers'][0]['small'] ?? '';
        self::assertStringStartsWith('/en/my-month/picture/small/', $address);
        $browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertNotFalse(getimagesizefromstring((string) $browser->getResponse()->getContent()));
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $browser->request('GET', str_replace('/small/', '/small/A', $address));
        self::assertResponseStatusCodeSame(404);

        $card = $browser->request('GET', '/en/my-month/2026-12/card')->filter('turbo-frame#month-recap-card');
        self::assertSame('3 puzzles, 1 personal best', trim($card->filter('.month-card__line')->text()));
        self::assertSame(['DECEMBER', $address], [$card->filter('canvas')->attr('data-word'), $card->filter('canvas')->attr('data-colours')]);
        self::assertStringContainsString('month-box.png', (string) $card->filter('canvas')->attr('data-pictures'));

        // A month without one picture is still a month
        $database->executeStatement('UPDATE puzzle SET image = NULL');
        self::assertSame([], self::value($browser->request('GET', '/en/my-month/2026-12'), 'facts')['covers']);
        self::assertSame('[]', $browser->request('GET', '/en/my-month/2026-12/card')->filter('canvas')->attr('data-pictures'));

        // Somebody else signed in asks for the same picture
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $address);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param class-string $broken
     */
    #[TestWith([MonthRecapAvailability::class])]
    #[TestWith([GetMonthRecapCardAnswers::class])]
    public function testAFailureOfTheRecapNeverTakesThePageWithIt(string $broken): void
    {
        $browser = $this->browserOn('2027-01-02 12:00');
        $this->solvedOn('2026-12-14 10:00:00');
        // Without its dependencies whatever it is asked throws
        self::getContainer()->set($broken, new ReflectionClass($broken)->newInstanceWithoutConstructor());

        self::assertCount(0, self::card($browser));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $browser->getCrawler()->filter('[data-testid="puzzled-entry-hub"]'), 'the rest of the page is there');
        self::assertNoTrace($browser, self::PROFILE, 'the profile without it');
        $statistics = $browser->request('GET', self::STATISTICS . '?year=2026&month=12');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $statistics->filter('[data-testid="month-card-off"]'));
    }

    public function testTheCardCostsThePageTwoShortQuestions(): void
    {
        $browser = $this->browserOn('2027-01-02 12:00');
        $this->solvedOn('2026-12-14 10:00:00');

        foreach (['/en/hub' => 1, self::PROFILE => 0] as $url => $cards) {
            $this->startCountingQueries($browser);
            self::assertCount($cards, $browser->request('GET', $url)->filter('[data-testid^="month-card-"]'));
            $asked = array_values(array_filter(
                $this->executedSql($browser), // The bell asks about its own lines ("Your month is ready")
                static fn (string $sql): bool => str_contains($sql, 'FROM notification') === false && str_contains($sql, 'month_recap_card') || str_contains($sql, "IS DISTINCT FROM 'year') AS result")
            ));
            self::assertCount(2 * $cards, $asked, $url . ': whether it was answered, whether there is a solve');

            if ($cards === 0) {
                continue;
            }

            self::assertStringStartsWith('SELECT EXISTS', $asked[0]);
            self::assertStringStartsWith('SELECT EXISTS', $asked[1], 'the month itself is read in the lazy frame');
        }
    }

    private static function card(KernelBrowser $browser): Crawler
    {
        return $browser->request('GET', '/en/hub')->filter('[data-testid="month-card-hub"]');
    }

    private static function answer(KernelBrowser $browser, Crawler $card, string $url): void
    {
        $browser->request('POST', $url, ['_token' => (string) $card->attr('data-month-card-token-value')]);
    }

    /**
     * @param array<string, string> $server
     */
    private static function assertNoTrace(KernelBrowser $browser, string $url, string $why, array $server = []): void
    {
        $browser->request('GET', $url, server: $server === [] ? ['HTTP_USER_AGENT' => 'Mozilla/5.0'] : $server);
        self::assertResponseIsSuccessful($why);
        // Its addresses; the profile has "My months", which lead to the Calendar
        self::assertStringNotContainsString('/my-month/', (string) $browser->getResponse()->getContent(), $why);
    }

    /**
     * @return array<string, mixed>
     */
    private static function value(Crawler $crawler, string $name): array
    {
        /** @var array<string, mixed> $value */
        $value = json_decode((string) $crawler->filter('.mre')->attr("data-month-recap-{$name}-value"), true, flags: JSON_THROW_ON_ERROR);

        return $value;
    }
}
