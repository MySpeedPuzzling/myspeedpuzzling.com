<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventDetailFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class PuzzleAddControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirected(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle-add');

        $this->assertResponseRedirects();
    }

    /**
     * @return iterable<string, array{string, null|string, string}>
     */
    public static function playersDays(): iterable
    {
        yield 'Los Angeles in the evening' => ['2026-10-15 03:30:00', 'America/Los_Angeles', '14.10.2026'];
        yield 'Auckland in the morning' => ['2026-10-14 20:00:00', 'Pacific/Auckland', '15.10.2026'];
        yield 'no zone known' => ['2026-10-15 03:30:00', null, '15.10.2026'];
    }

    /**
     * docs/features/player-timezone.md "The day a new result starts with"
     */
    #[DataProvider('playersDays')]
    public function testAFreshFormStartsWithThePlayersToday(string $now, null|string $timezone, string $day): void
    {
        $browser = self::createClient();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable($now, new DateTimeZone('UTC'))));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET timezone = :zone WHERE id = :id', ['zone' => $timezone, 'id' => PlayerFixture::PLAYER_REGULAR]);

        $field = $browser->request('GET', '/en/puzzle-add')->filter('input[name="puzzle_add_form[finishedAt]"]');

        self::assertSame($day, $field->attr('value'));
        // The device's own today may still replace it
        self::assertSame($day, $field->attr('data-starts-today'));
    }

    public function testAFormSentAndRefusedKeepsItsDay(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $form = $browser->request('GET', '/en/puzzle-add')->filter('form[name="puzzle_add_form"]')->form();
        $form['puzzle_add_form[finishedAt]'] = '03.10.2026';

        $field = $browser->submit($form)->filter('input[name="puzzle_add_form[finishedAt]"]');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('03.10.2026', $field->attr('value'));
        self::assertNull($field->attr('data-starts-today'));
    }

    public function testLoggedInUserCanAccessForm(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzle-add');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form[name="puzzle_add_form"]');
    }

    /**
     * The quiet "Scan the barcode…" line under a new puzzle's empty EAN field - CSS shows it while the field is empty,
     * which needs the input's blank placeholder (docs/features/puzzles-needing-improvement.md)
     */
    public function testANewPuzzlesEmptyEanFieldEncouragesScanning(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');

        $this->assertResponseIsSuccessful();
        $field = $crawler->filter('.ean-nudge-field');
        self::assertCount(1, $field);
        self::assertSame(' ', $field->filter('input[data-time-form-autocomplete-target="eanInput"]')->attr('placeholder'));
        self::assertStringContainsString('Scan the barcode', $field->filter('[data-testid="ean-nudge"]')->text());
    }

    /**
     * Regression (2026-11-07..09): without an explicit action the form posted to whatever the address bar said - the
     * page before (hub, puzzle page) when it lagged behind - got a 200 Turbo dropped, and Save did nothing
     */
    public function testFormPostsToTheUrlItWasRenderedFor(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01 . '?mode=relax');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01 . '?mode=relax',
            $crawler->filter('form[name="puzzle_add_form"]')->attr('action'),
        );
    }

    /**
     * @return array<string, array{null|string}>
     */
    public static function provideInvalidPuzzleValues(): array
    {
        return [
            // A disabled input on the client is excluded from the submit entirely
            'puzzle field missing from request' => [null],
            'puzzle field empty' => [''],
        ];
    }

    /**
     * Regression test: submitting without a puzzle must produce a validation
     * error, not a TypeError when constructing the AddPuzzleSolvingTime message.
     */
    #[DataProvider('provideInvalidPuzzleValues')]
    public function testSubmitWithoutPuzzleShowsValidationError(null|string $puzzle): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value');
        self::assertNotNull($csrfToken);

        $formData = [
            '_token' => $csrfToken,
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'timeHours' => '1',
            'timeMinutes' => '7',
            'timeSeconds' => '0',
            'finishedAt' => '12.07.2026',
            'collection' => '__system_collection__',
        ];

        if ($puzzle !== null) {
            $formData['puzzle'] = $puzzle;
        }

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $formData,
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('form[name="puzzle_add_form"]', 'This field is required!');
    }

    /**
     * docs/features/events-page/high-frequency-series.md "The default list": one-time events and series, one option
     * each - no edition baked into the page (H12 scenario 1: one-time events as before)
     */
    public function testCompetitionPickerOffersOneTimeEventsAndSeriesButNoEditions(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        // Nothing chosen yet: the page carries no option, the list is fetched after it has drawn
        $embedded = json_decode($this->tomSelectOptions($crawler), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($embedded);
        self::assertSame([], $embedded['options']);
        $tomSelectOptions = $this->offeredCompetitions($browser, $crawler);

        self::assertStringContainsString('"series:' . EventsPageFixture::SERIES_HARBOR_NIGHTS . '"', $tomSelectOptions);
        self::assertStringContainsString(EventsPageFixture::SERIES_HARBOR_NIGHTS_NAME, $tomSelectOptions);
        self::assertStringNotContainsString(EventsPageFixture::EDITION_HARBOR_1, $tomSelectOptions);
        self::assertStringNotContainsString('edition:', $tomSelectOptions);
        self::assertStringContainsString('"' . EventDetailFixture::COMPETITION_HILLTOP_WEEKEND . '"', $tomSelectOptions);
        self::assertStringNotContainsString(CompetitionFixture::COMPETITION_UNAPPROVED, $tomSelectOptions);
        self::assertStringNotContainsString(CompetitionSeriesFixture::EDITION_UNAPPROVED_1, $tomSelectOptions);
        self::assertStringNotContainsString(CompetitionSeriesFixture::SERIES_UNAPPROVED, $tomSelectOptions);
        // S1 and the preview are wired, the old "pick the specific edition" hint is gone (P31)
        self::assertCount(1, $crawler->filter('[data-competition-picker-editions-url-value="/en/competition-picker/editions"]'));
        self::assertCount(1, $crawler->filter('[data-series-edition-preview-url-value="/en/competition-picker/series-preview"]'));
        self::assertStringNotContainsString('pick the specific edition', (string) $browser->getResponse()->getContent());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideVisibleCompetitionIds(): array
    {
        return [
            'live standalone competition' => [CompetitionFixture::COMPETITION_RECURRING_ONLINE, CompetitionFixture::COMPETITION_RECURRING_ONLINE],
            // An edition page's "Add a solve" stays an explicit edition
            'edition of an approved series' => [EventsPageFixture::EDITION_SPRINT_SEASON, 'edition:' . EventsPageFixture::EDITION_SPRINT_SEASON],
        ];
    }

    #[DataProvider('provideVisibleCompetitionIds')]
    public function testCompetitionQueryParamPrefillsVisibleCompetition(string $competitionId, string $expectedValue): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add?competition=' . $competitionId);
        $this->assertResponseIsSuccessful();

        self::assertSame(
            $expectedValue,
            $crawler->filter('input[name="puzzle_add_form[competition]"]')->attr('value'),
        );
        // The picker offers what it pre-selects - an edition too, though no edition is in the default list
        self::assertStringContainsString('"' . $expectedValue . '"', $this->tomSelectOptions($crawler));
        self::assertFalse(
            $this->isCompetitionSectionHidden($crawler),
            'The competition section must be expanded when the deep link pre-selects an event',
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideNonVisibleCompetitionQueryValues(): array
    {
        return [
            'unapproved standalone competition' => [CompetitionFixture::COMPETITION_UNAPPROVED],
            'edition of an unapproved series' => [CompetitionSeriesFixture::EDITION_UNAPPROVED_1],
            'not a uuid' => ['not-a-uuid'],
            'unknown uuid' => ['019999aa-0000-7000-8000-000000000000'],
        ];
    }

    #[DataProvider('provideNonVisibleCompetitionQueryValues')]
    public function testCompetitionQueryParamIgnoresNonVisible(string $queryValue): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add?competition=' . $queryValue);
        $this->assertResponseIsSuccessful();

        self::assertSame('', (string) $crawler->filter('input[name="puzzle_add_form[competition]"]')->attr('value'));
        self::assertTrue($this->isCompetitionSectionHidden($crawler));
    }

    public function testCompetitionQueryParamIgnoredInRelaxMode(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add?mode=relax&competition=' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);
        $this->assertResponseIsSuccessful();

        self::assertSame('', (string) $crawler->filter('input[name="puzzle_add_form[competition]"]')->attr('value'));
        self::assertTrue($this->isCompetitionSectionHidden($crawler));
    }

    public function testSubmitWithNotSelectableCompetitionIsRejected(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->validSpeedPuzzlingSubmission($browser, CompetitionFixture::COMPETITION_UNAPPROVED),
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('form[name="puzzle_add_form"]', "This competition or event can't be selected");
        self::assertSame($timesBefore, $this->countPlayerTimes($database));
    }

    /**
     * An empty co-puzzler row used to fall through to a 200 re-render of a valid form, which Turbo Drive
     * discards - production logged visitors clicking save six times in a row with nothing happening. The picker
     * cannot send one, a tab still open with the old rows (gone since 2026-12-27) can: refused, what was typed stays.
     */
    public function testEmptyCoPuzzlerIsRejectedWithVisibleError(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $submission = $this->validSpeedPuzzlingSubmission($browser, CompetitionSeriesFixture::EDITION_EJJ_68);
        $crawler = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
            'group_players' => ['#ADMIN', '', 'Babička Marie'],
        ], [], [
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('form[name="puzzle_add_form"]', 'One of the puzzlers is empty');
        self::assertSame(
            ['#ADMIN', 'Babička Marie'],
            $crawler->filter('input[name="group_players[]"]')->each(static fn(Crawler $input): null|string => $input->attr('value')),
        );
        self::assertSame($submission['timeMinutes'], $crawler->filter('input[name="puzzle_add_form[timeMinutes]"]')->attr('value'));
        self::assertSame($timesBefore, $this->countPlayerTimes($database));
    }

    public function testEmptyCoPuzzlerDoesNotBlockAddingToCollection(): void
    {
        // Collection mode hides the co-puzzler section, but its inputs are still posted
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $submission = $this->validSpeedPuzzlingSubmission($browser, CompetitionSeriesFixture::EDITION_EJJ_68);
        $submission['mode'] = 'collection';
        $submission['puzzle'] = PuzzleFixture::PUZZLE_1000_05;

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
            'group_players' => [''],
        ]);

        $this->assertResponseRedirects();
    }

    public function testRelaxEntryCanBeMarkedUnboxed(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $submission = $this->validSpeedPuzzlingSubmission($browser, '');
        $submission['mode'] = 'relax';
        $submission['puzzle'] = PuzzleFixture::PUZZLE_1000_05;
        $submission['unboxed'] = '1';
        unset($submission['timeHours'], $submission['timeMinutes'], $submission['timeSeconds'], $submission['competition']);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
        ]);

        $this->assertResponseRedirects();
        $location = $browser->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringStartsWith('/en/tracking-added/', $location);

        $trackingId = substr($location, strlen('/en/tracking-added/'));
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT seconds_to_solve, unboxed FROM puzzle_solving_time WHERE id = :id',
            ['id' => $trackingId],
        );

        self::assertIsArray($row);
        self::assertNull($row['seconds_to_solve']);
        self::assertTrue($row['unboxed']);

        // Where it was added from, beside the result (ResultEntrySubscriber)
        self::assertSame(
            ['player_id' => PlayerFixture::PLAYER_REGULAR, 'device' => 'web_computer'],
            self::getContainer()->get(Connection::class)->fetchAssociative('SELECT player_id, device FROM result_entry WHERE result_id = :id', ['id' => $trackingId]),
        );

        // The page it leads to is only for the people of the result
        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.rp-next');
    }

    public function testSubmitLinksTheTimeToASeriesEdition(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->validSpeedPuzzlingSubmission($browser, CompetitionSeriesFixture::EDITION_EJJ_68),
        ]);

        $this->assertResponseRedirects();
        $location = $browser->getResponse()->headers->get('Location');
        self::assertNotNull($location);
        self::assertStringStartsWith('/en/time-added/', $location);

        self::assertSame($timesBefore + 1, $this->countPlayerTimes($database));

        $timeId = substr($location, strlen('/en/time-added/'));
        self::assertSame(
            CompetitionSeriesFixture::EDITION_EJJ_68,
            $database->fetchOne('SELECT competition_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]),
        );
    }

    public function testResentFormLandsOnTheSavedResultInsteadOfSavingItAgain(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $timeId = $crawler->filter('input[name="time_id"]')->attr('value');
        self::assertNotNull($timeId);
        self::assertNotNull($crawler->filter('input[name="new_puzzle_id"]')->attr('value'));

        $submission = $this->submissionOf($crawler);

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);

        // The answer got lost, the player taps save again
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);

        $browser->followRedirect();
        $this->assertSelectorTextContains('body', 'This result was already saved');

        self::assertSame($timesBefore + 1, $this->countPlayerTimes($database));
        self::assertSame('resend_caught', $database->fetchOne(
            'SELECT kind FROM result_duplicate_prevention WHERE time_id = :timeId AND player_id = :playerId',
            ['timeId' => $timeId, 'playerId' => PlayerFixture::PLAYER_REGULAR],
        ));
        self::assertSame('form', $database->fetchOne('SELECT created_via FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
    }

    public function testAResentFormWithAnotherTimeIsANewResult(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $timeId = $crawler->filter('input[name="time_id"]')->attr('value');
        self::assertNotNull($timeId);

        $submission = $this->submissionOf($crawler);

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);

        // Back to the form, the time corrected, saved again: not the same result, so not swallowed as a resend
        $submission['timeSeconds'] = '14';
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, 'time_id' => $timeId]);

        $this->assertResponseRedirects();
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/en/time-added/', $location);
        self::assertNotSame('/en/time-added/' . $timeId, $location);

        self::assertSame($timesBefore + 2, $this->countPlayerTimes($database));
        self::assertSame(2473, $database->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertSame(2474, $database->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => substr($location, strlen('/en/time-added/'))]));
    }

    /**
     * Brands reuse codes: a new puzzle may carry a code the catalogue has on another puzzle, with a result or straight
     * into the collection
     */
    #[DataProvider('provideModesOfANewPuzzle')]
    public function testANewPuzzleMayCarryACodeOfAnotherPuzzle(string $mode): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $ids = [
            'time_id' => $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
        $submission = ['mode' => $mode, 'puzzle' => 'Dunster, Somerset', 'puzzlePiecesCount' => '500', 'puzzleEans' => [PuzzleFixture::EAN_SHARED_4000_5000]] + $this->submissionOf($crawler);

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        self::assertSame([], $browser->getCrawler()->filter('.invalid-feedback')->each(static fn (Crawler $error): string => $error->text()));
        $this->assertResponseRedirects();
        self::assertSame(PuzzleFixture::EAN_SHARED_4000_5000, $database->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => $ids['new_puzzle_id']]));
        self::assertSame(3, $database->fetchOne('SELECT COUNT(*) FROM puzzle WHERE ean = :ean', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]));

        // It is public from now on, before any moderator looked - the words after saving say so
        $said = $browser->followRedirect()->filter('[data-flash="info"]')->each(static fn (Crawler $message): string => $message->text());
        self::assertCount(1, $said);
        self::assertStringContainsString('Everybody sees your new puzzle now. A moderator will check it.', $said[0]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', '/en/puzzle/' . $ids['new_puzzle_id']);
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideModesOfANewPuzzle(): iterable
    {
        yield 'a result' => ['speed_puzzling'];
        yield 'the collection' => ['collection'];
    }

    /**
     * The browser refuses an empty brand before the form is sent; a form sent past it made a brand without a name
     */
    #[DataProvider('provideNewPuzzlesWithoutABrand')]
    public function testANewPuzzleWithoutABrandIsRefusedAtTheBrand(string $mode, null|string $brand): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = self::getContainer()->get(Connection::class);
        $brands = $database->fetchOne('SELECT COUNT(*) FROM manufacturer');

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        self::assertCount(0, $crawler->filter('form[data-controller~="refused-field"]'), 'only an answer with a mistake needs the script');
        $submission = ['mode' => $mode, 'puzzle' => 'Lighthouse at Dusk', 'puzzlePiecesCount' => '500'] + $this->submissionOf($crawler);
        unset($submission['brand']);

        if ($brand !== null) {
            $submission['brand'] = $brand;
        }

        $crawler = $browser->request(
            'POST',
            '/en/puzzle-add',
            ['puzzle_add_form' => $submission, 'new_puzzle_id' => $newPuzzleId],
            ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]],
        );

        $this->assertResponseStatusCodeSame(422);
        self::assertSame('This field is required!', $crawler->filter('#puzzle_add_form_brand_error1')->text());
        self::assertCount(1, $crawler->filter('[id^="puzzle_add_form_"].invalid-feedback'));
        // The mark goes once its field holds something else (refused_field_controller.js), so it stands in a field
        self::assertCount(1, $crawler->filter('form[data-controller~="refused-field"][data-refused-field-compares-value="true"] .field #puzzle_add_form_brand_error1'));
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
        self::assertSame($brands, $database->fetchOne('SELECT COUNT(*) FROM manufacturer'));
    }

    public function testATypedBrandAndPuzzleLongerThanTheirColumnsAreRefusedAtTheirFields(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $long = str_repeat('é', 256);
        $submission = ['mode' => 'collection', 'brand' => $long, 'puzzle' => $long, 'puzzlePiecesCount' => '500'] + $this->submissionOf($crawler);

        $crawler = $browser->request(
            'POST',
            '/en/puzzle-add',
            ['puzzle_add_form' => $submission, 'new_puzzle_id' => $newPuzzleId],
            ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]],
        );

        self::assertResponseStatusCodeSame(422);

        foreach (['brand', 'puzzle'] as $field) {
            self::assertSame('A name can be at most 255 characters long.', $crawler->filter('#puzzle_add_form_' . $field . '_error1')->text());
            self::assertSame($long, $crawler->filter('#puzzle_add_form_' . $field)->attr('value'));
        }
    }

    /**
     * @return iterable<string, array{string, null|string}>
     */
    public static function provideNewPuzzlesWithoutABrand(): iterable
    {
        yield 'speed puzzling, empty' => ['speed_puzzling', ''];
        yield 'relax, only spaces' => ['relax', '   '];
        yield 'collection, field missing' => ['collection', null];
    }

    /**
     * The form says so under the photo of the box ("A photo of the finished puzzle is enough too."), in Speed and Relax
     */
    #[DataProvider('provideModesWithTheFinishedPhotoOnly')]
    public function testThePhotoOfTheFinishedPuzzleIsEnoughForANewPuzzleOfAResult(string $mode, bool $isEnough): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        self::assertSame('A photo of the finished puzzle is enough too.', $crawler->filter('.result-form-either')->text());
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $submission = ['mode' => $mode, 'brand' => 'Ravensburger', 'puzzle' => 'Lighthouse at Noon', 'puzzlePiecesCount' => '500'] + $this->submissionOf($crawler);

        $crawler = $browser->request(
            'POST',
            '/en/puzzle-add',
            ['puzzle_add_form' => $submission, 'new_puzzle_id' => $newPuzzleId],
            ['puzzle_add_form' => ['finishedPuzzlesPhoto' => $this->boxPhoto()]],
        );

        if ($isEnough) {
            $this->assertResponseRedirects();
            $image = self::getContainer()->get(Connection::class)->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]);
            self::assertIsString($image, 'The puzzle got its picture from the finished photo');
        } else {
            $this->assertResponseStatusCodeSame(422);
            self::assertCount(1, $crawler->filter('#puzzle_add_form_puzzlePhoto_error1'));
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideModesWithTheFinishedPhotoOnly(): iterable
    {
        yield 'speed puzzling' => ['speed_puzzling', true];
        yield 'relax' => ['relax', true];
        yield 'the collection asks for the box' => ['collection', false];
    }

    public function testAKnownPuzzleIsSavedWithoutItsBrand(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => ['brand' => ''] + $this->submissionOf($crawler)]);

        $this->assertResponseRedirects();
    }

    public function testANewPuzzleCanBeCorrectedAfterItsResultWasRefused(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $timeId = $crawler->filter('input[name="time_id"]')->attr('value');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        self::assertNotNull($timeId);
        self::assertNotNull($newPuzzleId);

        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'Mistyped Pieces Puzzle';
        // 500 meant: 41:13 for 5000 pieces is more than 100 pieces per minute
        $submission['puzzlePiecesCount'] = '5000';
        $ids = ['time_id' => $timeId, 'new_puzzle_id' => $newPuzzleId];

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseStatusCodeSame(422);
        // The puzzle went in before the result was refused - the form still shows it as typed, its fields open
        self::assertSame(5000, $database->fetchOne('SELECT pieces_count FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
        self::assertSame($newPuzzleId, $crawler->filter('input[name="new_puzzle_id"]')->attr('value'));
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[data-time-form-autocomplete-target="newPuzzle"]')->attr('class'));

        $submission['puzzlePiecesCount'] = '500';
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseRedirects('/en/time-added/' . $timeId);
        self::assertSame(500, $database->fetchOne('SELECT pieces_count FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
        self::assertSame($newPuzzleId, $database->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        self::assertSame(1, $database->fetchOne("SELECT COUNT(*) FROM puzzle WHERE name = 'Mistyped Pieces Puzzle'"));
    }

    /**
     * Player report 2026-11-12: a new puzzle typed in Speed puzzling without a time is refused (422); switching to
     * "Puzzle to collection" and saving again must add it to the collection - and the re-rendered form must open in the
     * mode that was sent, never jump back to Speed puzzling.
     */
    public function testANewPuzzleRefusedForAMissingTimeCanBeAddedToTheCollectionInstead(): void
    {
        $browser = self::createClient();
        // The kept box photo lives in the in-memory storage of this kernel
        $browser->disableReboot();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $newPuzzleId];

        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'Forgotten Mode Puzzle';
        $submission['puzzlePiecesCount'] = '500';
        $submission['timeHours'] = '';
        $submission['timeMinutes'] = '';
        $submission['timeSeconds'] = '';

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseStatusCodeSame(422);
        self::assertFalse($database->fetchOne('SELECT 1 FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]), 'nothing is saved');
        self::assertSame('speed_puzzling', $crawler->filter('input[name="form-mode"][checked]')->attr('value'));
        // The box photo travels on as a token, the browser sends no file again
        $photoToken = $crawler->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value');
        self::assertNotNull($photoToken);

        $submission['_token'] = (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value');
        $submission['mode'] = 'collection';

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids, 'photo_stash' => ['puzzlePhoto' => $photoToken]]);

        $this->assertResponseRedirects();
        self::assertSame('Forgotten Mode Puzzle', $database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
        self::assertSame($timesBefore, $this->countPlayerTimes($database), 'no result saved');
    }

    /**
     * The rest of that report: a member with collections of their own picks none, so the collection submit is refused
     * too - its form must open in "Puzzle to collection", where the missing collection's error shows, not in Speed
     * puzzling, which hid the error with the collection section and looked like nothing happened.
     */
    public function testARefusedCollectionSubmitOpensInTheCollectionMode(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $crawler->filter('input[name="new_puzzle_id"]')->attr('value')];

        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = PuzzleFixture::PUZZLE_1000_05;
        $submission['timeMinutes'] = '';
        $submission['timeSeconds'] = '';
        $submission['collection'] = '';

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame('speed_puzzling', $crawler->filter('input[name="form-mode"][checked]')->attr('value'));

        $submission['mode'] = 'collection';
        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame('collection', $crawler->filter('input[name="form-mode"][checked]')->attr('value'));
        self::assertSame('collection', $crawler->filter('[data-controller="puzzle-add-form"]')->attr('data-puzzle-add-form-mode-value'));
        self::assertSame('collection', $crawler->filter('select[name="puzzle_add_form[mode]"] option[selected]')->attr('value'));
        self::assertCount(1, $crawler->filter('#puzzle_add_form_collection_error1'));
    }

    /**
     * PLAYER_REGULAR has two collections of their own and no membership: the form offers the main one, locked, with the
     * way to the membership.
     */
    public function testWithoutAMembershipTheFormOffersTheMainCollectionOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add?mode=collection&collection=' . CollectionFixture::COLLECTION_FAVORITES);

        self::assertResponseIsSuccessful();
        $section = $crawler->filter('[data-puzzle-add-form-target="collectionSection"]');
        self::assertSame('Puzzle Collection', $section->filter('input#puzzle_add_form_collection[disabled]')->attr('value'));
        self::assertCount(1, $section->filter('[data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(1, $crawler->filter('#membersExclusiveModal'));
        self::assertSame([Collection::SYSTEM_ID], $crawler->filter('[name="puzzle_add_form[collection]"]')->extract(['value']));
        self::assertCount(0, $crawler->filter('[name="puzzle_add_form[collectionVisibility]"], [name="puzzle_add_form[collectionDescription]"]'), 'the fields of a new collection are nowhere, not at the end of the form either');
        self::assertCount(1, $section->filter('[name="puzzle_add_form[collectionComment]"]'));
        self::assertStringNotContainsString('Completed Favorites', $crawler->filter('form[name="puzzle_add_form"]')->html());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/puzzle-add?mode=collection&collection=' . CollectionFixture::COLLECTION_PUBLIC);

        self::assertCount(0, $crawler->filter('input#puzzle_add_form_collection[disabled]'), 'control: a member picks');
        self::assertSame(CollectionFixture::COLLECTION_PUBLIC, $crawler->filter('[name="puzzle_add_form[collection]"]')->attr('value'));
        self::assertSame('private', $crawler->filter('[name="puzzle_add_form[collectionVisibility]"] option[selected]')->attr('value'));
        self::assertNotContains('', $crawler->filter('[name="puzzle_add_form[collectionVisibility]"] option')->extract(['value']), 'no empty line before the answers');
        self::assertCount(0, $crawler->filter('label[for="puzzle_add_form_collectionVisibility"] .field-optional'), 'an answer is chosen already');
        self::assertCount(1, $crawler->filter('label[for="puzzle_add_form_collectionDescription"] .field-optional'), 'control');
        self::assertCount(1, $crawler->filter('[data-puzzle-add-form-target="newCollectionFields"]'));
    }

    /** The list has no empty answer, a page opened before that still sends one */
    public function testANewCollectionWithoutAnAnswerIsForItsOwnerOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/puzzle-add?mode=collection');
        $submission = [
            ...$this->submissionOf($crawler),
            'mode' => 'collection',
            'collection' => 'Puzzles from the attic',
            'collectionVisibility' => '',
        ];

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
            'time_id' => $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ]);

        self::assertResponseRedirects();
        self::assertSame('private', self::getContainer()->get(Connection::class)->fetchOne("SELECT visibility FROM collection WHERE name = 'Puzzles from the attic'"));
    }

    /**
     * A page opened before the membership ended still sends the collection picked there. It is refused with everything
     * filled in kept, and saving once more puts the puzzle into the main collection.
     */
    #[DataProvider('provideCollectionsOfMembers')]
    public function testWithoutAMembershipAnotherCollectionIsRefusedAndNothingIsLost(string $collection): void
    {
        $browser = self::createClient();
        // The kept box photo lives in the in-memory storage of this kernel
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $ownBefore = $this->collectionsOfThePlayer($database);
        self::assertNotSame([], $ownBefore);

        $crawler = $browser->request('GET', '/en/puzzle-add?mode=collection');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $newPuzzleId];

        $submission = $this->submissionOf($crawler);
        $submission['mode'] = 'collection';
        $submission['puzzle'] = 'Puzzle For My Favorites';
        $submission['puzzlePiecesCount'] = '500';
        $submission['collection'] = $collection;
        $submission['collectionComment'] = 'From my grandmother';

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($database->fetchOne('SELECT 1 FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]), 'nothing is saved');
        self::assertSame($ownBefore, $this->collectionsOfThePlayer($database));

        // Said where it can be seen: the way to the first mistake leads to the locked field, the words stand right under it
        self::assertSame('collection', $crawler->filter('[data-controller="puzzle-add-form"]')->attr('data-puzzle-add-form-mode-value'));
        self::assertSame('#puzzle_add_form_collection', $crawler->filter('.form-end-wrong a')->attr('href'));
        self::assertStringContainsString('save again and the puzzle goes to "Puzzle Collection"', $crawler->filter('.field:has(> .input-group > input#puzzle_add_form_collection[disabled]) > #puzzle_add_form_collection_error1')->text());

        // Everything filled in is still there, the photo too, and the main collection is what the form sends next
        self::assertSame('Puzzle For My Favorites', $crawler->filter('[name="puzzle_add_form[puzzle]"]')->attr('value'));
        self::assertSame('From my grandmother', $crawler->filter('[name="puzzle_add_form[collectionComment]"]')->text());
        $photoToken = $crawler->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value');
        self::assertNotNull($photoToken);

        $submission['_token'] = (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value');
        $submission['collection'] = (string) $crawler->filter('[name="puzzle_add_form[collection]"]')->attr('value');
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids, 'photo_stash' => ['puzzlePhoto' => $photoToken]]);

        self::assertResponseRedirects('/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR);
        self::assertSame(
            [['collection_id' => null, 'comment' => 'From my grandmother']],
            $database->fetchAllAssociative('SELECT collection_id, comment FROM collection_item WHERE puzzle_id = :id', ['id' => $newPuzzleId]),
        );
        self::assertSame($ownBefore, $this->collectionsOfThePlayer($database), 'the player keeps every collection and every puzzle in it');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCollectionsOfMembers(): iterable
    {
        yield 'a collection of their own' => [CollectionFixture::COLLECTION_FAVORITES];
        yield 'a new one' => ['Brand New Shelf'];
        yield 'none, from a page that let them clear it' => [''];
    }

    /**
     * Only "Puzzle to collection" asks: the same old page saves a result as before.
     */
    public function testWithoutAMembershipAResultIsSavedWhateverCollectionItsHiddenFieldHolds(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $submission = $this->submissionOf($crawler);
        $submission['collection'] = CollectionFixture::COLLECTION_FAVORITES;
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
            'time_id' => $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ]);

        self::assertResponseRedirects();
        self::assertSame($timesBefore + 1, $this->countPlayerTimes($database));
    }

    public function testInvalidEanOfANewPuzzleIsRefusedKeepingThePhotoWithAClearButton(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $newPuzzleId];

        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'Pets of Palm Springs';
        $submission['puzzlePiecesCount'] = '500';
        $submission['puzzleEans'] = ['45555011897'];

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseStatusCodeSame(422);
        self::assertFalse($database->fetchOne('SELECT 1 FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]), 'nothing is saved');
        self::assertStringContainsString('looks like 4005555011897 with two zeros missing', $crawler->filter('[data-time-form-autocomplete-target="eanErrors"]')->text());
        self::assertCount(1, $crawler->filter('[data-action="click->time-form-autocomplete#clearEan"]'));
        // The box photo stays attached for the next submit
        self::assertSame('box.jpg', trim($crawler->filter('.file-drop-message')->first()->text()));

        $submission['puzzleEans'] = ['4005555011897'];
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseRedirects();
        self::assertSame('4005555011897', $database->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
    }

    public function testANewPuzzleTakesOneBarcodeAndOneBrandCode(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        // A box carries one barcode and one brand code: one input each, the only "+" link is the other names'
        self::assertCount(1, $crawler->filter('input[name^="puzzle_add_form[puzzleEans]"]'));
        self::assertCount(1, $crawler->filter('input[name^="puzzle_add_form[puzzleBrandCodes]"]'));
        self::assertSame(['name in another language'], $crawler->filter('[data-action="optional-rows#add"]')->each(
            static fn (Crawler $link): string => trim($link->text()),
        ));
        // The scanner fills the EAN input, the phone shows its number pad
        $eanInput = $crawler->filter('[data-time-form-autocomplete-target="eanInput"]');
        self::assertSame('puzzle_add_form[puzzleEans][0]', $eanInput->attr('name'));
        self::assertSame('numeric', $eanInput->attr('inputmode'));

        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $newPuzzleId];

        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'One Box Puzzle';
        $submission['puzzlePiecesCount'] = '500';
        $submission['puzzleEans'] = ['04005555011897'];
        $submission['puzzleBrandCodes'] = [' 17481 '];

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseRedirects();
        self::assertSame('4005555011897', $database->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
        self::assertSame('17481', $database->fetchOne('SELECT identification_number FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
    }

    public function testAFormRenderedBeforeWithSeveralCodesKeepsThemAndMarksTheRefusedOne(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $newPuzzleId];

        // A page of the release before offered "+ another": it may post several codes
        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'Two Editions Puzzle';
        $submission['puzzlePiecesCount'] = '500';
        $submission['puzzleEans'] = [0 => '4005555011897', 2 => '', 3 => '4005555011898'];
        $submission['puzzleBrandCodes'] = [0 => '17481', 1 => ' 19748-2 '];

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseStatusCodeSame(422);
        self::assertFalse($database->fetchOne('SELECT 1 FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]), 'nothing is saved');
        // Every input comes back with what was typed, the refused code marked on its own input
        self::assertSame(['4005555011897', '', '4005555011898'], $crawler->filter('input[name^="puzzle_add_form[puzzleEans]"]')->each(
            static fn (Crawler $input): string => (string) $input->attr('value'),
        ));
        self::assertSame(['17481', '19748-2'], $crawler->filter('input[name^="puzzle_add_form[puzzleBrandCodes]"]')->each(
            static fn (Crawler $input): string => (string) $input->attr('value'),
        ));
        $refused = $crawler->filter('input[name="puzzle_add_form[puzzleEans][3]"]');
        self::assertStringContainsString('is-invalid', (string) $refused->attr('class'));
        self::assertStringNotContainsString('is-invalid', (string) $crawler->filter('input[name="puzzle_add_form[puzzleEans][0]"]')->attr('class'));
        self::assertSame('', trim($crawler->filter('[data-time-form-autocomplete-target="eanErrors"]')->text()), 'the first input is fine');
        self::assertStringContainsString('"4005555011898" is not a valid EAN', $refused->ancestors()->first()->text());

        $submission['puzzleEans'] = [0 => '4005555011897', 3 => '04005556197484'];
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseRedirects();
        self::assertSame('4005555011897, 4005556197484', $database->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
        self::assertSame('17481, 19748-2', $database->fetchOne('SELECT identification_number FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]));
    }

    public function testANewPuzzleTakesTheNamesOfItsOtherBoxesKeptThroughARefusedSubmit(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        // Quiet: one link on the puzzle's label line, no row until it is tapped, all of it hidden until a new puzzle is typed
        self::assertSame('name in another language', trim($crawler->filter('.label-row [data-action="optional-rows#add"]')->text()));
        self::assertCount(0, $crawler->filter('[data-optional-rows-target="rows"] .extra-name-row'));
        self::assertStringContainsString('d-none', (string) $crawler->filter('.label-row [data-time-form-autocomplete-target="newPuzzleExtra"]')->attr('class'));

        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $newPuzzleId];

        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'Circle of Colors: Seashells';
        $submission['puzzlePiecesCount'] = '500';
        // Refused first - the rows must come back
        $submission['puzzleEans'] = ['45555011897'];
        $names = ['alternativeNames' => [
            0 => ['name' => 'Kruh barev: Mušle', 'language' => 'cs'],
            // A row left empty is dropped
            3 => ['name' => '  ', 'language' => 'de'],
            5 => ['name' => 'Farbkreis: Muscheln', 'language' => 'de'],
        ]];

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission + $names, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame(['Kruh barev: Mušle', 'Farbkreis: Muscheln'], $crawler->filter('[data-optional-rows-target="rows"] .extra-name-row__name')->each(
            static fn (Crawler $input): string => (string) $input->attr('value'),
        ));
        self::assertSame('cs', $crawler->filter('select[name="puzzle_add_form[alternativeNames][0][language]"] option[selected]')->attr('value'));
        // A row added now does not take the index of one already there
        self::assertSame('6', $crawler->filter('[data-controller="optional-rows"]')->attr('data-optional-rows-index-value'));
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('.label-row [data-time-form-autocomplete-target="newPuzzleExtra"]')->attr('class'));

        $submission['puzzleEans'] = ['4005555011897'];
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission + $names, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseRedirects();
        $alternativeNames = $database->fetchOne('SELECT alternative_names FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]);
        self::assertIsString($alternativeNames);
        self::assertSame([
            ['name' => 'Kruh barev: Mušle', 'language' => 'cs'],
            ['name' => 'Farbkreis: Muscheln', 'language' => 'de'],
        ], json_decode($alternativeNames, true));
    }

    public function testANewPuzzleWithoutAnEnglishTitleTakesTheLanguageOfItsNameKeptThroughARefusedSubmit(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        // Quiet: a link under the puzzle, the language behind it, all of it hidden until a new puzzle is typed
        $block = $crawler->filter('.new-name-language');
        self::assertStringContainsString('d-none', (string) $block->attr('class'));
        self::assertStringNotContainsString('hidden', (string) $block->filter('button')->attr('class'));
        self::assertStringContainsString('hidden', (string) $block->filter('[data-toggle-target="nameLanguage"]')->attr('class'));
        // Empty stands for English
        self::assertCount(0, $block->filter('option[value="en"]'));

        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $newPuzzleId];

        $submission = $this->submissionOf($crawler);
        $submission['puzzle'] = 'Urlaub in den Bergen';
        $submission['puzzlePiecesCount'] = '500';
        $submission['nameLanguage'] = 'de';
        // Refused first - the language must come back, shown
        $submission['puzzleEans'] = ['45555011897'];

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseStatusCodeSame(422);
        $block = $crawler->filter('.new-name-language');
        self::assertStringNotContainsString('d-none', (string) $block->attr('class'));
        self::assertStringContainsString('hidden', (string) $block->filter('button')->attr('class'));
        self::assertStringNotContainsString('hidden', (string) $block->filter('[data-toggle-target="nameLanguage"]')->attr('class'));
        self::assertSame('de', $block->filter('option[selected]')->attr('value'));

        $submission['puzzleEans'] = ['4005555011897'];
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids], ['puzzle_add_form' => ['puzzlePhoto' => $this->boxPhoto()]]);

        $this->assertResponseRedirects();
        self::assertSame(
            ['name' => 'Urlaub in den Bergen', 'name_language' => 'de'],
            $database->fetchAssociative('SELECT name, name_language FROM puzzle WHERE id = :id', ['id' => $newPuzzleId]),
        );
    }

    public function testANameAddedOnACzechPageStartsInCzech(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/pridat-puzzle');

        $this->assertResponseIsSuccessful();
        $prototype = (string) $crawler->filter('template[data-optional-rows-target="template"]')->html();
        self::assertMatchesRegularExpression('/<option value="cs"[^>]* selected/', $prototype);
    }

    public function testBothCodeLabelsExplainWhereTheCodesAreInThePagesLanguage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/pridat-puzzle');

        $this->assertResponseIsSuccessful();
        $links = $crawler->filter('.label-row button[data-bs-target="#puzzleCodesHelpModal"]');
        self::assertCount(2, $links);
        self::assertStringContainsString('Kód značky', $links->eq(1)->text());

        $modal = $crawler->filter('#puzzleCodesHelpModal');
        self::assertCount(1, $modal);
        $image = $modal->filter('img');
        self::assertStringContainsString('/img/puzzle-codes/box-side.cs.webp', (string) $image->attr('src'));
        self::assertSame('lazy', $image->attr('loading'));
    }

    public function testNamesLeftInTheHiddenRowsDoNotGoWithAResultOfAnExistingPuzzle(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $crawler->filter('input[name="new_puzzle_id"]')->attr('value')];
        $names = ['nameLanguage' => 'cs', 'alternativeNames' => [['name' => 'Typed, then an existing puzzle picked', 'language' => 'cs']]];

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $this->submissionOf($crawler) + $names, ...$ids]);

        $this->assertResponseRedirects();
        self::assertSame(
            ['alternative_names' => '[]', 'name_language' => null],
            $database->fetchAssociative('SELECT alternative_names, name_language FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]),
        );
    }

    public function testInvalidEanLeftInTheHiddenFieldDoesNotBlockAResultOfAnExistingPuzzle(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $ids = ['time_id' => $crawler->filter('input[name="time_id"]')->attr('value'), 'new_puzzle_id' => $crawler->filter('input[name="new_puzzle_id"]')->attr('value')];

        $submission = $this->submissionOf($crawler);
        $submission['puzzleEans'] = ['45555011897'];

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, ...$ids]);

        $this->assertResponseRedirects();
    }

    public function testInvalidTimeIdIsReplacedWithAFreshOne(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $this->submissionOf($crawler), 'time_id' => 'not-a-uuid']);

        $this->assertResponseRedirects();
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/en/time-added/', $location);
        self::assertTrue(Uuid::isValid(substr($location, strlen('/en/time-added/'))));
    }

    public function testRefusedFormKeepsItsIds(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $timeId = $crawler->filter('input[name="time_id"]')->attr('value');
        $newPuzzleId = $crawler->filter('input[name="new_puzzle_id"]')->attr('value');

        $submission = $this->submissionOf($crawler);
        unset($submission['puzzle']);

        $crawler = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $submission,
            'time_id' => $timeId,
            'new_puzzle_id' => $newPuzzleId,
        ]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame($timeId, $crawler->filter('input[name="time_id"]')->attr('value'));
        self::assertSame($newPuzzleId, $crawler->filter('input[name="new_puzzle_id"]')->attr('value'));
    }

    public function testStopwatchIsFinishedWithItsResultAndAResentSaveLandsOnTheResult(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $database = self::getContainer()->get(Connection::class);
        $url = '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;

        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $timeId = $crawler->filter('input[name="time_id"]')->attr('value');
        self::assertNotNull($timeId);

        $submission = $this->submissionOf($crawler);

        $browser->request('POST', $url, ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);

        self::assertSame('finished', $database->fetchOne('SELECT status FROM stopwatch WHERE id = :id', ['id' => StopwatchFixture::STOPWATCH_PAUSED]));
        self::assertSame('stopwatch', $database->fetchOne('SELECT created_via FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));

        // Sent again: the saved result, not "this stopwatch was already saved"
        $browser->request('POST', $url, ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);

        // Another form of the saved stopwatch (a second tab) is still turned away
        $browser->request('POST', $url, ['puzzle_add_form' => $submission]);
        $this->assertResponseRedirects('/en/my-profile');

        // So is its own form with another time - a stopwatch saves one result
        $submission['timeSeconds'] = (string) (((int) $submission['timeSeconds'] + 1) % 60);
        $browser->request('POST', $url, ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/my-profile');
    }

    /**
     * H12 scenario 1: a one-time event is linked explicitly, exactly as before
     */
    public function testScenario1AOneTimeEventIsLinkedAsBefore(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $timeId = $this->submitTime($browser, EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, $this->formDate(-3));

        self::assertSame(
            ['competition_id' => EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, 'competition_series_id' => null, 'series_edition_match' => null],
            $this->linkWithoutRound($scenario, $timeId),
        );
    }

    /**
     * H12 scenario 2: a series pick is saved as one and MySpeedPuzzling finds the edition and its round by the puzzle
     */
    public function testScenario2ASeriesPickIsSavedAndMatchedByThePuzzle(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $editionId = $scenario->edition($seriesId, 'Jam No. 153', $this->day(-9));
        $roundId = $scenario->round($editionId, RoundCategory::Solo, $this->day(-9) . ' 19:00', puzzleIds: [PuzzleFixture::PUZZLE_500_01]);
        $scenario->edition($seriesId, 'Jam No. 154', $this->day(-2));

        $timeId = $this->submitTime($browser, 'series:' . $seriesId, $this->formDate(-2));

        self::assertSame(
            ['competition_id' => $editionId, 'competition_series_id' => $seriesId, 'series_edition_match' => 'puzzle', 'competition_round_id' => $roundId],
            $scenario->link($timeId),
        );
    }

    /**
     * H12 scenario 6 / H13: a series without editions is a normal choice - the time is the series' result
     */
    public function testScenario6ASeriesWithoutEditionsSavesASeriesLevelTime(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $scenario->series('Copper Kettle Puzzle Cup');
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $offered = $this->offeredCompetitions($browser, $crawler);
        self::assertStringContainsString('"series:' . $seriesId . '"', $offered);
        self::assertStringContainsString('No dates yet', $offered);

        $timeId = $this->submitTime($browser, 'series:' . $seriesId, $this->formDate(-1));

        self::assertSame(
            ['competition_id' => null, 'competition_series_id' => $seriesId, 'series_edition_match' => null, 'competition_round_id' => null],
            $scenario->link($timeId),
        );
    }

    /**
     * H12 scenario 5: an undated edition is picked explicitly - `edition:<uuid>`, and a bare uuid an older form posts (P2)
     */
    public function testScenario5AnEditionPickedExplicitlyIsLinkedExplicitly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $placeholder = $scenario->edition($seriesId, 'Summer Special', null);

        $timeId = $this->submitTime($browser, 'edition:' . $placeholder, $this->formDate(-1));
        self::assertSame(
            ['competition_id' => $placeholder, 'competition_series_id' => null, 'series_edition_match' => null],
            $this->linkWithoutRound($scenario, $timeId),
        );

        $timeId = $this->submitTime($browser, $placeholder, $this->formDate(-2), timeMinutes: '9');
        self::assertSame(
            ['competition_id' => $placeholder, 'competition_series_id' => null, 'series_edition_match' => null],
            $this->linkWithoutRound($scenario, $timeId),
        );
    }

    /**
     * H13: an edition without rounds keeps working as an explicit pick
     */
    public function testAnEditionWithoutRoundsCanBePickedExplicitly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $editionId = $scenario->edition($seriesId, 'Jam No. 154', $this->day(-2));

        $timeId = $this->submitTime($browser, 'edition:' . $editionId, $this->formDate(-20));

        self::assertSame(
            ['competition_id' => $editionId, 'competition_series_id' => null, 'series_edition_match' => null, 'competition_round_id' => null],
            $scenario->link($timeId),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideMalformedCompetitionValues(): array
    {
        return [
            'series without a uuid' => ['series:not-a-uuid'],
            'edition without a uuid' => ['edition:'],
            'garbage' => ['<b>anything</b>'],
            'unknown edition' => ['edition:019999aa-0000-7000-8000-000000000000'],
            'unknown series' => ['series:019999aa-0000-7000-8000-000000000000'],
        ];
    }

    #[DataProvider('provideMalformedCompetitionValues')]
    public function testAMalformedOrUnknownValueIsRefusedWithTheGenericError(string $value): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $this->validSpeedPuzzlingSubmission($browser, $value),
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSelectorTextContains('form[name="puzzle_add_form"]', "This competition or event can't be selected");
        self::assertSame($timesBefore, $this->countPlayerTimes($database));
    }

    /**
     * H12 scenario 9: a draft edition or series is refused like any other value that is not offered - never by name
     */
    public function testScenario9ADraftEditionOrSeriesIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());
        $database = self::getContainer()->get(Connection::class);
        $timesBefore = $this->countPlayerTimes($database);

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $draftEdition = $scenario->edition($seriesId, 'Jam No. 167 Draft', $this->day(-1), draft: true);
        $draftSeries = $scenario->series('Quiet Harbor Puzzle Series', draft: true);

        foreach (['edition:' . $draftEdition, $draftEdition, 'series:' . $draftSeries] as $value) {
            $browser->request('POST', '/en/puzzle-add', [
                'puzzle_add_form' => $this->validSpeedPuzzlingSubmission($browser, $value, $this->formDate(-1)),
            ]);

            $this->assertResponseStatusCodeSame(422);
            $this->assertSelectorTextContains('form[name="puzzle_add_form"]', "This competition or event can't be selected");
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Jam No. 167 Draft', $content);
            self::assertStringNotContainsString('Quiet Harbor Puzzle Series', $content);
        }

        self::assertSame($timesBefore, $this->countPlayerTimes($database));
    }

    public function testARefusedSubmitKeepsTheEditionPickedByTyping(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $editionId = $scenario->edition($seriesId, 'Jam No. 154', $this->day(-2));

        $submission = $this->validSpeedPuzzlingSubmission($browser, 'edition:' . $editionId, $this->formDate(-2));
        // No time - refused for another reason
        $submission['timeHours'] = '0';
        $submission['timeMinutes'] = '0';

        $crawler = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame('edition:' . $editionId, $crawler->filter('input[name="puzzle_add_form[competition]"]')->attr('value'));
        self::assertStringContainsString('"edition:' . $editionId . '"', $this->tomSelectOptions($crawler));
        self::assertStringNotContainsString("This competition or event can't be selected", (string) $browser->getResponse()->getContent());
    }

    public function testSeriesQueryParamPreselectsAPublicSeries(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $pendingSeries = $scenario->series('Willow Lane Puzzle Nights', public: false);

        $crawler = $browser->request('GET', '/en/puzzle-add?series=' . $seriesId);
        $this->assertResponseIsSuccessful();
        self::assertSame('series:' . $seriesId, $crawler->filter('input[name="puzzle_add_form[competition]"]')->attr('value'));
        self::assertFalse($this->isCompetitionSectionHidden($crawler));

        // Not public - nothing is pre-selected
        $crawler = $browser->request('GET', '/en/puzzle-add?series=' . $pendingSeries);
        self::assertSame('', (string) $crawler->filter('input[name="puzzle_add_form[competition]"]')->attr('value'));
        self::assertTrue($this->isCompetitionSectionHidden($crawler));

        // ?competition wins when both are sent
        $crawler = $browser->request('GET', '/en/puzzle-add?competition=' . EventDetailFixture::COMPETITION_HILLTOP_WEEKEND . '&series=' . $seriesId);
        self::assertSame(EventDetailFixture::COMPETITION_HILLTOP_WEEKEND, $crawler->filter('input[name="puzzle_add_form[competition]"]')->attr('value'));
    }

    public function testTheStopwatchFinishSavesASeriesPick(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $scenario = new SeriesEditionScenario(self::getContainer());

        $seriesId = $scenario->series('Lantern Weekly Jam');
        $editionId = $scenario->edition($seriesId, 'Jam No. 154', $this->day(-2));

        $url = '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;
        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('"series:' . $seriesId . '"', $this->offeredCompetitions($browser, $crawler));

        $timeId = $crawler->filter('input[name="time_id"]')->attr('value');
        self::assertNotNull($timeId);
        $submission = $this->submissionOf($crawler);
        $submission['finishedAt'] = $this->formDate(-2);
        $submission['competition'] = 'series:' . $seriesId;

        $browser->request('POST', $url, ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);

        self::assertSame(
            ['competition_id' => $editionId, 'competition_series_id' => $seriesId, 'series_edition_match' => 'date'],
            $this->linkWithoutRound($scenario, $timeId),
        );
    }

    private function submitTime(KernelBrowser $browser, string $competition, string $finishedAt, string $timeMinutes = '7'): string
    {
        $timeId = Uuid::uuid7()->toString();
        $submission = $this->validSpeedPuzzlingSubmission($browser, $competition, $finishedAt);
        $submission['timeMinutes'] = $timeMinutes;

        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $submission, 'time_id' => $timeId]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);

        return $timeId;
    }

    /**
     * @return array{competition_id: ?string, competition_series_id: ?string, series_edition_match: ?string}
     */
    private function linkWithoutRound(SeriesEditionScenario $scenario, string $timeId): array
    {
        $link = $scenario->link($timeId);
        unset($link['competition_round_id']);

        return $link;
    }

    private function day(int $offset): string
    {
        return self::getContainer()->get(ClockInterface::class)->now()->modify(sprintf('%+d days', $offset))->format('Y-m-d');
    }

    private function formDate(int $offset): string
    {
        return self::getContainer()->get(ClockInterface::class)->now()->modify(sprintf('%+d days', $offset))->format('d.m.Y');
    }

    /**
     * What the add form's "Competition / event" picker offers: the option the page carries plus the list it fetches
     * after it has drawn (AddFormCompetitionsController)
     */
    private function offeredCompetitions(KernelBrowser $browser, Crawler $crawler): string
    {
        $embedded = $this->tomSelectOptions($crawler);
        $browser->request('GET', '/en/add-form-competitions.json');
        self::assertResponseIsSuccessful();

        return $embedded . (string) $browser->getResponse()->getContent();
    }

    private function tomSelectOptions(Crawler $crawler): string
    {
        $options = $crawler
            ->filter('input[name="puzzle_add_form[competition]"]')
            ->attr('data-symfony--ux-autocomplete--autocomplete-tom-select-options-value');
        self::assertNotNull($options);

        return $options;
    }

    private function boxPhoto(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'box_photo_') . '.jpg';
        $image = imagecreatetruecolor(10, 10);
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'box.jpg', 'image/jpeg', null, true);
    }

    /**
     * @return array<string, string>
     */
    private function submissionOf(Crawler $form): array
    {
        $csrfToken = $form->filter('input[name="puzzle_add_form[_token]"]')->attr('value');
        self::assertNotNull($csrfToken);

        return [
            '_token' => $csrfToken,
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_500_01,
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.07.2026',
            'collection' => '__system_collection__',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validSpeedPuzzlingSubmission(KernelBrowser $browser, string $competitionId, string $finishedAt = '12.07.2026'): array
    {
        $crawler = $browser->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value');
        self::assertNotNull($csrfToken);

        return [
            '_token' => $csrfToken,
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_500_01,
            'timeHours' => '1',
            'timeMinutes' => '7',
            'timeSeconds' => '0',
            'finishedAt' => $finishedAt,
            'competition' => $competitionId,
            'collection' => '__system_collection__',
        ];
    }

    private function isCompetitionSectionHidden(Crawler $crawler): bool
    {
        $section = $crawler->filter('div[data-toggle-target="competition"]');
        self::assertCount(1, $section);

        $classes = explode(' ', (string) $section->attr('class'));

        return in_array('hidden', $classes, true);
    }

    /**
     * The collections PLAYER_REGULAR made, each with its puzzles.
     *
     * @return list<array<string, mixed>>
     */
    private function collectionsOfThePlayer(Connection $database): array
    {
        return $database->fetchAllAssociative(
            'SELECT collection.id, collection.name, collection_item.puzzle_id FROM collection LEFT JOIN collection_item ON collection_item.collection_id = collection.id WHERE collection.player_id = :playerId ORDER BY collection.id, collection_item.puzzle_id',
            ['playerId' => PlayerFixture::PLAYER_REGULAR],
        );
    }

    private function countPlayerTimes(Connection $database): int
    {
        /** @var int|string $count */
        $count = $database->fetchOne(
            'SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :playerId',
            ['playerId' => PlayerFixture::PLAYER_REGULAR],
        );

        return (int) $count;
    }
}
