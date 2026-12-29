<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\ScriptHarnessProcess;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Keep the other one as the box picture" on the merge review (docs/features/puzzle-pictures.md, "Merges"): what is offered,
 * how the offer follows what is picked, and what is sent. What the merge does with it: MergePuzzlePicturesTest.
 */
final class MergeKeepsBothPicturesTest extends WebTestCase
{
    private const string SCRIPT = __DIR__ . '/../../merge-review-harness.mjs';

    private const string FORM = 'puzzle_merge_review_form';

    private const string URL = '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING;

    // The first one stays: the fixture's most solved of them
    private const array PUZZLES = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01];

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // The pictures live in the test's in-memory storage
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::SCRIPT);
        parent::tearDownAfterClass();
    }

    public function testWithTwoPicturesTheTickMeansTheOtherOne(): void
    {
        $this->pictures(['first.jpg', 'second.jpg']);

        $steps = $this->taps([
            $this->tick(1),
            $this->main(1),
            $this->tick(0),
            $this->photo(true),
            $this->tick(1),
            $this->tick(0),
            $this->photo(false),
        ]);

        self::assertSame([
            // Never ticked by itself
            [['- | Keep the other one as the box picture | first.jpg | second.jpg'], []],
            [['x | Keep the other one as the box picture | first.jpg | second.jpg'], [self::PUZZLES[1]]],
            // Another main picture: the tick stays, on the one that is the other one now
            [['x | Keep the other one as the box picture | second.jpg | first.jpg'], [self::PUZZLES[0]]],
            [['- | Keep the other one as the box picture | second.jpg | first.jpg'], []],
            // Beside a new photo none of them is the main picture
            [['- | Keep this one as the box picture | blob:new-photo | first.jpg', '- | Keep this one as the box picture | blob:new-photo | second.jpg'], []],
            [['- | Keep this one as the box picture | blob:new-photo | first.jpg', 'x | Keep this one as the box picture | blob:new-photo | second.jpg'], [self::PUZZLES[1]]],
            // One at most
            [['x | Keep this one as the box picture | blob:new-photo | first.jpg', '- | Keep this one as the box picture | blob:new-photo | second.jpg'], [self::PUZZLES[0]]],
            // The photo is out again: that one is the main picture now, its tick goes
            [['- | Keep the other one as the box picture | first.jpg | second.jpg'], []],
        ], $steps);
    }

    public function testWithThreePicturesTheTickBelongsToOneOfThem(): void
    {
        $this->pictures(['first.jpg', 'second.jpg', 'third.jpg']);

        $steps = $this->taps([$this->tick(1), $this->main(2), $this->main(1)]);

        self::assertSame([
            [['- | Keep this one as the box picture | first.jpg | second.jpg', '- | Keep this one as the box picture | first.jpg | third.jpg'], []],
            [['x | Keep this one as the box picture | first.jpg | second.jpg', '- | Keep this one as the box picture | first.jpg | third.jpg'], [self::PUZZLES[1]]],
            [['- | Keep this one as the box picture | third.jpg | first.jpg', 'x | Keep this one as the box picture | third.jpg | second.jpg'], [self::PUZZLES[1]]],
            [['- | Keep this one as the box picture | second.jpg | first.jpg', '- | Keep this one as the box picture | second.jpg | third.jpg'], []],
        ], $steps);
    }

    public function testTheOnlyPictureIsOfferedBesideANewPhoto(): void
    {
        $this->pictures(['first.jpg', null]);

        self::assertSame([
            [[], []],
            [['- | Keep the old one as the box picture | blob:new-photo | first.jpg'], []],
            [['x | Keep the old one as the box picture | blob:new-photo | first.jpg'], [self::PUZZLES[0]]],
            [[], []],
        ], $this->taps([$this->photo(true), $this->tick(0), $this->photo(false)]));
    }

    public function testItSaysWhatHappensToTheBoxPictureOfNow(): void
    {
        $this->pictures(['first.jpg', 'second.jpg']);
        PuzzlePictureSeeding::picture($this->database, self::PUZZLES[1], 'box-of-second.jpg');

        // Without a choice the merged puzzle takes the box picture of the puzzle that goes - or of the one that stays
        $steps = $this->runScript([['tap' => 'input[name="' . self::FORM . '[survivorPuzzleId]"][value="' . self::PUZZLES[1] . '"]']]);

        self::assertSame(['box-of-second.jpg', 'box-of-second.jpg'], array_column($steps, 'boxNow'));
        self::assertSame([
            ['- | Keep the other one as the box picture | first.jpg | second.jpg | The current box picture is kept, but not shown.'],
            ['- | Keep the other one as the box picture | first.jpg | second.jpg | The current box picture goes to the history.'],
        ], array_column($steps, 'rows'));
    }

    public function testAHiddenPictureIsNoneToKeep(): void
    {
        $this->pictures(['first.jpg', 'second.jpg']);
        $this->database->update('puzzle', ['hide_image_until' => '2099-01-01 00:00:00'], ['id' => self::PUZZLES[1]]);

        $this->browser->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-merge-review-target="boxOffer"]');
        self::assertSelectorTextContains('[data-role="box-picture-hidden"]', 'A box picture can be added once this puzzle is shown to everybody.');
    }

    public function testAnotherBoxPictureMeanwhileIsShownBeforeTheMergeGoesThrough(): void
    {
        $this->pictures(['first.jpg', 'second.jpg']);
        PuzzlePictureSeeding::picture($this->database, self::PUZZLES[0], 'box-of-first.jpg');
        $fields = $this->fields($this->browser->request('GET', self::URL));
        $this->database->executeStatement("UPDATE puzzle_picture SET path = 'a-newer-box.jpg' WHERE path = 'box-of-first.jpg'");

        $crawler = $this->browser->request('POST', self::URL, [self::FORM => ['keptAsBoxPuzzleId' => self::PUZZLES[1]] + $fields]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[data-controller~="merge-review"]', 'The box picture was changed while you were editing the puzzle.');
        self::assertStringContainsString('a-newer-box.jpg', (string) $crawler->filter('[data-role="box-picture-now"] img')->attr('src'));
        $fields = $this->fields($crawler);
        self::assertSame(self::PUZZLES[1], $fields['keptAsBoxPuzzleId'] ?? null, 'still ticked');

        // Sent again, it is a decision about the one shown now
        $this->browser->request('POST', self::URL, [self::FORM => $fields]);

        self::assertResponseRedirects('/admin/puzzle-merge-requests');
        [$box] = PuzzlePictureSeeding::rows($this->database, self::PUZZLES[0]);
        self::assertSame('picture second.jpg', self::getContainer()->get(Filesystem::class)->read($box['path']));

        // Its line in the history shows both and brings the replaced one back
        $this->browser->request('GET', '/admin/puzzles/' . self::PUZZLES[0] . '/history');
        self::assertSelectorTextContains('main', 'Use as the box picture');
        self::assertStringContainsString('a-newer-box.jpg', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @param list<null|string> $names
     */
    private function pictures(array $names): void
    {
        foreach ($names as $index => $name) {
            $this->database->update('puzzle', ['image' => $name, 'image_ratio' => 1.4, 'hide_until' => null, 'hide_image_until' => null], ['id' => self::PUZZLES[$index]]);

            if ($name !== null) {
                self::getContainer()->get(Filesystem::class)->write($name, 'picture ' . $name);
            }
        }

        $this->database->update(
            'puzzle_merge_request',
            ['reported_duplicate_puzzle_ids' => json_encode(array_slice(self::PUZZLES, 0, count($names)), JSON_THROW_ON_ERROR)],
            ['id' => PuzzleReportFixture::MERGE_REQUEST_PENDING],
        );
    }

    /**
     * @param list<array<string, mixed>> $steps
     *
     * @return list<array{mixed, mixed}> the rows on the screen and what would be sent, before the first and after each step
     */
    private function taps(array $steps): array
    {
        return array_map(static fn (array $says): array => [$says['rows'] ?? null, $says['sent'] ?? null], $this->runScript($steps));
    }

    /**
     * @param list<array<string, mixed>> $steps
     *
     * @return list<array<mixed>>
     */
    private function runScript(array $steps): array
    {
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $answers = ScriptHarnessProcess::run(self::SCRIPT, ['html' => $crawler->filter('form[data-controller~="merge-review"]')->outerHtml(), 'steps' => $steps]);
        self::assertIsArray($answers);

        return array_values(array_filter($answers, is_array(...)));
    }

    /**
     * @return array<mixed>
     */
    private function fields(Crawler $crawler): array
    {
        $fields = $crawler->filter('form[data-controller~="merge-review"]')->form()->getPhpValues()[self::FORM] ?? null;
        self::assertIsArray($fields);

        return $fields;
    }

    /**
     * @return array{tap: string}
     */
    private function tick(int $index): array
    {
        return ['tap' => '[data-merge-review-target="boxRow"] input[value="' . self::PUZZLES[$index] . '"]'];
    }

    /**
     * @return array{tap: string}
     */
    private function main(int $index): array
    {
        return ['tap' => '[data-merge-review-target="imageRadio"][value="' . self::PUZZLES[$index] . '"]'];
    }

    /**
     * @return array{photo: bool}
     */
    private function photo(bool $added): array
    {
        return ['photo' => $added];
    }
}
