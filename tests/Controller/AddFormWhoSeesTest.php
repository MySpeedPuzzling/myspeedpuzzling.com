<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Who can see this puzzle?" of a new puzzle (docs/features/data-import/unlisted-puzzles.md "On the add form"): "Only me" never
 * makes a puzzle or a result everybody sees, everything else goes the way it always went.
 */
final class AddFormWhoSeesTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string NAME = 'Zq Orchard in Fog';
    private const string EAN = '4005556999972';
    private const array SPEED = ['mode' => 'speed_puzzling', 'timeHours' => '1', 'timeMinutes' => '7', 'timeSeconds' => '20', 'finishedAt' => '12.07.2026'];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testEverybodyIsChosenAndTheQuestionIsAskedInEveryMode(): void
    {
        $browser = $this->signedIn();

        foreach (['/en/puzzle-add', '/en/puzzle-add?mode=relax', '/en/puzzle-add?mode=collection'] as $url) {
            $page = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame('everybody', $page->filter('input[name="puzzle_for"][checked]')->attr('value'), $url);
            self::assertTrue(self::isShown($page, 'who-sees-puzzle'), $url);
            self::assertSame('everybody', $page->filter('.result-form')->attr('data-puzzle-for'), $url);
            self::assertFalse(self::isShown($page, 'who-sees-puzzle-no-result'), $url);
            self::assertCount(0, $page->filter('[data-testid="who-sees-puzzle-no-result"][autofocus]'), $url);
            // Both names of the photo, each with its mark, and why a field is pale
            self::assertSame(['Photo of the picture or puzzle box*', 'Picture optional'], $page->filter('label[for="puzzle_add_form_puzzlePhoto"] .who-words > span')->each(static fn (Crawler $name): string => $name->text()));
            self::assertSame('Only for puzzles in the puzzle database.', $page->filter('[data-testid="add-form-artists"] > .who-words > .who-words-me')->text());
            // What of the form is pale with "Only me": everything a solve only the player sees has no room for
            foreach (['[data-puzzle-add-form-target="unboxedSection"]', '[data-testid="hidden-until"]', '[data-puzzle-add-form-target="competitionSection"]', '.own-fields-area', '.copuzzler-name', '#puzzle_add_form_finishedPuzzlesPhoto', '[name="puzzle_add_form[unfinished]"]'] as $withoutRoom) {
                self::assertNotCount(0, $page->filter($withoutRoom), $withoutRoom);
                self::assertNotNull($page->filter($withoutRoom)->closest('[data-who-sees-puzzle-target="off"]'), $withoutRoom);
            }

            // The comment is the player's own until the match
            self::assertStringContainsString('Once you match the puzzle, it is public', $page->filter('[data-testid="only-me-comment-help"]')->text());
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

    public function testASolveWithATimeIsKeptForThePlayerAloneWithoutWhatHasNoRoom(): void
    {
        $browser = $this->signedIn();
        $before = $this->publicCounts();

        // Everything a page sends along pale: an event nobody can pick, "I didn't finish", a photo of the result, "not yet"
        [$ids] = $this->post($browser, [
            'puzzle_for' => 'me',
            'group_players' => ['#PLAYER2', '#ADMIN', 'Zq Alva'],
            'team_name' => 'Zq Pack',
            'hidden_until' => ['on' => '1', 'mode' => 'manual'],
        ], [
            ...self::SPEED,
            'puzzlePiecesCount' => '',
            'firstAttempt' => '1',
            'unboxed' => '1',
            'unfinished' => '1',
            'competition' => 'no-such-event',
            'comment' => ' With rain outside ',
        ], withPhoto: false);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $ids['new_puzzle_id']);

        $solve = $this->solve();
        self::assertSame([4040, '2026-07-12', 'team', true, 'With rain outside', null], [$solve['seconds_to_solve'], $solve['solved_on'], $solve['puzzling_type'], $solve['first_attempt'], $solve['comment'], $solve['import_row_id']]);
        // By the names the picker shows: a private player is their code - without the "#", a guest like the others
        self::assertSame(['PLAYER2', 'Admin User', 'Zq Alva'], $solve['people']);
        self::assertSame($before, $this->publicCounts());

        $page = $browser->followRedirect();
        self::assertStringContainsString('Saved. Only you see this solve.', $page->filter('body')->text());
        self::assertStringContainsString(self::NAME, $page->filter('h1')->text());

        // The same form again (a double tap): still one puzzle with one solve
        $this->post($browser, ['puzzle_for' => 'me', 'group_players' => ['Zq Alva', 'Zq Bo'], ...$ids], [...self::SPEED, 'puzzlePiecesCount' => ''], withPhoto: false);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $ids['new_puzzle_id']);
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM unlisted_result WHERE unlisted_puzzle_id = :id', ['id' => $ids['new_puzzle_id']]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, null|string}>
     */
    public static function relaxedSolves(): iterable
    {
        yield 'on a day' => [[], '2026-07-12'];
        yield 'the day forgotten' => [['no_remember_date' => '1'], null];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('relaxedSolves')]
    public function testARelaxedSolveHasNoTimeAndKeepsThePhotoOfTheBoxOnly(array $extra, null|string $day): void
    {
        $browser = $this->signedIn();
        $before = $this->publicCounts();

        [$ids] = $this->post($browser, ['puzzle_for' => 'me', ...$extra], [...self::SPEED, 'mode' => 'relax', 'firstAttempt' => '1']);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $ids['new_puzzle_id']);

        $solve = $this->solve();
        self::assertSame([null, $day, 'solo', false], [$solve['seconds_to_solve'], $solve['solved_on'], $solve['puzzling_type'], $solve['first_attempt']]);
        self::assertIsString($solve['picture_path']);
        self::assertStringStartsWith('private/', $solve['picture_path']);
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM unlisted_ownership WHERE unlisted_puzzle_id = :id', ['id' => $ids['new_puzzle_id']]), 'A solve says nothing about owning it');
        self::assertSame($before, $this->publicCounts());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'no time' => [[], ['timeHours' => '0', 'timeMinutes' => '0', 'timeSeconds' => '0'], 'Please enter the time'];
        yield 'no time, with the pale "I didn\'t finish"' => [[], ['timeHours' => '0', 'timeMinutes' => '0', 'timeSeconds' => '0', 'unfinished' => '1'], 'Please enter the time'];
        yield 'too much said' => [[], ['comment' => str_repeat('z', 501)], 'The comment is too long, at most 500 characters.'];
        yield 'too many people' => [['group_players' => array_map(static fn (int $number): string => 'Zq ' . $number, range(1, 16))], [], 'At most 15 people fit here.'];
        yield 'too long a name' => [['group_players' => [str_repeat('z', 101)]], [], 'One of the names is too long, at most 100 characters.'];
    }

    /**
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $fields
     */
    #[DataProvider('mistakes')]
    public function testAMistakeIsSaidAndNothingIsSaved(array $extra, array $fields, string $said): void
    {
        $browser = $this->signedIn();
        $before = $this->publicCounts();

        [, $page] = $this->post($browser, ['puzzle_for' => 'me', ...$extra], [...self::SPEED, ...$fields]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($said, $page->filter('.result-form')->text());
        self::assertSame('me', $page->filter('.result-form')->attr('data-puzzle-for'));
        self::assertTrue(self::isShown($page, 'who-sees-puzzle'));
        self::assertNotEmpty($page->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value'));
        self::assertSame($before, $this->publicCounts());
        self::assertSame(0, $this->unlisted());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedSaves(): iterable
    {
        yield 'a solve' => [[...self::SPEED, 'comment' => str_repeat('z', 501)]];
        yield 'into a collection' => [['mode' => 'collection', 'collection' => '']];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('refusedSaves')]
    public function testWhatWasTypedIntoPaleFieldsIsThereAgainAfterARefusedSave(array $fields): void
    {
        $browser = $this->signedIn();
        $photo = tempnam(sys_get_temp_dir(), 'finished-photo-');
        self::assertIsString($photo);
        copy(__DIR__ . '/../../public/apple-touch-icon.png', $photo);

        [, $page] = $this->post($browser, [
            'puzzle_for' => 'me',
            'puzzle_artists' => ['new:Zq Painter'],
            'team_name' => 'Zq Pack',
            'group_players' => ['Zq Alva'],
            'hidden_until' => ['on' => '1', 'mode' => 'manual'],
        ], [
            'alternativeNames' => [['name' => 'Zq Obstgarten', 'language' => 'de']],
            'nameLanguage' => 'fr',
            'unboxed' => '1',
            'unfinished' => '1',
            'competition' => CompetitionFixture::COMPETITION_WJPC_2024,
            ...$fields,
        ], files: ['finishedPuzzlesPhoto' => new UploadedFile($photo, 'finished.png', 'image/png', null, true)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('me', $page->filter('.result-form')->attr('data-puzzle-for'));
        self::assertSame(0, $this->unlisted());

        self::assertSame(['new:Zq Painter'], $page->filter('select[name="puzzle_artists[]"] option[selected]')->each(static fn (Crawler $artist): string => (string) $artist->attr('value')));
        self::assertSame('Zq Obstgarten', $page->filter('input[name="puzzle_add_form[alternativeNames][0][name]"]')->attr('value'));
        self::assertSame('fr', $page->filter('select[name="puzzle_add_form[nameLanguage]"] option[selected]')->attr('value'));
        self::assertSame('Zq Pack', $page->filter('input[name="team_name"]')->attr('value'));
        self::assertSame(CompetitionFixture::COMPETITION_WJPC_2024, $page->filter('input[name="puzzle_add_form[competition]"]')->attr('value'));
        self::assertNotEmpty($page->filter('input[name="photo_stash[finishedPuzzlesPhoto]"]')->attr('value'));

        foreach (['puzzle_add_form[unboxed]', 'puzzle_add_form[unfinished]', 'hidden_until[on]'] as $switch) {
            self::assertCount(1, $page->filter('input[type="checkbox"][name="' . $switch . '"][checked]'), $switch);
        }
    }

    public function testASecondSolveOfTheSamePuzzleJoinsItAndTheSameOneIsSaid(): void
    {
        $browser = $this->signedIn();
        [$ids] = $this->post($browser, ['puzzle_for' => 'me'], self::SPEED, withPhoto: false);
        $this->post($browser, ['puzzle_for' => 'me'], [...self::SPEED, 'timeMinutes' => '2'], withPhoto: false);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $ids['new_puzzle_id']);

        [, $page] = $this->post($browser, ['puzzle_for' => 'me'], self::SPEED, withPhoto: false);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This solve is here already, with the same day and the same time.', $page->filter('.result-form')->text());
        self::assertSame(1, $this->unlisted());
        self::assertSame(2, $this->database()->fetchOne('SELECT COUNT(*) FROM unlisted_result WHERE unlisted_puzzle_id = :id', ['id' => $ids['new_puzzle_id']]));
    }

    public function testAPuzzleTheyMatchedBeforeTakesNoSolveAndTheFormNamesItsMatch(): void
    {
        $browser = $this->signedIn();
        [$ids] = $this->post($browser, ['puzzle_for' => 'me'], self::SPEED, withPhoto: false);
        $this->database()->executeStatement('UPDATE unlisted_puzzle SET paired_puzzle_id = :puzzle WHERE id = :id', ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'id' => $ids['new_puzzle_id']]);
        $match = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        self::assertIsString($match);

        [, $page] = $this->post($browser, ['puzzle_for' => 'me'], [...self::SPEED, 'timeMinutes' => '2'], withPhoto: false);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('matched it with “' . $match . '” from the puzzle database', $page->filter('.result-form')->text());
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM unlisted_result WHERE unlisted_puzzle_id = :id', ['id' => $ids['new_puzzle_id']]));
    }

    public function testAfterACorrectedNameThePlayerHearsThatTheFirstPuzzleIsStillThere(): void
    {
        $browser = $this->signedIn();
        [$ids] = $this->post($browser, ['puzzle_for' => 'me'], [...self::SPEED, 'puzzle' => 'Zq <b>Orchrad</b>'], withPhoto: false);
        $this->post($browser, ['puzzle_for' => 'me', ...$ids], self::SPEED, withPhoto: false);
        self::assertResponseRedirects();

        $page = $browser->followRedirect();
        self::assertStringContainsString('“Zq <b>Orchrad</b>” is still one of your unlisted puzzles too.', $page->filter('body')->text());
        self::assertSame(1, $this->unlisted());
        self::assertSame(4040, $this->solve()['seconds_to_solve']);
    }

    public function testThePuzzleSavedWithoutItsSolveGetsItWithTheNextSaveAndIsNamedAfterANewName(): void
    {
        $browser = $this->signedIn();
        [$ids] = $this->post($browser, ['puzzle_for' => 'me'], self::SPEED, withPhoto: false);

        // As if the second step had failed: the puzzle is there, its solve is not
        $solveIsGone = fn (): int|string => $this->database()->executeStatement('DELETE FROM unlisted_result WHERE unlisted_puzzle_id = :id', ['id' => $ids['new_puzzle_id']]);
        $solveIsGone();
        $this->post($browser, ['puzzle_for' => 'me', ...$ids], self::SPEED, withPhoto: false);
        self::assertResponseRedirects('/en/unlisted-puzzles/' . $ids['new_puzzle_id']);
        self::assertSame(4040, $this->solve()['seconds_to_solve']);

        $solveIsGone();
        $this->post($browser, ['puzzle_for' => 'me', ...$ids], [...self::SPEED, 'puzzle' => 'Zq Orchard in Rain'], withPhoto: false);
        self::assertResponseRedirects();
        $page = $browser->followRedirect();
        self::assertStringContainsString('Zq Orchard in Rain', $page->filter('h1')->text());
        self::assertStringContainsString('01:07:20', $page->filter('[data-testid="unlisted-result"]')->text());
        self::assertStringContainsString('“' . self::NAME . '” is still one of your unlisted puzzles too.', $page->filter('body')->text());
    }

    public function testNothingThatJudgesAPublicResultStopsAPrivateSolve(): void
    {
        $browser = $this->signedIn();
        // 500 pieces in a minute, the same twice as a first try, and the upload of a pale photo that is long gone
        $fast = [...self::SPEED, 'timeHours' => '0', 'timeMinutes' => '1', 'timeSeconds' => '0', 'firstAttempt' => '1'];
        $gone = ['photo_stash' => ['finishedPuzzlesPhoto' => '018d0000-0000-7000-8000-00000000dead']];

        [, $page] = $this->post($browser, $gone, $fast);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Your photo could not be kept this time', $page->filter('.result-form')->text(), 'With "Everybody" the player has to hear it');

        foreach (['12.07.2026', '13.07.2026'] as $day) {
            $this->post($browser, ['puzzle_for' => 'me', ...$gone], [...$fast, 'finishedAt' => $day]);
            self::assertResponseRedirects();
        }

        self::assertSame(1, $this->unlisted());
        self::assertSame(2, $this->database()->fetchOne('SELECT COUNT(*) FROM unlisted_result result JOIN unlisted_puzzle puzzle ON puzzle.id = result.unlisted_puzzle_id WHERE puzzle.name = :name AND seconds_to_solve = 60 AND first_attempt', ['name' => self::NAME]));
    }

    public function testTheTimeOfAStopwatchIsRefusedAndNothingIsLost(): void
    {
        $browser = $this->signedIn();
        $address = '/en/save-stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED;
        $form = $browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertFalse(self::isShown($form, 'who-sees-puzzle'), 'Asked for a collection only');
        self::assertSame('true', $form->filter('.result-form')->attr('data-who-sees-puzzle-collection-only-value'));
        self::assertCount(0, $form->filter('[data-puzzle-add-form-target="unboxedSection"][data-who-sees-puzzle-target]'));
        $before = $this->publicCounts();

        foreach (['speed_puzzling', 'relax'] as $mode) {
            [, $page] = $this->post($browser, ['puzzle_for' => 'me'], [...self::SPEED, 'mode' => $mode], address: $address);
            self::assertResponseStatusCodeSame(422);
            // Said once, in the notice with its two ways out, and the page opens there
            self::assertSame(1, substr_count($page->filter('body')->text(), 'The time of the stopwatch cannot go to a puzzle only you see yet.'));
            self::assertTrue(self::isShown($page, 'who-sees-puzzle-no-result'));
            self::assertCount(1, $page->filter('[data-testid="who-sees-puzzle-no-result"][autofocus][tabindex="-1"]'));
            self::assertCount(0, $page->filter('.result-form > .alert, .result-form > .invalid-feedback'));
            self::assertFalse(self::isShown($page, 'who-sees-puzzle'));
            self::assertSame(self::NAME, $page->filter('#puzzle_add_form_puzzle')->attr('value'));
            self::assertNotEmpty($page->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value'));
        }

        self::assertSame($before, $this->publicCounts());
        self::assertSame(0, $this->unlisted());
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
     * @param array<string, UploadedFile> $files
     *
     * @return array{array{time_id: string, new_puzzle_id: string}, Crawler}
     */
    private function post(KernelBrowser $browser, array $extra, array $fields = [], bool $withPhoto = true, string $address = '/en/puzzle-add', array $files = []): array
    {
        $page = $browser->request('GET', $address . '?mode=collection');
        self::assertResponseIsSuccessful();
        $ids = [
            'time_id' => (string) $page->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $page->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];

        if ($withPhoto) {
            $photo = tempnam(sys_get_temp_dir(), 'box-photo-');
            self::assertIsString($photo);
            copy(__DIR__ . '/../../public/apple-touch-icon.png', $photo);
            $files['puzzlePhoto'] = new UploadedFile($photo, 'box.png', 'image/png', null, true);
        }

        return [$ids, $browser->request('POST', $address, ['puzzle_add_form' => $this->fields($page, $fields), ...$ids, ...$extra], $files === [] ? [] : ['puzzle_add_form' => $files])];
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

    /**
     * The only solve of the puzzle
     *
     * @return array<string, mixed>
     */
    private function solve(): array
    {
        $solves = $this->database()->fetchAllAssociative('SELECT result.*, puzzle.picture_path FROM unlisted_result result JOIN unlisted_puzzle puzzle ON puzzle.id = result.unlisted_puzzle_id WHERE puzzle.name = :name', ['name' => self::NAME]);
        self::assertCount(1, $solves);

        self::assertIsString($solves[0]['people']);

        return [...$solves[0], 'people' => json_decode($solves[0]['people'], true)];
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
