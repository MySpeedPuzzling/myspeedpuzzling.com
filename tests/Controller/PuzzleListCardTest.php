<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\TagFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;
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

    public function testTheBrandIsMarkedAndNeverPrintedTwice(): void
    {
        $browser = self::createClient();
        $this->giveBrandCodes(PuzzleFixture::PUZZLE_500_01, 'RAVENSBURGER, 37533');

        // The brand alone, and typed with other words: "RAVENSBURGER" as a brand code says nothing new
        foreach (['ravensburger', 'ravensburger 500', 'puzzle 1 ravensburger'] as $search) {
            $line = $this->card($browser, $search, PuzzleFixture::PUZZLE_500_01)->filter('.manufacturer-name');
            self::assertCount(0, $line->filter('[data-matched-code]'), $search);
            self::assertSame(['Ravensburger'], $this->marks($line), $search);
        }

        // A real code typed with the brand or after the name stays on the row
        $line = $this->card($browser, 'ravensburger 37533', PuzzleFixture::PUZZLE_500_01)->filter('.manufacturer-name');
        self::assertSame('37533', $line->filter('[data-matched-code]')->text());
        self::assertSame(['Ravensburger', '37533'], $this->marks($line));

        $line = $this->card($browser, 'puzzle 1 37533', PuzzleFixture::PUZZLE_500_01)->filter('.manufacturer-name');
        self::assertSame(['37533'], $this->marks($line));

        // And so does a code that says more than the brand
        $this->giveBrandCodes(PuzzleFixture::PUZZLE_500_01, 'RAVENSBURGER 2026');

        $line = $this->card($browser, 'ravensburger', PuzzleFixture::PUZZLE_500_01)->filter('.manufacturer-name');
        self::assertSame('RAVENSBURGER 2026', $line->filter('[data-matched-code]')->text());
    }

    public function testAnotherNameTypedWithTheBrandIsSaidBesideTheMarkedBrand(): void
    {
        $card = $this->card(self::createClient(), 'trefl zahrada', PuzzleFixture::PUZZLE_1000_02);

        self::assertSame(['zahrada'], $this->marks($card->filter('.puzzle-name-matched')));
        self::assertSame(['Trefl'], $this->marks($card->filter('.manufacturer-name')));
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

    /**
     * @return list<string>
     */
    private function marks(Crawler $part): array
    {
        return array_values($part->filter('.search-highlight')->each(static fn (Crawler $mark): string => $mark->text()));
    }

    private function giveBrandCodes(string $puzzleId, string $codes): void
    {
        self::getContainer()->get(Connection::class)->update(
            'puzzle',
            ['identification_number' => $codes, 'search_codes' => PuzzleSearchKeys::codes(null, $codes)],
            ['id' => $puzzleId],
        );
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
