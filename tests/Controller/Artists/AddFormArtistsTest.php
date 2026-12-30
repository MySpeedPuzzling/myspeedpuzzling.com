<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Artists;

use Doctrine\DBAL\Connection;
use Imagick;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The new puzzle's artists in the add-result form (docs/features/artists/README.md "P3"). The form is the most
 * important one of the app, so these tests are mostly about what the artists must never do: change the form outside
 * the new-puzzle block, refuse a result, change what a result stores, or reach a puzzle the submit did not create.
 */
final class AddFormArtistsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string NEW_PUZZLE_NAME = 'A Picture Nobody Added Yet';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testThePickerIsInTheNewPuzzleBlockRightUnderTheBrandCodeAndNothingElseChanges(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);

        $pages = [];

        foreach (['/en/puzzle-add', '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01, '/en/puzzle-add?mode=relax', '/en/puzzle-add?mode=collection'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $pages[$url] = (string) $browser->getResponse()->getContent();

            $picker = $crawler->filter('[data-time-form-autocomplete-target="newPuzzle"] [data-testid="add-form-artists"]');
            self::assertCount(1, $picker, $url);
            self::assertCount(1, $picker->filter('select[multiple][name="puzzle_artists[]"][data-artist-picker-target="select"]'), $url);
            // Nothing picked: the <select> holds no option, so the request carries nothing
            self::assertCount(0, $picker->filter('option'), $url);
            // Right under the brand code
            $previous = $picker->previousAll()->first();
            self::assertCount(1, $previous->filter('input[name="puzzle_add_form[puzzleBrandCodes][0]"]'), $url);
        }

        // Switched off, the page is the same without that block, byte for byte (the request's ids and tokens aside)
        $this->overrideFeatureFlagEnv('ARTISTS_IN_ADD_FORM', false);

        foreach ($pages as $url => $withTheFeature) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $switchedOff = (string) $browser->getResponse()->getContent();

            self::assertStringNotContainsString('puzzle_artists', $switchedOff, $url);
            self::assertSame(self::withoutRequestIds($switchedOff), self::withoutRequestIds(self::withoutPicker($withTheFeature)), $url);
        }
    }

    public function testTheAddPageReadsNothingForThePicker(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        $browser->request('GET', '/en/puzzle-add');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/puzzle-add');
        self::assertResponseIsSuccessful();

        self::assertSame([], array_values(array_filter(
            $this->executedSql($browser),
            static fn (string $sql): bool => preg_match('/\bartist\b/i', $sql) === 1,
        )));
    }

    public function testANewPuzzleGetsAnExistingAndANewArtistInOrder(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        [$ids, $form] = $this->newPuzzleForm($browser);

        $this->postNew($browser, $form, $ids, [ArtistFixture::ARTIST_MILO, 'new:Hana Watercolour']);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, 'Hana Watercolour'], $this->artistNames($ids['new_puzzle_id']));
        self::assertSame($ids['new_puzzle_id'], $this->database()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $ids['time_id']]));
    }

    /**
     * The same new-puzzle submit with artists and without stores the same result and the same puzzle.
     */
    public function testAResultWithArtistsIsStoredExactlyLikeOneWithout(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);

        [$withoutIds, $form] = $this->newPuzzleForm($browser);
        $this->postNew($browser, $form, $withoutIds, null);
        self::assertResponseRedirects('/en/time-added/' . $withoutIds['time_id']);

        [$withIds, $form] = $this->newPuzzleForm($browser);
        $this->postNew($browser, $form, $withIds, [ArtistFixture::ARTIST_CLARA, 'new:Hana Watercolour']);
        self::assertResponseRedirects('/en/time-added/' . $withIds['time_id']);

        self::assertSame([], $this->artistNames($withoutIds['new_puzzle_id']));
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, 'Hana Watercolour'], $this->artistNames($withIds['new_puzzle_id']));

        self::assertSame($this->storedResult($withoutIds), $this->storedResult($withIds));
        self::assertSame($this->storedPuzzle($withoutIds['new_puzzle_id']), $this->storedPuzzle($withIds['new_puzzle_id']));
    }

    public function testAResultOfAnExistingPuzzleNeverTouchesItsArtists(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        $timeId = Uuid::uuid7()->toString();

        // The player's own puzzle waiting for approval - the handler would take artists for it: the controller never
        // asks, the picker's values were left behind in the hidden new-puzzle block
        $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => [...$this->formValues($browser), 'puzzle' => PuzzleFixture::PUZZLE_UNAPPROVED],
            'time_id' => $timeId,
            'puzzle_artists' => ['new:Hana Watercolour'],
        ]);

        self::assertResponseRedirects('/en/time-added/' . $timeId);
        self::assertSame([], $this->artistNames(PuzzleFixture::PUZZLE_UNAPPROVED));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
    }

    public function testARefusedSubmitKeepsThePickedArtistsAndTheCorrectedOneSavesThem(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        [$ids, $form] = $this->newPuzzleForm($browser);

        // No photo of the new puzzle (nor of the finished one): refused
        $crawler = $browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $form,
            ...$ids,
            'puzzle_artists' => [ArtistFixture::ARTIST_MILO, 'new:Hana Watercolour'],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->results($ids['time_id']));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
        $options = $crawler->filter('select[name="puzzle_artists[]"] option[selected]');
        self::assertSame(
            [[ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_MILO_NAME], ['new:Hana Watercolour', 'Hana Watercolour']],
            $options->each(static fn (Crawler $option): array => [(string) $option->attr('value'), $option->text()]),
        );
        // The new-puzzle block stays open
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('[data-time-form-autocomplete-target="newPuzzle"]')->attr('class'));

        $this->postNew($browser, $form, $ids, $options->each(static fn (Crawler $option): string => (string) $option->attr('value')));

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, 'Hana Watercolour'], $this->artistNames($ids['new_puzzle_id']));
    }

    public function testTheSameFormSentAgainSavesOnceAndAResendStoresWhatTheFirstSaveLost(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        [$ids, $form] = $this->newPuzzleForm($browser);

        // The first save stored no artists (as if their step had failed) ...
        $this->postNew($browser, $form, $ids, null);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame([], $this->artistNames($ids['new_puzzle_id']));

        // ... the resend is answered with the saved result and stores them
        $this->postNew($browser, $form, $ids, ['new:Hana Watercolour']);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(['Hana Watercolour'], $this->artistNames($ids['new_puzzle_id']));

        // ... and a further resend with others changes nothing
        $this->postNew($browser, $form, $ids, [ArtistFixture::ARTIST_MILO]);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(['Hana Watercolour'], $this->artistNames($ids['new_puzzle_id']));
        self::assertSame(1, $this->results($ids['time_id']));
        self::assertSame(1, $this->artistsNamed('Hana Watercolour'));
    }

    public function testAPairsResultAndAResultWithoutATimeAndACollectionPuzzleTakeArtistsToo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);

        [$ids, $form] = $this->newPuzzleForm($browser);
        $this->postNew($browser, $form, $ids, ['new:Hana Watercolour'], ['group_players' => ['#player3']]);
        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(['Hana Watercolour'], $this->artistNames($ids['new_puzzle_id']));

        [$ids, $form] = $this->newPuzzleForm($browser);
        $this->postNew($browser, [...$form, 'mode' => 'relax', 'timeHours' => '0', 'timeMinutes' => '0', 'timeSeconds' => '0'], $ids, [ArtistFixture::ARTIST_CLARA]);
        self::assertResponseRedirects('/en/tracking-added/' . $ids['time_id']);
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], $this->artistNames($ids['new_puzzle_id']));

        [$ids, $form] = $this->newPuzzleForm($browser);
        $this->postNew($browser, [...$form, 'mode' => 'collection'], $ids, [ArtistFixture::ARTIST_MILO]);
        self::assertResponseRedirects();
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME], $this->artistNames($ids['new_puzzle_id']));
    }

    public function testWhatThePickerNeverSendsIsLeftOutAndNamedNeverARefusal(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        [$ids, $form] = $this->newPuzzleForm($browser);
        $tooLong = str_repeat('Very long name ', 10);

        $this->postNew($browser, $form, $ids, ['One', 'Two', $tooLong, 'Three', 'Four', 'Five', 'Six']);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(['One', 'Two', 'Three', 'Four', 'Five'], $this->artistNames($ids['new_puzzle_id']));
        $recap = $browser->followRedirect();
        $warning = implode(' ', $recap->filter('[data-flash="warning"]')->each(static fn (Crawler $alert): string => $alert->text()));
        self::assertStringContainsString('The puzzle is saved without these artists:', $warning);
        self::assertStringContainsString('Six', $warning);
        self::assertStringContainsString('Very long name', $warning);
    }

    public function testAnArtistGoneSinceTheFormOpenedNeverRefusesTheResult(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        [$ids, $form] = $this->newPuzzleForm($browser);

        $this->postNew($browser, $form, $ids, ['018d0080-0000-0000-0000-00000000dead', 'new:Hana Watercolour']);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(1, $this->results($ids['time_id']));
        self::assertSame([], $this->artistNames($ids['new_puzzle_id']));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
        $recap = $browser->followRedirect();
        self::assertStringContainsString('The puzzle is saved without its artists', implode(' ', $recap->filter('[data-flash="warning"]')->each(static fn (Crawler $alert): string => $alert->text())));
    }

    public function testAnythingSentInPlaceOfTheArtistsNeverRefusesTheResult(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);

        $garbage = [
            'a text, not a list',
            [['nested' => ['deeper']], 'Hana Watercolour'],
            ["\xC3\x28 invalid UTF-8", ''],
            array_map(static fn (int $number): string => 'Name ' . $number, range(1, 500)),
        ];

        foreach ($garbage as $sent) {
            [$ids, $form] = $this->newPuzzleForm($browser);
            $browser->request(
                'POST',
                '/en/puzzle-add',
                ['puzzle_add_form' => $form, ...$ids, 'puzzle_artists' => $sent],
                ['puzzle_add_form' => ['puzzlePhoto' => $this->photo()]],
            );

            self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
            self::assertSame(1, $this->results($ids['time_id']));
        }
    }

    public function testSwitchedOffNothingIsSaved(): void
    {
        $this->overrideFeatureFlagEnv('ARTISTS_IN_ADD_FORM', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);
        [$ids, $form] = $this->newPuzzleForm($browser);

        // A form opened before the switch was flipped
        $this->postNew($browser, $form, $ids, ['new:Hana Watercolour']);

        self::assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame([], $this->artistNames($ids['new_puzzle_id']));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
    }

    /**
     * @return array{array{time_id: string, new_puzzle_id: string}, array<string, string>}
     */
    private function newPuzzleForm(KernelBrowser $browser): array
    {
        $crawler = $browser->request('GET', '/en/puzzle-add');
        self::assertResponseIsSuccessful();

        $ids = [
            'time_id' => (string) $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];

        return [$ids, [
            ...$this->formValues($browser, fetch: false),
            '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'puzzle' => self::NEW_PUZZLE_NAME,
            'puzzlePiecesCount' => '500',
        ]];
    }

    /**
     * @param array<string, string> $form
     * @param array{time_id: string, new_puzzle_id: string} $ids
     * @param null|list<string> $artists null = the request has no artists at all
     * @param array<string, mixed> $extra
     */
    private function postNew(KernelBrowser $browser, array $form, array $ids, null|array $artists, array $extra = []): Crawler
    {
        $parameters = ['puzzle_add_form' => $form, ...$ids, ...$extra];

        if ($artists !== null) {
            $parameters['puzzle_artists'] = $artists;
        }

        return $browser->request('POST', '/en/puzzle-add', $parameters, ['puzzle_add_form' => ['puzzlePhoto' => $this->photo()]]);
    }

    /**
     * @return array<string, string>
     */
    private function formValues(KernelBrowser $browser, bool $fetch = true): array
    {
        $token = '';

        if ($fetch) {
            $crawler = $browser->request('GET', '/en/puzzle-add');
            self::assertResponseIsSuccessful();
            $token = (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value');
        }

        return [
            '_token' => $token,
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_500_01,
            'timeHours' => '1',
            'timeMinutes' => '7',
            'timeSeconds' => '0',
            'finishedAt' => '12.07.2026',
            'competition' => '',
            'collection' => '__system_collection__',
        ];
    }

    /**
     * The stored result without what differs between two saves by nature (its id, the puzzle's id, the moments)
     *
     * @param array{time_id: string, new_puzzle_id: string} $ids
     * @return array<string, mixed>
     */
    private function storedResult(array $ids): array
    {
        $row = $this->database()->fetchAssociative('SELECT * FROM puzzle_solving_time WHERE id = :id', ['id' => $ids['time_id']]);
        self::assertIsArray($row);
        unset($row['id'], $row['puzzle_id'], $row['tracked_at'], $row['finished_puzzle_photo'], $row['finished_puzzle_photo_upload_metadata']);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function storedPuzzle(string $puzzleId): array
    {
        $row = $this->database()->fetchAssociative('SELECT * FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsArray($row);
        unset($row['id'], $row['image'], $row['added_at'], $row['image_upload_metadata']);

        return $row;
    }

    /**
     * @return list<string>
     */
    private function artistNames(string $puzzleId): array
    {
        /** @var list<string> $names */
        $names = $this->database()->fetchFirstColumn(
            'SELECT artist.name FROM puzzle_artist JOIN artist ON artist.id = puzzle_artist.artist_id WHERE puzzle_artist.puzzle_id = :id ORDER BY puzzle_artist.position',
            ['id' => $puzzleId],
        );

        return $names;
    }

    private function artistsNamed(string $name): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*) FROM artist WHERE name = :name', ['name' => $name]);
        assert(is_int($count) || is_string($count));

        return (int) $count;
    }

    private function results(string $timeId): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        assert(is_int($count) || is_string($count));

        return (int) $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private static function withoutPicker(string $html): string
    {
        $without = preg_replace('#<div class="field" data-testid="add-form-artists">.*?<div class="form-text[^"]*">.*?</div>\s*</div>#s', '', $html, count: $count);
        self::assertSame(1, $count);

        return (string) $without;
    }

    private static function withoutRequestIds(string $html): string
    {
        $html = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}/', '<uuid7>', $html);
        // The lines the switched-off {% if %} leaves empty
        $html = (string) preg_replace('/\n\s*\n/', "\n", $html);
        // The moment the page was rendered (the stale-document check of base.html.twig)
        $html = (string) preg_replace('/(<meta name="msp-rendered-at" content=")\d+"/', '$1<now>"', $html);

        return (string) preg_replace('/(name="[^"]*_token[^"]*"[^>]*value=")[^"]*"/', '$1<token>"', $html);
    }

    private function photo(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'artists-photo-');
        assert(is_string($path));

        $image = new Imagick();
        $image->newImage(64, 48, 'orange');
        $image->setImageFormat('jpeg');
        $image->writeImage($path);
        $image->destroy();

        return new UploadedFile($path, 'box.jpg', 'image/jpeg', null, true);
    }
}
