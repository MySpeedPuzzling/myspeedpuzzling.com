<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\TagFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The puzzle database's card (_puzzle_item.html.twig, docs/features/puzzle-search-filters.md "The card"): the
 * competitions a puzzle was used at as one counted line instead of a badge per competition, and a brand code or EAN only
 * when the search found the puzzle by it.
 */
final class PuzzleListCardTest extends WebTestCase
{
    public function testCompetitionsAreOneCountedLine(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('tag_puzzle', ['tag_id' => TagFixture::TAG_WJPC, 'puzzle_id' => PuzzleFixture::PUZZLE_500_01]);
        $connection->insert('tag_puzzle', ['tag_id' => TagFixture::TAG_NATIONAL, 'puzzle_id' => PuzzleFixture::PUZZLE_500_01]);

        $card = $this->card($browser, 'Puzzle 1', PuzzleFixture::PUZZLE_500_01);

        $line = $card->filter('[data-puzzle-used-at-count]');
        self::assertCount(1, $line);
        self::assertSame('2', $line->attr('data-puzzle-used-at-count'));
        self::assertStringContainsString('Used at 2 competitions', $line->text());
        self::assertSame('National Championship, WJPC', $line->attr('title'));
        // No badge per competition any more
        self::assertCount(0, $card->filter('.badge')->reduce(static fn (Crawler $badge): bool => str_contains($badge->text(), 'WJPC')));
    }

    public function testAPuzzleOfNoCompetitionHasNoLine(): void
    {
        $browser = self::createClient();

        self::assertCount(0, $this->card($browser, 'Puzzle 2', PuzzleFixture::PUZZLE_500_02)->filter('[data-puzzle-used-at-count]'));
    }

    public function testBrowsingShowsNoCode(): void
    {
        $browser = self::createClient();

        $card = $this->card($browser, 'Puzzle 1', PuzzleFixture::PUZZLE_500_01);

        self::assertCount(0, $card->filter('[data-matched-code]'));
        self::assertStringNotContainsString('RB-500-001', $card->text());
    }

    public function testASearchByBrandCodeShowsThatCodeMarked(): void
    {
        $browser = self::createClient();

        $code = $this->card($browser, 'RB-500-001', PuzzleFixture::PUZZLE_500_01)->filter('[data-matched-code]');

        self::assertCount(1, $code);
        self::assertSame('RB-500-001', $code->filter('.search-highlight')->text());
        self::assertCount(0, $code->filter('.bi-upc-scan'));
    }

    public function testASearchByEanShowsTheEan(): void
    {
        $browser = self::createClient();

        $code = $this->card($browser, '4005556123456', PuzzleFixture::PUZZLE_500_02)->filter('[data-matched-code]');

        self::assertCount(1, $code);
        self::assertCount(1, $code->filter('.bi-upc-scan'));
        self::assertSame('4005556123456', $code->filter('.search-highlight')->text());
    }

    public function testOnlyAMemberSeesADifficultyAndNobodyALock(): void
    {
        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE] as $viewer) {
            self::ensureKernelShutdown();
            $browser = self::createClient();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $card = $this->card($browser, 'RB-500-001', PuzzleFixture::PUZZLE_500_01);

            self::assertCount($viewer === PlayerFixture::PLAYER_WITH_STRIPE ? 1 : 0, $card->filter('svg.diff-icon'), $viewer ?? 'guest');
            self::assertCount(0, $card->filter('svg.diff-icon[data-bs-target="#membersExclusiveModal"]'), $viewer ?? 'guest');
        }
    }

    private function card(KernelBrowser $browser, string $search, string $puzzleId): Crawler
    {
        $browser->request('GET', '/en/puzzle-search-items?offset=0&search=' . rawurlencode($search));
        self::assertResponseIsSuccessful();

        /** @var array{html: string} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $card = (new Crawler($data['html']))->filter('#puzzle-list-item-' . $puzzleId);
        self::assertCount(1, $card, 'The search finds the puzzle');

        return $card;
    }
}
