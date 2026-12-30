<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Who can see this puzzle?" of a new puzzle in "Puzzle to Collection" (docs/features/data-import/unlisted-puzzles.md "On the
 * add form"): "Only me" never makes a puzzle everybody sees, everything else goes the way it always went.
 */
final class AddFormWhoSeesTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string NAME = 'Zq Orchard in Fog';
    private const string EAN = '4005556999972';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testEverybodyIsChosenAndTheQuestionIsAskedForACollectionOnly(): void
    {
        $browser = $this->signedIn();

        foreach (['/en/puzzle-add' => false, '/en/puzzle-add?mode=relax' => false, '/en/puzzle-add?mode=collection' => true] as $url => $asked) {
            $page = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame('everybody', $page->filter('input[name="puzzle_for"][checked]')->attr('value'), $url);
            self::assertSame($asked, self::isShown($page, 'who-sees-puzzle'), $url);
            self::assertFalse(self::isShown($page, 'who-sees-puzzle-no-result'), $url);
            self::assertCount(0, $page->filter('[data-testid="who-sees-puzzle-no-result"][autofocus]'), $url);
            // Both names of the photo, each with its mark, and why a field is pale
            self::assertSame(['Photo of the picture or puzzle box*', 'Picture optional'], $page->filter('label[for="puzzle_add_form_puzzlePhoto"] .who-words > span')->each(static fn (Crawler $name): string => $name->text()));
            self::assertSame('Only for puzzles in the puzzle database.', $page->filter('[data-testid="add-form-artists"] > .who-words > .who-words-me')->text());
            // Said in every mode, where the photo is picked
            self::assertStringEndsWith('Everybody will see this photo.', $page->filter('#puzzle-for-photo .who-words-all')->text());
        }
    }

    public function testOnlyMeNeedsNoPiecesAndNoPhotoAndMakesNothingPublic(): void
    {
        $browser = $this->signedIn();
        $before = $this->publicCounts();

        [$ids] = $this->post($browser, ['puzzle_for' => 'me'], ['puzzlePiecesCount' => '', 'puzzleEans' => [self::EAN], 'puzzleBrandCodes' => ['Zq-17'], 'collectionComment' => 'From my aunt'], withPhoto: false);
        self::assertResponseRedirects('/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR);

        // The brand picked from the list is kept as a word
        self::assertSame(
            [$ids['new_puzzle_id'], 'Ravensburger', null, '["' . self::EAN . '"]', '["ZQ-17"]', null, 'in_collection', null, 'From my aunt'],
            $this->database()->fetchNumeric('SELECT unlisted_puzzle.id, brand_text, pieces_count, eans::jsonb::text, brand_codes::jsonb::text, picture_path, mark.kind, mark.collection_id, mark.comment FROM unlisted_puzzle JOIN unlisted_ownership mark ON mark.unlisted_puzzle_id = unlisted_puzzle.id WHERE name = :name', ['name' => self::NAME]),
        );
        self::assertSame($before, $this->publicCounts());

        $page = $browser->followRedirect();
        self::assertStringContainsString('Only you see it there.', $page->filter('body')->text());
        self::assertStringContainsString(self::NAME, $page->filter('[data-testid="collection-unlisted-first"]')->text(), 'It is where the player put it');
    }

    public function testItsPhotoIsPrivateATypedBrandIsNoBrandAndATypedCollectionIsMade(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE);
        $brands = $this->database()->fetchOne('SELECT COUNT(*) FROM manufacturer');

        $this->post($browser, ['puzzle_for' => 'me'], ['brand' => 'Zq Workshop', 'collection' => 'Zq New Shelf']);
        $shelf = $this->database()->fetchOne("SELECT id FROM collection WHERE name = 'Zq New Shelf'");
        self::assertIsString($shelf);
        self::assertResponseRedirects('/en/collection/' . $shelf);

        $row = $this->database()->fetchAssociative('SELECT brand_text, pieces_count, picture_path FROM unlisted_puzzle WHERE name = :name', ['name' => self::NAME]);
        self::assertIsArray($row);
        self::assertSame(['Zq Workshop', 500], [$row['brand_text'], $row['pieces_count']]);
        self::assertIsString($row['picture_path']);
        self::assertStringStartsWith('private/', $row['picture_path']);
        self::assertSame($brands, $this->database()->fetchOne('SELECT COUNT(*) FROM manufacturer'));

        // The same puzzle into another collection: it moves, and the player is told so
        $this->post($browser, ['puzzle_for' => 'me'], ['brand' => 'Zq Workshop']);
        $page = $browser->followRedirect();
        self::assertStringContainsString('“' . self::NAME . '” was in “Zq New Shelf”. Now it is in “Puzzle Collection”, and only you see it.', $page->filter('body')->text());
    }

    public function testAfterACorrectedNameTheWayToTheFirstOneIsThereOnce(): void
    {
        $browser = $this->signedIn();
        $collection = '/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR;
        [$ids] = $this->post($browser, ['puzzle_for' => 'me'], ['puzzle' => 'Zq <b>Orchrad</b>']);

        // Back, the name put right, the same form
        $this->post($browser, ['puzzle_for' => 'me', ...$ids]);
        self::assertResponseRedirects($collection);
        $page = $browser->followRedirect();
        self::assertStringContainsString('“' . self::NAME . '” is in “Puzzle Collection”.', $page->filter('body')->text());
        $still = $page->filter('[data-testid="collection-unlisted-still-there"]');
        self::assertStringContainsString('“Zq <b>Orchrad</b>” is still in this collection too.', $still->text());
        self::assertSame('/en/unlisted-puzzles/' . $ids['new_puzzle_id'], $still->filter('a')->attr('href'));

        self::assertCount(0, $browser->request('GET', $collection)->filter('[data-testid="collection-unlisted-still-there"]'));
    }

    public function testOneTheyMatchedBeforeIsPutNowhereAndItsOwnPageSaysSo(): void
    {
        $browser = $this->signedIn();
        [$ids] = $this->post($browser, ['puzzle_for' => 'me']);
        $this->database()->executeStatement('UPDATE unlisted_puzzle SET paired_puzzle_id = :puzzle WHERE id = :id', ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'id' => $ids['new_puzzle_id']]);
        $this->database()->executeStatement('DELETE FROM unlisted_ownership WHERE unlisted_puzzle_id = :id', ['id' => $ids['new_puzzle_id']]);

        $this->post($browser, ['puzzle_for' => 'me']);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $ids['new_puzzle_id']);
        self::assertStringContainsString('You have this puzzle already.', $browser->followRedirect()->filter('body')->text());
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM unlisted_ownership WHERE unlisted_puzzle_id = :id', ['id' => $ids['new_puzzle_id']]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function answersOfEverybody(): iterable
    {
        yield 'Everybody' => [['puzzle_for' => 'everybody']];
        yield 'a page from before the question' => [[]];
        yield 'an unknown answer' => [['puzzle_for' => 'friends']];
        yield 'no answer but a list' => [['puzzle_for' => ['me']]];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('answersOfEverybody')]
    public function testEverythingElseIsForEverybodyAsAlways(array $answer): void
    {
        $browser = $this->signedIn();

        // A new puzzle for everybody still needs its photo and its pieces
        [, $page] = $this->post($browser, $answer, ['puzzlePiecesCount' => ''], withPhoto: false);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $page->filter('#puzzle_add_form_puzzlePhoto_error1'));
        self::assertSame('Everybody will see this photo.', $page->filter('#puzzle-for-photo .who-words-all')->text(), 'Also beside the mistake');

        [$ids] = $this->post($browser, $answer);
        self::assertResponseRedirects('/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR);
        self::assertSame(self::NAME, $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $ids['new_puzzle_id']]));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM collection_item WHERE puzzle_id = :id', ['id' => $ids['new_puzzle_id']]));
        self::assertSame(0, $this->unlisted());
    }

    public function testWithATimeItIsRefusedAndNothingIsLost(): void
    {
        $browser = $this->signedIn();
        $before = $this->publicCounts();

        foreach (['speed_puzzling', 'relax'] as $mode) {
            foreach ([[], ['hidden_until' => ['on' => '1', 'mode' => 'manual']]] as $hidden) {
                [$ids, $page] = $this->post($browser, ['puzzle_for' => 'me', ...$hidden], ['mode' => $mode, 'timeHours' => '1', 'timeMinutes' => '7', 'timeSeconds' => '0', 'finishedAt' => '12.07.2026']);
                self::assertResponseStatusCodeSame(422);
                // Said once, in the notice with its two ways out, and the page opens there. Another mistake keeps its red box
                self::assertSame(1, substr_count($page->filter('body')->text(), 'A puzzle only you can see cannot have a result yet.'));
                self::assertTrue(self::isShown($page, 'who-sees-puzzle-no-result'));
                self::assertCount(1, $page->filter('[data-testid="who-sees-puzzle-no-result"][autofocus][tabindex="-1"]'));
                self::assertSame($hidden === [] ? [] : ['Choose when to show it - a round or a set time.'], $page->filter('.result-form > .alert, .result-form > .invalid-feedback')->each(static fn (Crawler $box): string => $box->text()));
                self::assertFalse(self::isShown($page, 'who-sees-puzzle'));
                self::assertSame('me', $page->filter('input[name="puzzle_for"][checked]')->attr('value'));
                self::assertSame(self::NAME, $page->filter('#puzzle_add_form_puzzle')->attr('value'));
                self::assertNotEmpty($page->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value'));
            }
        }

        // Its one reason is all that is said: no star asks for pieces or a photo, so nothing complains about them
        [, $bare] = $this->post($browser, ['puzzle_for' => 'me'], ['mode' => 'relax', 'puzzlePiecesCount' => '', 'finishedAt' => '12.07.2026'], withPhoto: false);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $bare->filter('#puzzle_add_form_puzzlePiecesCount_error1, #puzzle_add_form_puzzlePhoto_error1'));

        self::assertSame($before, $this->publicCounts());
        self::assertSame(0, $this->unlisted());

        // Back to "Puzzle to Collection" with the photo that was kept
        $form = $this->fields($page, ['mode' => 'collection']);
        $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $form, ...$ids, 'puzzle_for' => 'me', 'photo_stash' => ['puzzlePhoto' => $page->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value')]]);
        self::assertResponseRedirects();
        self::assertIsString($this->database()->fetchOne('SELECT picture_path FROM unlisted_puzzle WHERE name = :name', ['name' => self::NAME]));
        self::assertSame($before, $this->publicCounts());
    }

    public function testAnExistingPuzzleHasNothingToAnswer(): void
    {
        $browser = $this->signedIn();

        // Left on "Only me" in the fields of a new puzzle that are hidden again
        $this->post($browser, ['puzzle_for' => 'me'], ['mode' => 'relax', 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'finishedAt' => '12.07.2026'], withPhoto: false);
        self::assertResponseRedirects();
        self::assertSame(1, $this->database()->fetchOne("SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle AND finished_at::date = '2026-07-12'", ['player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_01]));
        self::assertSame(0, $this->unlisted());
    }

    public function testAPuzzleThatIsPublicAlreadyIsNotSaidToBePrivate(): void
    {
        $browser = $this->signedIn();
        [$ids] = $this->post($browser, []);
        self::assertResponseRedirects();

        // Back, and "Only me" in the same form
        [, $page] = $this->post($browser, ['puzzle_for' => 'me', ...$ids]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This puzzle is in the puzzle database already, so everybody can see it.', $page->filter('.result-form')->text());
        self::assertSame(0, $this->unlisted());
    }

    public function testSwitchedOffTheFormHasNoTraceOfItAndAnOldPageMakesNothingPublic(): void
    {
        $this->overrideFeatureFlagEnv('ONLY_ME_IN_ADD_FORM', false);
        $browser = $this->signedIn();

        $browser->request('GET', '/en/puzzle-add?mode=collection');
        $html = (string) $browser->getResponse()->getContent();

        foreach (['puzzle_for', 'puzzle-for', 'who-sees', 'who-words'] as $trace) {
            self::assertStringNotContainsString($trace, $html);
        }

        $before = $this->publicCounts();
        [, $page] = $this->post($browser, ['puzzle_for' => 'me']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('If you save again, everybody will see it.', $page->filter('.result-form')->text());
        self::assertSame($before, $this->publicCounts());
        self::assertSame(0, $this->unlisted());
    }

    private function signedIn(string $playerId = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        // A kept photo lives in the in-memory storage of this kernel
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    /**
     * @param array<string, mixed> $extra Beside the form, over its ids too
     * @param array<string, mixed> $fields
     *
     * @return array{array{time_id: string, new_puzzle_id: string}, Crawler}
     */
    private function post(KernelBrowser $browser, array $extra, array $fields = [], bool $withPhoto = true): array
    {
        $page = $browser->request('GET', '/en/puzzle-add?mode=collection');
        self::assertResponseIsSuccessful();
        $ids = [
            'time_id' => (string) $page->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $page->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
        $files = [];

        if ($withPhoto) {
            $photo = tempnam(sys_get_temp_dir(), 'box-photo-');
            self::assertIsString($photo);
            copy(__DIR__ . '/../../public/apple-touch-icon.png', $photo);
            $files = ['puzzle_add_form' => ['puzzlePhoto' => new UploadedFile($photo, 'box.png', 'image/png', null, true)]];
        }

        return [$ids, $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => $this->fields($page, $fields), ...$ids, ...$extra], $files)];
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function fields(Crawler $page, array $fields): array
    {
        return [
            '_token' => (string) $page->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'collection',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => self::NAME,
            'puzzlePiecesCount' => '500',
            'collection' => '__system_collection__',
            ...$fields,
        ];
    }

    private static function isShown(Crawler $page, string $testId): bool
    {
        return in_array('d-none', explode(' ', (string) $page->filter('[data-testid="' . $testId . '"]')->attr('class')), true) === false;
    }

    /**
     * What everybody, a moderator or another player could come across
     *
     * @return array<string, mixed>
     */
    private function publicCounts(): array
    {
        $counts = [];

        foreach (['puzzle', 'manufacturer', 'collection_item', 'puzzle_solving_time', 'hidden_result', 'feed_event'] as $table) {
            $counts[$table] = $this->database()->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }

        return $counts;
    }

    private function unlisted(): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*) FROM unlisted_puzzle WHERE name = :name', ['name' => self::NAME]);
        self::assertIsInt($count);

        return $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
