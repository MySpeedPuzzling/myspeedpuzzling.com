<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Lending, borrowing, offering, selling and reserving say which puzzle it is: its picture, whole name, pieces and brand on top,
 * in the window and on the page. Nothing there leads away, and a picture kept secret is not in it.
 */
final class WhichPuzzleWindowsTest extends WebTestCase
{
    private const string PICTURE = 'which-puzzle.jpg';

    #[TestWith(['/en/lend/' . PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_01], 'lend')]
    #[TestWith(['/en/borrow/' . PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_9000], 'borrow')]
    #[TestWith(['/en/sell-swap/' . PuzzleFixture::PUZZLE_9000 . '/add', PuzzleFixture::PUZZLE_9000], 'offer')]
    #[TestWith(['/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_02 . '/mark-sold', PuzzleFixture::PUZZLE_500_02], 'sold')]
    #[TestWith(['/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_02 . '/reserve', PuzzleFixture::PUZZLE_500_02], 'reserve')]
    public function testThePuzzleStandsOnTop(string $url, string $puzzleId): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);
        $database->update('puzzle', ['image' => self::PICTURE], ['id' => $puzzleId]);
        /** @var array{name: string, pieces: int, brand: string} $puzzle */
        $puzzle = $database->fetchAssociative('SELECT puzzle.name, pieces_count AS pieces, manufacturer.name AS brand FROM puzzle JOIN manufacturer ON manufacturer.id = manufacturer_id WHERE puzzle.id = ?', [$puzzleId]);

        foreach (['.modal-body' => ['HTTP_TURBO_FRAME' => 'modal-frame'], 'main .card-body' => []] as $place => $server) {
            $row = $browser->request('GET', $url, server: $server)->filter($place . ' > .puzzle-rows-compact-alone');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $row, $place);
            self::assertSame($puzzle['name'], $row->filter('.puzzle-row-name')->text());
            self::assertStringContainsString((string) $puzzle['pieces'], $row->filter('.puzzle-row-meta')->text());
            self::assertStringContainsString($puzzle['brand'], $row->filter('.puzzle-row-meta')->text());
            self::assertStringContainsString('which-puzzle', $row->html());
            self::assertCount(0, $row->filter('a'), 'a tap must not throw away what was written');
        }

        $database->update('puzzle', ['hide_image_until' => '2099-12-31 00:00:00'], ['id' => $puzzleId]);

        foreach ([['HTTP_TURBO_FRAME' => 'modal-frame'], []] as $server) {
            $row = $browser->request('GET', $url, server: $server)->filter('.puzzle-rows-compact-alone');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $row, 'control: the row is there');
            self::assertStringNotContainsString('which-puzzle', (string) $browser->getResponse()->getContent(), 'a picture kept secret');
            self::assertStringNotContainsString($puzzleId, $row->html());
        }
    }
}
