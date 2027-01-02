<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AwardXpForSolvingTime;
use SpeedPuzzling\Web\MessageHandler\AwardXpForSolvingTimeHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "What did you solve?" on a puzzle that comes in bags (docs/features/bag-question.md): the result goes to the bag, and never
 * to the whole when "One bag" was said.
 */
final class BagQuestionTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string WHOLE = PuzzleFixture::PUZZLE_9000;
    private const string BAG_A = PuzzleFixture::PUZZLE_500_01;
    private const string BAG_B = PuzzleFixture::PUZZLE_500_02;
    private const string ADD = '/en/puzzle-add/' . self::WHOLE;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testEverybodyIsAskedUnlessItIsSwitchedOff(): void
    {
        // The default
        $browser = $this->browser();
        $this->bags();
        $asked = $browser->request('GET', self::ADD);
        self::assertCount(1, $asked->filter('[data-testid="bag-question"]'));
        self::assertGreaterThan(0, $asked->filter('label[for$="_finishedPuzzlesPhoto"] .field-star')->count(), 'the star a new bag needs');
        self::assertNotNull($asked->filter('[data-bag-photo]')->attr('hidden'), 'who sees the photo is said with a new bag only');

        $this->overrideFeatureFlagEnvValue('BAG_QUESTION', 'nobody');
        $page = $browser->request('GET', self::ADD);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="bag-question"], [data-controller="bag-question"], label[for$="_finishedPuzzlesPhoto"] .field-star, [data-bag-photo]'));
        $browser->request('GET', '/en/bag-question/' . self::WHOLE);
        self::assertResponseStatusCodeSame(204);
    }

    public function testOnlyABigPuzzleWithoutABoxOfOtherPuzzlesIsAskedAbout(): void
    {
        $browser = $this->browser();
        self::assertCount(0, $browser->request('GET', '/en/puzzle-add/' . self::BAG_A)->filter('[data-testid="bag-question"]'));

        // Nobody added a bag yet: it can only be a new one
        $first = $browser->request('GET', self::ADD);
        self::assertCount(1, $first->filter('[data-testid="bag-question"]'));
        self::assertCount(0, $first->filter('input[name="bag"]'));
        self::assertCount(0, $first->filter('input[name="bag_answer"][checked]'), 'nothing is chosen for the player');

        // A calendar: its doors are no bags
        $this->box([self::BAG_A => 'Day 1', self::BAG_B => 'Day 2'], names: ['Winter One', 'Winter Two']);
        self::assertCount(0, $browser->request('GET', self::ADD)->filter('[data-testid="bag-question"]'));
    }

    public function testWithoutAnAnswerTheWholeIsSavedAsAlways(): void
    {
        $browser = $this->browser();
        $this->bags();

        self::assertSame(self::WHOLE, $this->savedOn($browser, []));
        self::assertSame(self::WHOLE, $this->savedOn($browser, ['bag_answer' => 'whole', 'bag' => self::BAG_A], minutes: '41'));
    }

    public function testAKnownBagGetsTheResultAndThePageLeadsToTheNextOne(): void
    {
        $browser = $this->browser();
        $this->bags();

        self::assertSame(self::BAG_A, $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => self::BAG_A]));
        $done = $browser->followRedirect();
        $card = $done->filter('[data-testid="bags-after"]');
        self::assertCount(1, $card);
        self::assertStringContainsString('1 bag solved', $card->text());
        self::assertCount(0, $card->filter('.progress-line'), 'how many bags there are is not known');
        self::assertStringNotContainsString('Add another solve', $done->filter('.rp-next')->text());

        // Somebody who has some of the bags gets "One bag" chosen, and may not save it without saying which
        $next = $browser->request('GET', (string) $card->filter('a')->attr('href'));
        self::assertNotNull($next->filter('#bag_answer_bag')->attr('checked'));
        self::assertCount(1, $next->filter('input[name="bag"][data-solved]'));
        $before = $this->results();
        $refused = $this->post($browser, ['bag_answer' => 'bag'], minutes: '42');
        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->results());
        self::assertSame('Tap your bag.', $refused->filter('#bag_error')->text());
        self::assertStringNotContainsString('Tap your bag.', $refused->filter('.alert')->text(''));
        $this->assertStillAboutTheWhole($refused);
        self::assertSame('3000', $refused->filter('#bag_pieces')->attr('value'), 'still suggested');
    }

    public function testTheNumberOfBagsIsSaidWhenTheirPiecesAddUp(): void
    {
        $browser = $this->browser();
        $this->bags(pieces: 4500);
        self::assertCount(0, $browser->request('GET', self::ADD)->filter('#bag_new'), 'nothing is missing');

        $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => self::BAG_A]);
        self::assertStringContainsString('1 of 2 bags', $browser->followRedirect()->filter('[data-testid="bags-after"] .progress-line')->text());

        $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => self::BAG_B], minutes: '41');
        $last = $browser->followRedirect()->filter('[data-testid="bags-after"]');
        self::assertStringContainsString('All 2 bags solved!', $last->text());
        self::assertStringContainsString('Total time', $last->text());
        self::assertCount(0, $last->filter('a'));

        // Nothing is left: the next time nobody is taken to "One bag"
        self::assertCount(0, $browser->request('GET', self::ADD)->filter('input[name="bag_answer"][checked]'));
    }

    public function testANewBagIsAddedOnceWithWhatTheWholeKnows(): void
    {
        $browser = $this->browser();
        $this->database()->executeStatement("UPDATE puzzle SET name = 'The Great Harbour', ean = '4005556174904' WHERE id = :id", ['id' => self::WHOLE]);

        $bagId = $this->savedOn($browser, ['bag_answer' => 'bag', 'bag_label' => 'bag c', 'bag_pieces' => '3 000'], photo: true);
        $bag = $this->database()->fetchAssociative('SELECT name, pieces_count, ean, manufacturer_id, image IS NOT NULL AS pictured FROM puzzle WHERE id = :id', ['id' => $bagId]);
        $brand = $this->database()->fetchOne('SELECT manufacturer_id FROM puzzle WHERE id = :id', ['id' => self::WHOLE]);
        self::assertSame(['name' => 'The Great Harbour, Bag C', 'pieces_count' => 3000, 'ean' => '4005556174904', 'manufacturer_id' => $brand, 'pictured' => true], $bag);
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = NULL WHERE puzzle_id = :id', ['id' => $bagId]);
        self::assertSame('Bag C done!', $browser->followRedirect()->filter('h1')->text());

        // Waiting for a moderator it is among the bags already; typed again it is that one, also without a photo
        $again = $browser->request('GET', self::ADD);
        self::assertSame([$bagId], $again->filter('input[name="bag"][data-mark="C"]')->extract(['value']));
        self::assertSame($bagId, $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => 'c', 'bag_pieces' => '3000'], minutes: '41'));

        // Nothing printed: one word for its picture is a bag too, and comes back as one
        $castle = $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => 'castle', 'bag_pieces' => '3000'], minutes: '43', photo: true);
        self::assertSame([$castle], $browser->request('GET', self::ADD)->filter('input[name="bag"][data-mark="castle"]')->extract(['value']));
    }

    public function testAFirstSolveOfABagEarnsItsXp(): void
    {
        $browser = $this->browser();
        $this->bags();
        $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => self::BAG_A]);
        $timeId = basename((string) $browser->getResponse()->headers->get('Location'));

        // Counted in the background
        (self::getContainer()->get(AwardXpForSolvingTimeHandler::class))(new AwardXpForSolvingTime($timeId));
        $points = $this->database()->fetchOne("SELECT COALESCE(SUM(amount), 0) FROM xp_entry WHERE solving_time_id = :id", ['id' => $timeId]);
        self::assertGreaterThan(0, $points);
    }

    public function testWhatIsMissingOfANewBagIsSaidAtItsField(): void
    {
        $browser = $this->browser();
        $before = $this->results();

        $empty = $this->post($browser, ['bag_answer' => 'bag', 'bag_label' => ' ', 'bag_pieces' => '9000']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $empty->filter('#bag_label_error'));
        self::assertSame('Enter a number from 10 to 8999.', $empty->filter('#bag_pieces_error')->text());
        self::assertSame('9000', $empty->filter('#bag_pieces')->attr('value'));
        self::assertSame('#bag_label', $empty->filter('.form-end-wrong a')->attr('href'));
        $this->assertStillAboutTheWhole($empty);

        $noPhoto = $this->post($browser, ['bag_answer' => 'bag', 'bag_label' => 'C', 'bag_pieces' => '3000']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Add a photo of the finished bag', $noPhoto->filter('[data-puzzle-add-form-target="commonSection"]')->text());
        self::assertSame('C', $noPhoto->filter('#bag_label')->attr('value'));
        $this->assertStillAboutTheWhole($noPhoto);
        self::assertSame($before, $this->results());
        self::assertSame(0, $this->database()->fetchOne("SELECT count(*) FROM puzzle WHERE name LIKE '%, Bag C'"));
    }

    public function testAnAnswerAboutAnotherPuzzleMeansNothing(): void
    {
        $browser = $this->browser();
        $this->bags();

        self::assertSame(PuzzleFixture::PUZZLE_6000, $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => self::BAG_A], puzzle: PuzzleFixture::PUZZLE_6000));
        // A puzzle that is no bag of this one
        $this->post($browser, ['bag_answer' => 'bag', 'bag' => PuzzleFixture::PUZZLE_1000_01], minutes: '44');
        self::assertResponseStatusCodeSame(422);
    }

    public function testAPuzzleNobodyIsAskedAboutGetsNoBag(): void
    {
        $browser = $this->browser();
        $new = ['bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => 'C', 'bag_pieces' => '100'];
        $this->database()->executeStatement('UPDATE puzzle SET pieces_count = 3000 WHERE id = :id', ['id' => self::BAG_A]);
        $puzzles = $this->database()->fetchOne('SELECT count(*) FROM puzzle');

        self::assertSame(self::BAG_A, $this->savedOn($browser, ['bag_of' => self::BAG_A] + $new, photo: true, puzzle: self::BAG_A), 'too small');
        $this->box([self::BAG_A => 'Day 1', self::BAG_B => 'Day 2'], names: ['Winter One', 'Winter Two']);
        self::assertSame(self::WHOLE, $this->savedOn($browser, $new, minutes: '41', photo: true), 'a calendar');
        self::assertSame($puzzles, $this->database()->fetchOne('SELECT count(*) FROM puzzle'));
    }

    public function testASecretBagAndASecretPictureStaySecret(): void
    {
        $browser = $this->browser();
        $this->bags();
        $this->database()->executeStatement("UPDATE puzzle SET image = 'secret-bag-picture.jpg' WHERE id = :id", ['id' => self::BAG_A]);

        foreach (['hide_until', 'hide_image_until'] as $column) {
            $this->database()->executeStatement("UPDATE puzzle SET {$column} = '2999-01-01' WHERE id = :id", ['id' => self::BAG_A]);

            foreach ([self::ADD, '/en/bag-question/' . self::WHOLE] as $address) {
                $tiles = $browser->request('GET', $address)->filter('[data-testid="bag-question"]');
                self::assertSame(['B'], $tiles->filter('input[data-mark]')->extract(['data-mark']), $column . ' ' . $address);
                self::assertStringNotContainsString('secret-bag-picture', $tiles->html());
            }

            $this->post($browser, ['bag_answer' => 'bag', 'bag' => self::BAG_A]);
            self::assertResponseStatusCodeSame(422, 'not even by its id');
            $this->database()->executeStatement("UPDATE puzzle SET {$column} = NULL WHERE id = :id", ['id' => self::BAG_A]);
        }

        $this->database()->executeStatement("UPDATE puzzle SET hide_until = '2999-01-01', approved = false WHERE id = :id", ['id' => self::WHOLE]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/bag-question/' . self::WHOLE);
        self::assertResponseStatusCodeSame(404, (string) $browser->getResponse()->getContent());
    }

    public function testAnAnswerGivenBeforeTheSwitchWentOffIsStillNotTheWhole(): void
    {
        $browser = $this->browser('nobody');
        $this->bags();

        self::assertSame(self::BAG_A, $this->savedOn($browser, ['bag_answer' => 'bag', 'bag' => self::BAG_A]));
        self::assertCount(0, $browser->followRedirect()->filter('[data-testid="bags-after"]'));
    }

    /**
     * "Who can see this puzzle?" is about a new puzzle, "What did you solve?" about one of the database. The form may send both:
     * an answer given before another puzzle was picked means nothing
     */
    public function testAPuzzleIsNeverAskedBothWhoSeesItAndWhatWasSolvedOfIt(): void
    {
        $browser = $this->browser();
        $this->bags();
        $onlyMe = ['puzzle_for' => 'me'];

        // A bag, known or added here, is everybody's
        self::assertSame(self::BAG_A, $this->savedOn($browser, [...$onlyMe, 'bag_answer' => 'bag', 'bag' => self::BAG_A]));
        $newBag = [...$onlyMe, 'bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => 'C', 'bag_pieces' => '3000'];
        $withoutPhoto = $this->post($browser, $newBag, minutes: '41');
        self::assertResponseStatusCodeSame(422, 'it needs its photo like every puzzle everybody sees');
        $this->assertStillAboutTheWhole($withoutPhoto);
        self::assertSame('everybody', $withoutPhoto->filter('.result-form')->attr('data-puzzle-for'));
        self::assertNotNull($withoutPhoto->filter('[data-testid="who-sees-puzzle"]')->closest('.d-none'));
        $bagC = $this->savedOn($browser, $newBag, minutes: '41', photo: true);
        self::assertSame(1, $this->database()->fetchOne("SELECT count(*) FROM puzzle WHERE id = :id AND name LIKE '%, Bag C'", ['id' => $bagC]));
        self::assertSame(0, $this->privatePuzzles());

        // A new puzzle for the player alone is no bag, also with the answer about the one before it
        $before = $this->results();
        $private = [...$onlyMe, 'bag_answer' => 'bag', 'bag' => self::BAG_A];
        $refused = $this->post($browser, $private, minutes: 'x', puzzle: 'Zq Orchard in Fog');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('me', $refused->filter('.result-form')->attr('data-puzzle-for'));
        self::assertCount(0, $refused->filter('[data-testid="bag-question"]'));
        $this->post($browser, $private, minutes: '43', puzzle: 'Zq Orchard in Fog');
        self::assertResponseRedirects();
        self::assertSame(1, $this->privatePuzzles());
        self::assertSame($before, $this->results(), 'nobody else sees it');
    }

    public function testAResultMovesToABagInEditTime(): void
    {
        $browser = $this->browser();
        $this->bags();
        $this->savedOn($browser, []);
        $timeId = basename((string) $browser->getResponse()->headers->get('Location'));

        $page = $browser->request('GET', '/en/edit-time/' . $timeId);
        self::assertCount(1, $page->filter('[data-testid="bag-question"]'));
        self::assertCount(0, $page->filter('input[name="bag_answer"][checked], .bag-question__hint'), 'an edited result stays what it is');
        self::assertCount(1, $page->filter('[data-bag-photo][hidden]'));

        // A new bag needs a picture, the result has none
        $results = $this->results();
        $new = ['bag_of' => self::WHOLE, 'bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => 'C', 'bag_pieces' => '3000', 'bag_puzzle_id' => Uuid::uuid7()->toString()];
        $this->edit($browser, $page, $timeId, $new);
        self::assertResponseStatusCodeSame(422);
        $this->edit($browser, $page, $timeId, $new, photo: true);
        self::assertResponseRedirects();
        self::assertSame($new['bag_puzzle_id'], $this->puzzleOf($timeId));
        self::assertSame($results, $this->results(), 'moved, never a second result');
        $this->edit($browser, $page, $timeId, $new, photo: true);
        self::assertResponseRedirects();
        self::assertSame(1, $this->database()->fetchOne("SELECT count(*) FROM puzzle WHERE name LIKE '%, Bag C'"), 'sent twice');
        self::assertSame($new['bag_puzzle_id'], $this->puzzleOf($timeId));

        // ... its stored photo is enough for another one, and a known bag needs none
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET puzzle_id = :whole WHERE id = :id', ['whole' => self::WHOLE, 'id' => $timeId]);
        $second = ['bag_label' => 'D', 'bag_puzzle_id' => Uuid::uuid7()->toString()] + $new;
        $this->edit($browser, $page, $timeId, $second);
        self::assertResponseRedirects();
        self::assertSame($second['bag_puzzle_id'], $this->puzzleOf($timeId));

        $this->database()->executeStatement('UPDATE puzzle_solving_time SET puzzle_id = :whole WHERE id = :id', ['whole' => self::WHOLE, 'id' => $timeId]);
        $this->edit($browser, $page, $timeId, ['bag' => self::BAG_B] + $new);
        self::assertResponseRedirects();
        self::assertSame(self::BAG_B, $this->puzzleOf($timeId));
    }

    public function testTheIdOfAnotherPuzzleIsNeverTheNewBag(): void
    {
        $browser = $this->browser();
        $this->savedOn($browser, []);
        $timeId = basename((string) $browser->getResponse()->headers->get('Location'));
        $page = $browser->request('GET', '/en/edit-time/' . $timeId);
        $this->database()->executeStatement("UPDATE puzzle SET added_by_user_id = :other, approved = false, hide_until = '2999-01-01' WHERE id = :id", ['other' => PlayerFixture::PLAYER_ADMIN, 'id' => PuzzleFixture::PUZZLE_1000_01]);
        $this->database()->executeStatement('UPDATE puzzle SET added_by_user_id = :me WHERE id = :id', ['me' => PlayerFixture::PLAYER_REGULAR, 'id' => PuzzleFixture::PUZZLE_1000_02]);

        foreach (['C' => PuzzleFixture::PUZZLE_1000_01, 'D' => PuzzleFixture::PUZZLE_1000_02] as $label => $taken) {
            $before = $this->database()->fetchAssociative('SELECT * FROM puzzle WHERE id = :id', ['id' => $taken]);
            $this->edit($browser, $page, $timeId, ['bag_of' => self::WHOLE, 'bag_answer' => 'bag', 'bag' => 'new', 'bag_label' => $label, 'bag_pieces' => '3000', 'bag_puzzle_id' => $taken], photo: true);
            self::assertResponseRedirects();
            $bagId = $this->puzzleOf($timeId);
            self::assertNotSame($taken, $bagId, $label);
            $name = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $bagId]);
            self::assertIsString($name);
            self::assertStringEndsWith(', Bag ' . $label, $name);
            self::assertSame($before, $this->database()->fetchAssociative('SELECT * FROM puzzle WHERE id = :id', ['id' => $taken]));
            $this->database()->executeStatement('UPDATE puzzle_solving_time SET puzzle_id = :whole WHERE id = :id', ['whole' => self::WHOLE, 'id' => $timeId]);
        }
    }

    private function browser(null|string $setting = null): KernelBrowser
    {
        if ($setting !== null) {
            $this->overrideFeatureFlagEnvValue('BAG_QUESTION', $setting);
        }

        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->database()->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true WHERE id IN (:a, :b, :c, :d)', ['a' => self::WHOLE, 'b' => self::BAG_A, 'c' => self::BAG_B, 'd' => PuzzleFixture::PUZZLE_6000]);
        $this->database()->executeStatement('DELETE FROM puzzle_solving_time WHERE puzzle_id IN (:a, :b, :c)', ['a' => self::WHOLE, 'b' => self::BAG_A, 'c' => self::BAG_B]);

        return $browser;
    }

    private function bags(int $pieces = 3000): void
    {
        $this->box([self::BAG_A => 'Bag A', self::BAG_B => 'Bag B'], ['Harbour, Bag A', 'Harbour, Bag B'], $pieces);
    }

    /**
     * @param array<string, string> $labels
     * @param list<string> $names
     */
    private function box(array $labels, array $names, int $pieces = 3000): void
    {
        foreach (array_keys($labels) as $index => $puzzleId) {
            $this->database()->executeStatement('UPDATE puzzle SET name = :name, pieces_count = :pieces WHERE id = :id', ['name' => $names[$index], 'pieces' => $pieces, 'id' => $puzzleId]);
        }

        $places = array_map(static fn (string $puzzleId, string $label): PuzzleBoxPlace => new PuzzleBoxPlace($puzzleId, $label), array_keys($labels), $labels);
        PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [...$places, new PuzzleBoxPlace(self::WHOLE, wholeAsOne: true)], 'Harbour');
    }

    private function assertStillAboutTheWhole(Crawler $form): void
    {
        self::assertSame(self::WHOLE, $form->filter('[name="puzzle_add_form[puzzle]"]')->attr('value'));
        self::assertSame('', (string) $form->filter('[name="puzzle_add_form[puzzlePiecesCount]"]')->attr('value'));
        self::assertCount(0, $form->filter('[data-time-form-autocomplete-target="newPuzzle"] .invalid-feedback'), 'no mistake where nobody sees it');
        self::assertNotNull($form->filter('#bag_answer_bag')->attr('checked'));
    }

    /**
     * @param array<string, string> $answer
     * @return string The puzzle the result is on
     */
    private function savedOn(KernelBrowser $browser, array $answer, string $minutes = '40', bool $photo = false, string $puzzle = self::WHOLE): string
    {
        $form = $this->post($browser, $answer, $minutes, $photo, $puzzle);
        self::assertSame(302, $browser->getResponse()->getStatusCode(), implode(' | ', $form->filter('.invalid-feedback, .alert-danger')->each(static fn (Crawler $words): string => $words->text())));

        return $this->puzzleOf(basename((string) $browser->getResponse()->headers->get('Location')));
    }

    /**
     * @param array<string, string> $answer
     */
    private function post(KernelBrowser $browser, array $answer, string $minutes = '40', bool $photo = false, string $puzzle = self::WHOLE): Crawler
    {
        $page = $browser->request('GET', self::ADD);
        self::assertResponseIsSuccessful();

        return $browser->request('POST', self::ADD, [
            'time_id' => $page->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => $page->filter('input[name="new_puzzle_id"]')->attr('value'),
            'bag_of' => self::WHOLE,
            ...$answer,
            'puzzle_add_form' => [
                '_token' => $page->filter('[name="puzzle_add_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => $page->filter('[name="puzzle_add_form[brand]"]')->attr('value'),
                'puzzle' => $puzzle,
                'timeHours' => '9',
                'timeMinutes' => $minutes,
                'timeSeconds' => '0',
                'finishedAt' => '01.06.2024',
            ],
        ], $photo ? ['puzzle_add_form' => ['finishedPuzzlesPhoto' => self::photo()]] : []);
    }

    /**
     * @param array<string, string> $answer
     */
    private function edit(KernelBrowser $browser, Crawler $page, string $timeId, array $answer, bool $photo = false): void
    {
        $browser->request('POST', '/en/edit-time/' . $timeId, [
            ...$answer,
            'edit_puzzle_solving_time_form' => [
                '_token' => $page->filter('[name="edit_puzzle_solving_time_form[_token]"]')->attr('value'),
                'mode' => 'speed_puzzling',
                'brand' => $page->filter('[name="edit_puzzle_solving_time_form[brand]"]')->attr('value'),
                'puzzle' => self::WHOLE,
                'timeHours' => '9',
                'timeMinutes' => '40',
                'timeSeconds' => '0',
                'finishedAt' => '01.06.2024',
            ],
        ], $photo ? ['edit_puzzle_solving_time_form' => ['finishedPuzzlesPhoto' => self::photo()]] : []);
    }

    private static function photo(): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'bag-test-');
        $image = imagecreatetruecolor(60, 40);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'bag.jpg', 'image/jpeg', test: true);
    }

    private function puzzleOf(string $timeId): string
    {
        $puzzleId = $this->database()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsString($puzzleId);

        return $puzzleId;
    }

    private function privatePuzzles(): int
    {
        $count = $this->database()->fetchOne("SELECT count(*) FROM unlisted_puzzle WHERE name LIKE 'Zq %' OR name LIKE '%Bag C%'");
        self::assertIsInt($count);

        return $count;
    }

    private function results(): int
    {
        $count = $this->database()->fetchOne('SELECT count(*) FROM puzzle_solving_time');
        self::assertIsInt($count);

        return $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
