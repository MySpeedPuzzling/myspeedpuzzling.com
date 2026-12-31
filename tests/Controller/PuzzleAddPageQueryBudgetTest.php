<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\EventDetailFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The add-time page costs what it cost before series became one entry in the "Competition / event" picker
 * (docs/features/events-page/high-frequency-series.md "The 97 % path"): measured on the foundation commit before the
 * picker changed and pinned exactly - a higher number is a bug to explain, not a new number. The picker is one
 * statement, the preview is fetched only once a series is chosen. The second request is counted.
 *
 * +1 everywhere since the brand list is cached (GetManufacturers::allIncludingUnapproved(), GetManufacturersCacheTest):
 * its fingerprint statement. The test pool lives in memory and the browser reboots the kernel per request, so every
 * request here is a miss (fingerprint + list); in production the second request is the fingerprint alone.
 *
 * Lower since the brand and "Competition / event" lists are fetched by the page after it has drawn
 * (AddFormPickerListsTest): a form without a chosen brand reads no brand list (-2: fingerprint + list) and a form
 * without a chosen event no event list (-1). A puzzle given still reads the brand list for its one option (the
 * fingerprint alone in production), a deep link's event still reads the event list for its one option.
 *
 * -1 since a player without a membership (PLAYER_REGULAR) is offered the main collection only: their own collections are
 * not read. A member still reads them.
 *
 * +1 with a puzzle given since the form asks for the photo of a box nobody has sent yet: one yes or no (IsBoxPhotoMissing).
 *
 * +1 after a stopwatch only: who solved with the player, by the stopwatch's index (GetStopwatchPeople). Read whatever
 * STOPWATCH_TOGETHER says: a list that exists is always in the form.
 */
final class PuzzleAddPageQueryBudgetTest extends WebTestCase
{
    use QueryCountAssertions;

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function providePages(): iterable
    {
        // Measured on the foundation commit 387125b6 (2026-10-09) - the picker changed after that, the numbers did not;
        // + 1 since 2026-12-11: the Puzzled 2026 menu row's solve check (PuzzledStoryAvailability, every signed-in page)
        yield 'add time' => ['/en/puzzle-add', 4];
        yield 'add time of a puzzle' => ['/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01, 10];
        yield 'add time, relax' => ['/en/puzzle-add?mode=relax', 4];
        yield 'add time, collection' => ['/en/puzzle-add?mode=collection', 4];
        yield 'stopwatch finish' => ['/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED, 12];
        // The deep link's one statement (visibility, and whether it is an edition)
        yield 'add time from a one-time event page' => ['/en/puzzle-add?competition=' . EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, 6];
        yield 'add time from an edition page' => ['/en/puzzle-add?competition=' . EventsPageFixture::EDITION_SPRINT_SEASON, 6];
        // New with series picks (P27, the series page's "Add my time"): the series' visibility statement, like the above
        yield 'add time from a series page' => ['/en/puzzle-add?series=' . EventsPageFixture::SERIES_HARBOR_NIGHTS, 6];
    }

    #[DataProvider('providePages')]
    public function testThePageCost(string $url, int $statements): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertSame($statements, $this->measure($browser, $url), $url);
    }

    /**
     * A box that has its picture costs no more than one that is asked for
     */
    public function testAPuzzleWithAPictureOfItsBoxCostsTheSame(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = self::getContainer()->get(Connection::class);
        // A picture of the box is shown only beside a main one
        $database->update('puzzle', ['image' => 'main.jpg'], ['id' => PuzzleFixture::PUZZLE_500_01]);
        $url = '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01;
        $asked = $this->measure($browser, $url);
        self::assertSame('true', $this->isBoxAskedFor($browser));

        PuzzlePictureSeeding::picture($database, PuzzleFixture::PUZZLE_500_01, 'box.jpg');
        self::assertSame($asked, $this->measure($browser, $url));
        self::assertSame('false', $this->isBoxAskedFor($browser));
    }

    /**
     * docs/features/events-page/high-frequency-series.md "Performance": a save with a series pick costs at most three
     * statements more than one with a one-time event (the series, the match, the edition); an explicitly picked edition
     * at most one more (its validation)
     */
    public function testASaveCostsAtMostThreeMoreForASeriesPickAndOneMoreForAnEdition(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());
        $today = self::getContainer()->get(ClockInterface::class)->now();

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $matched = $scenario->edition($seriesId, 'Jam No. 154', $today->modify('-2 days')->format('Y-m-d'));
        $explicit = $scenario->edition($seriesId, 'Jam No. 140', $today->modify('-40 days')->format('Y-m-d'));

        [$oneTime] = $this->measureSave($browser, EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, $today->modify('-30 days'), '11');
        [$seriesPick, $seriesTimeId] = $this->measureSave($browser, 'series:' . $seriesId, $today->modify('-2 days'), '12');
        [$edition, $editionTimeId] = $this->measureSave($browser, 'edition:' . $explicit, $today->modify('-40 days'), '13');

        // What was measured: a matched series pick (its edition loaded) and an explicit edition
        self::assertSame($matched, $scenario->link($seriesTimeId)['competition_id']);
        self::assertSame($seriesId, $scenario->link($seriesTimeId)['competition_series_id']);
        self::assertSame($explicit, $scenario->link($editionTimeId)['competition_id']);

        self::assertLessThanOrEqual($oneTime + 3, $seriesPick, 'series pick');
        self::assertLessThanOrEqual($oneTime + 1, $edition, 'explicit edition');
    }

    /**
     * A finished save where the unfinished switch is offered but the round's limit is not known (unfinished-results-plan.md
     * "Typed time limit"): no round for the puzzle at the event, or a round without a limit. Costs the same as a finished
     * save at a round with a limit, or at most two statements more (the puzzle's existence and its piece count for the
     * switch's state) - pinned so the add form's finished path never grows unnoticed
     */
    public function testAFinishedSaveWhereTheLimitIsUnknownCostsAtMostTwoMore(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $today = self::getContainer()->get(ClockInterface::class)->now();

        [$limited] = $this->measureSave($browser, CompetitionFixture::COMPETITION_WJPC_2024, $today->modify('-3 days'), '11', PuzzleFixture::PUZZLE_500_02);
        [$noRound, $noRoundTimeId] = $this->measureSave($browser, CompetitionFixture::COMPETITION_WJPC_2024, $today->modify('-4 days'), '12', PuzzleFixture::PUZZLE_500_05);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET minutes_limit = NULL WHERE id = :id', ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        [$noLimit] = $this->measureSave($browser, CompetitionFixture::COMPETITION_WJPC_2024, $today->modify('-5 days'), '13', PuzzleFixture::PUZZLE_500_02);

        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne('SELECT pieces_placed FROM puzzle_solving_time WHERE id = :id', ['id' => $noRoundTimeId]));
        self::assertLessThanOrEqual($limited + 2, $noRound, 'no round for the puzzle');
        self::assertLessThanOrEqual($limited + 2, $noLimit, 'a round without a limit');
    }

    /**
     * @return array{int, string} the statements of the save and the saved time's id
     */
    private function measureSave(KernelBrowser $browser, string $competition, DateTimeImmutable $day, string $minutes, string $puzzleId = PuzzleFixture::PUZZLE_500_01): array
    {
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $token = $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value');
        self::assertNotNull($token);
        $timeId = Uuid::uuid7()->toString();

        $this->startCountingQueries($browser);
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => [
                '_token' => $token,
                'mode' => 'speed_puzzling',
                'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                'puzzle' => $puzzleId,
                'timeHours' => '1',
                'timeMinutes' => $minutes,
                'timeSeconds' => '0',
                'finishedAt' => $day->format('d.m.Y'),
                'competition' => $competition,
                'collection' => '__system_collection__',
            ],
            'time_id' => $timeId,
        ]);
        self::assertResponseRedirects('/en/time-added/' . $timeId);

        return [$this->queryCount($browser), $timeId];
    }

    /**
     * @phpstan-impure
     */
    private function isBoxAskedFor(KernelBrowser $browser): null|string
    {
        return $browser->getCrawler()->filter('[data-testid="result-box-photo"]')->attr('data-box-photo-asked-value');
    }

    private function measure(KernelBrowser $browser, string $url): int
    {
        $browser->request('GET', $url);
        $this->startCountingQueries($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->queryCount($browser);
    }
}
