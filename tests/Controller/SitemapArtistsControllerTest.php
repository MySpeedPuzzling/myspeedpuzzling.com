<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The artists list and the indexable artist pages (ArtistPageStats::MIN_INDEXABLE_PUZZLES visible puzzles), page 1
 * only, `lastmod` = the artist's own last change.
 */
final class SitemapArtistsControllerTest extends WebTestCase
{
    public function testTheListAndIndexableArtistsAreListedInEveryLocale(): void
    {
        $browser = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $clara = $entityManager->find(Artist::class, ArtistFixture::ARTIST_CLARA);
        self::assertNotNull($clara);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02] as $puzzleId) {
            $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
            self::assertNotNull($puzzle);
            $puzzle->changeArtists([$clara]);
        }

        $entityManager->flush();

        $browser->request('GET', '/sitemap-artists.xml');

        $this->assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('<urlset', $content);
        self::assertStringContainsString('<loc>http://localhost/en/puzzle/artists</loc>', $content);
        self::assertStringContainsString('<loc>http://localhost/puzzle/autori</loc>', $content);
        self::assertStringContainsString('<loc>http://localhost/de/puzzle/kuenstler</loc>', $content);
        self::assertStringContainsString('<loc>http://localhost/ja/' . rawurlencode('パズル') . '/' . rawurlencode('アーティスト') . '</loc>', $content);

        self::assertStringContainsString('<loc>http://localhost/en/puzzle/artist/clara-brushwood</loc><lastmod>2026-11-01</lastmod>', $content);
        self::assertStringContainsString('<loc>http://localhost/puzzle/autor/clara-brushwood</loc>', $content);
        self::assertStringContainsString('<loc>http://localhost/es/puzzles/artista/clara-brushwood</loc>', $content);
        self::assertStringContainsString('<loc>http://localhost/fr/puzzle/artiste/clara-brushwood</loc>', $content);

        // One puzzle (Milo) or none (Ondřej) - thin pages stay out
        self::assertStringNotContainsString('milo-inkwell', $content);
        self::assertStringNotContainsString('ondrej-paletka', $content);
        self::assertStringNotContainsString('/page/', $content);
        self::assertStringNotContainsString('xhtml:link', $content);
    }
}
