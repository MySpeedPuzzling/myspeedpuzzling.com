<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The box picture beside the main one on the puzzle's page (docs/features/puzzle-pictures.md) - there and nowhere else, and
 * never while the puzzle or its picture is hidden.
 */
final class PuzzlePageBoxPictureTest extends WebTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_01;
    private const string URL = '/en/puzzle/' . self::PUZZLE;
    private const string MAIN = 'main-picture.jpg';
    private const string BOX = '0123456789abcdef0123456789abcdef.jpg';
    private const string SECOND = '.puzzle-head-box.gallery > .puzzle-head-second, .gallery .puzzle-head-box > .puzzle-head-second';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, image = :main WHERE id = :id', ['main' => self::MAIN, 'id' => self::PUZZLE]);
    }

    public function testItStandsBesideTheMainPictureInOneViewer(): void
    {
        $page = $this->browser->request('GET', self::URL);
        self::assertCount(0, $page->filter(self::SECOND));
        self::assertNull($page->filter('.puzzle-head-box > .gallery-item')->attr('data-sub-html'), 'one picture alone stays as it was');

        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, self::BOX);
        $page = $this->browser->request('GET', self::URL);

        $large = self::getContainer()->get(ImageThumbnailTwigExtension::class);
        self::assertSame(
            [[$large->thumbnailUrl(self::MAIN, 'puzzle_large'), 'Picture'], [$large->thumbnailUrl(self::BOX, 'puzzle_large'), 'Box']],
            $page->filter('.gallery .puzzle-head-box > .gallery-item')->extract(['href', 'data-sub-html']),
            'the main one first',
        );
        $second = $page->filter(self::SECOND);
        self::assertSame('Box', trim($second->text()));
        self::assertSame('Box, open large', $second->attr('aria-label'));
        self::assertSame('Box of Ravensburger Puzzle 1', $second->attr('title'), 'the words of the picture in the viewer');

        // Search engines and shared links keep one picture of the puzzle, the main one
        self::assertCount(0, $second->filter('img'));
        self::assertSame($large->thumbnailUrl(self::MAIN, 'puzzle_large'), $page->filter('meta[property="og:image"]')->attr('content'));
        self::assertStringNotContainsString(self::BOX, implode(' ', $page->filter('head, script[type="application/ld+json"], img')->each(static fn (Crawler $node): string => $node->outerHtml())));
    }

    public function testAPuzzleSoldWithOthersInOneBoxShowsThePictureOfThatBox(): void
    {
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $boxId = PuzzleBoxSeeding::box($messageBus, [self::PUZZLE, PuzzleFixture::PUZZLE_500_02], 'Two Harbours');
        self::assertCount(0, $this->browser->request('GET', self::URL)->filter(self::SECOND), 'a box without a picture gives none');

        $this->database->executeStatement("UPDATE puzzle_box SET image = 'shared-box.jpg' WHERE id = :id", ['id' => $boxId]);
        self::assertStringContainsString('shared-box.jpg', (string) $this->browser->request('GET', self::URL)->filter(self::SECOND)->attr('href'));

        // Another puzzle inside is secret, and the box shows it
        $this->hide('hide_image_until', PuzzleFixture::PUZZLE_500_02);
        self::assertCount(0, $this->browser->request('GET', self::URL)->filter(self::SECOND));
        $this->database->executeStatement('UPDATE puzzle SET hide_image_until = NULL');

        // Its own one goes first; without it nobody knows which of two boxes it came in
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, self::BOX);
        self::assertStringContainsString(self::BOX, (string) $this->browser->request('GET', self::URL)->filter(self::SECOND)->attr('href'));
        $this->database->executeStatement('DELETE FROM puzzle_picture');
        $other = PuzzleBoxSeeding::box($messageBus, [self::PUZZLE, PuzzleFixture::PUZZLE_500_03], 'Three Harbours');
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'other-box.jpg' WHERE id = :id", ['id' => $other]);
        self::assertCount(0, $this->browser->request('GET', self::URL)->filter(self::SECOND));
    }

    public function testNobodySeesItWhileThePuzzleOrItsPictureIsHiddenNorWithoutAMainPicture(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, self::BOX);
        // Admins see a secret puzzle's page as its organisers do
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString(self::BOX, $this->browser->request('GET', self::URL)->html());

        foreach (['hide_image_until', 'hide_until'] as $column) {
            $this->hide($column, self::PUZZLE);
            $page = $this->browser->request('GET', self::URL);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString(self::BOX, $page->html(), $column);
            $this->database->executeStatement("UPDATE puzzle SET {$column} = NULL WHERE id = :id", ['id' => self::PUZZLE]);
        }

        $this->database->executeStatement('UPDATE puzzle SET image = NULL WHERE id = :id', ['id' => self::PUZZLE]);
        self::assertStringNotContainsString(self::BOX, $this->browser->request('GET', self::URL)->html());
    }

    public function testNoOtherPageShowsIt(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, self::BOX);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/en/puzzle-card/' . self::PUZZLE, '/en/puzzle?search=Puzzle+1'] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsString(self::BOX, (string) $this->browser->getResponse()->getContent(), $url);
        }
    }

    private function hide(string $column, string $puzzleId): void
    {
        $this->database->executeStatement("UPDATE puzzle SET {$column} = :until WHERE id = :id", [
            'until' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'),
            'id' => $puzzleId,
        ]);
    }
}
