<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Results\PopularPuzzle;
use SpeedPuzzling\Web\Results\PopularPuzzlesView;
use SpeedPuzzling\Web\Results\PopularStripPuzzle;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PopularWindow;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Jan's hard rule for the "popular now" view (docs/features/puzzle-overview/popular-puzzles.md "Secret puzzles"):
 * secret, hidden-until and unreleased puzzles NEVER appear - not in the ranking, a chip, a strip or the events strip.
 *
 * One puzzle per case, each qualifying for every surface while visible: 12 players' counted results this week (Rising,
 * nobody before), all through a public event (its chip and the events strip), approved 3 days ago (New, New in the
 * catalogue), 3 players' wishes (Most wanted) - more players than the 10 visible fillers, so it would rank first. Proved
 * both ways like DraftCanaryTest: made visible, it is on every surface (else the test proves nothing); secret, it is on
 * none - by id and by name, over the whole serialized answer. And the late case: the entries built while it was
 * visible, then it turns secret - the next read (no refresh) leaves it out.
 *
 * Read through the provider and through what a visitor gets: the rendered /en/puzzle in every window (anonymous and
 * signed in) and every "Show more" answer of the week and the month (docs/features/puzzle-overview/popular-puzzles.md
 * "Secret puzzles").
 */
final class PopularPuzzlesSecretTest extends WebTestCase
{
    use PopularPuzzlesSeeding;

    private const string SECRET_NAME = 'Midnight Lantern Embargo';
    private const string CONTROL_NAME = 'Quiet Harbour Morning';

    private KernelBrowser $client;
    private PopularPuzzles $popular;
    private Connection $database;
    private string $eventId;

    /** @var list<string> */
    private array $players;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->popular = self::getContainer()->get(PopularPuzzles::class);
        $this->database = self::getContainer()->get(Connection::class);

        self::quietFixtures();
        self::clearPopularCache();

        $this->players = self::seedPopularPlayers(12);
        $this->eventId = self::seedPopularEvent('Aurora Puzzle Open');

        // Visible fillers: every strip has its 4 items and the week its 10 rows without the secret puzzle
        for ($i = 1; $i <= 10; $i++) {
            $this->seedQualifyingPuzzle(sprintf('Filler Meadow %02d', $i), array_slice($this->players, 0, 10));
        }
    }

    protected function tearDown(): void
    {
        self::clearPopularCache();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideSecretCases(): iterable
    {
        yield 'hide_until ahead' => ['hide_until'];
        yield 'hide_image_until ahead' => ['hide_image_until'];
        yield 'unapproved' => ['unapproved'];
        yield 'a round row still hiding it (not everywhere)' => ['round'];
        yield 'a round row hiding it as a picture only' => ['round_picture'];
        yield 'an unboxed round before its results are published' => ['unboxed'];
    }

    #[DataProvider('provideSecretCases')]
    public function testASecretPuzzleIsOnNoSurfaceAndAVisibleOneIsOnAll(string $case): void
    {
        $control = $this->seedQualifyingPuzzle(self::CONTROL_NAME, $this->players);
        $secret = $this->seedQualifyingPuzzle(self::SECRET_NAME, $this->players);
        $this->makeSecret($case, $secret);

        $this->assertAbsentEverywhere($secret, self::SECRET_NAME);
        $this->assertPresentEverywhere($control);

        // The canary: made visible, it is on every surface
        $this->makeVisible($case, $secret);
        self::clearPopularCache();
        $this->assertPresentEverywhere($secret);
        $this->assertPresentEverywhere($control);
    }

    /**
     * Built while visible, then made secret: the very next read leaves it out - the read-time guard, no refresh
     */
    #[DataProvider('provideSecretCases')]
    public function testAPuzzleTurnedSecretAfterTheCacheWasBuiltIsGoneOnTheNextRead(string $case): void
    {
        $secret = $this->seedQualifyingPuzzle(self::SECRET_NAME, $this->players);
        $this->makeVisible($case, $secret);

        $this->popular->refresh();
        $this->assertPresentEverywhere($secret);

        $this->makeSecret($case, $secret);

        $this->assertAbsentEverywhere($secret, self::SECRET_NAME);
    }

    private function assertPresentEverywhere(string $puzzleId): void
    {
        $view = $this->popular->view();
        self::assertSame(PopularWindow::Week, $view->window);
        self::assertNotNull($view->list);

        $entry = $this->entryOf($view, $puzzleId);
        self::assertNotNull($entry, 'Not in the week ranking - the test proves nothing.');
        self::assertSame(PopularChipKind::Event, $entry->chip?->kind);
        self::assertNotNull($this->entryOfList($this->popular->list(PopularWindow::Month)->entries, $puzzleId), 'Not in the month ranking.');

        $strips = $view->strips;
        self::assertContains($puzzleId, $this->idsOf($strips->rising), 'Not in Rising.');
        self::assertContains($puzzleId, $this->idsOf($strips->newInCatalogue), 'Not in New in the catalogue.');
        self::assertContains($puzzleId, $this->idsOf($strips->mostWanted), 'Not in Most wanted.');
        self::assertCount(1, $strips->eventsThisWeek);
        self::assertContains($puzzleId, $this->idsOf($strips->eventsThisWeek[0]->puzzles), 'Not at its event.');

        // The pages: a row of the week and of the month (first render or a "Show more" page), every strip, its event
        $pages = $this->renderedSurfaces();
        self::assertStringContainsString('id="puzzle-list-item-' . $puzzleId . '"', $pages['anonymous: /en/puzzle'] . $pages['anonymous: week, show more'], 'Not a row of the rendered week.');
        self::assertStringContainsString('id="puzzle-list-item-' . $puzzleId . '"', $pages['anonymous: /en/puzzle?period=month'] . $pages['anonymous: month, show more'], 'Not a row of the rendered month.');

        foreach (['rising', 'new', 'wanted'] as $strip) {
            self::assertStringContainsString('id="popular-' . $strip . '-' . $puzzleId . '"', $pages['signed in: /en/puzzle'], "Not in the rendered strip {$strip}.");
        }
    }

    /**
     * Every page and answer of the feature a visitor can get, by label - anonymous and signed in
     *
     * @return array<string, string>
     */
    private function renderedSurfaces(): array
    {
        $pages = [];
        $this->client->getCookieJar()->clear();

        foreach (['anonymous', 'signed in'] as $viewer) {
            if ($viewer === 'signed in') {
                TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_REGULAR);
            }

            foreach (['/en/puzzle', '/en/puzzle?period=month', '/en/puzzle?period=all-time', '/en/puzzle?period=week'] as $url) {
                $this->client->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $pages["{$viewer}: {$url}"] = (string) $this->client->getResponse()->getContent();
            }

            // Every "Show more" page of both windows, to the end
            foreach (['week', 'month'] as $window) {
                $html = '';
                $url = "/en/puzzle-search-items?period={$window}&offset=10";

                while ($url !== null) {
                    $this->client->request('GET', $url);
                    self::assertResponseIsSuccessful($url);
                    /** @var array{html: string, nextUrl: null|string, endHtml?: null|string} $answer */
                    $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    $html .= $answer['html'] . ($answer['endHtml'] ?? '');
                    $url = $answer['nextUrl'];
                }

                $pages["{$viewer}: {$window}, show more"] = $html;
            }
        }

        $this->client->getCookieJar()->clear();

        return $pages;
    }

    private function assertAbsentEverywhere(string $puzzleId, string $name): void
    {
        foreach ([null, PopularWindow::Week, PopularWindow::Month, PopularWindow::AllTime] as $window) {
            $view = $this->popular->view($window);
            $serialized = serialize($view);

            self::assertStringNotContainsString($puzzleId, $serialized, 'A secret puzzle\'s id is in the popular view (' . ($window->value ?? 'default') . ').');
            self::assertStringNotContainsString($name, $serialized, 'A secret puzzle\'s name is in the popular view (' . ($window->value ?? 'default') . ').');
        }

        foreach ([PopularWindow::Week, PopularWindow::Month] as $window) {
            $serialized = serialize($this->popular->list($window));
            self::assertStringNotContainsString($puzzleId, $serialized);
            self::assertStringNotContainsString($name, $serialized);
        }

        $strips = serialize($this->popular->strips());
        self::assertStringNotContainsString($puzzleId, $strips);
        self::assertStringNotContainsString($name, $strips);

        foreach ($this->renderedSurfaces() as $label => $html) {
            self::assertStringNotContainsString($puzzleId, $html, "A secret puzzle's id is on the page ({$label}).");
            self::assertStringNotContainsString($name, $html, "A secret puzzle's name is on the page ({$label}).");
        }

        // The visible ones are still there - the view itself did not just go empty
        $view = $this->popular->view();
        self::assertSame(PopularWindow::Week, $view->window);
        self::assertGreaterThanOrEqual(PopularWindow::THIN_BELOW, $view->list?->count());
        self::assertNotSame([], $view->strips->rising);
        self::assertNotSame([], $view->strips->eventsThisWeek);
    }

    /**
     * @param list<string> $players
     */
    private function seedQualifyingPuzzle(string $name, array $players): string
    {
        $puzzleId = self::seedPopularPuzzle($name, approvedAgo: '-3 days');
        self::seedPopularResults($puzzleId, $players, competitionId: $this->eventId);
        self::seedPopularWishes($puzzleId, array_slice($players, 0, 3));

        return $puzzleId;
    }

    private function makeSecret(string $case, string $puzzleId): void
    {
        $ahead = TestClock::now()->modify('+5 days')->format('Y-m-d H:i:s');

        match ($case) {
            'hide_until' => $this->database->executeStatement('UPDATE puzzle SET hide_until = :ahead WHERE id = :id', ['ahead' => $ahead, 'id' => $puzzleId]),
            'hide_image_until' => $this->database->executeStatement('UPDATE puzzle SET hide_image_until = :ahead WHERE id = :id', ['ahead' => $ahead, 'id' => $puzzleId]),
            'unapproved' => $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => $puzzleId]),
            // The round's own secret, revealed by hand only (not "hide everywhere"): the puzzle's columns stay empty
            'round' => $this->roundRow($puzzleId, "hide_until_round_starts = true, hides_everywhere = false, hide_mode = 'entirely', reveal_mode = 'manual'"),
            'round_picture' => $this->roundRow($puzzleId, "hide_until_round_starts = true, hides_everywhere = false, hide_mode = 'image_only', reveal_mode = 'manual'"),
            'unboxed' => $this->unboxedRound($puzzleId, unboxed: true),
            default => self::fail("Unknown case {$case}"),
        };
    }

    private function makeVisible(string $case, string $puzzleId): void
    {
        match ($case) {
            'hide_until' => $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => $puzzleId]),
            'hide_image_until' => $this->database->executeStatement('UPDATE puzzle SET hide_image_until = NULL WHERE id = :id', ['id' => $puzzleId]),
            'unapproved' => $this->database->executeStatement('UPDATE puzzle SET approved = true WHERE id = :id', ['id' => $puzzleId]),
            'round', 'round_picture' => $this->roundRow($puzzleId, 'hide_until_round_starts = false'),
            'unboxed' => $this->unboxedRound($puzzleId, unboxed: false),
            default => self::fail("Unknown case {$case}"),
        };
    }

    /**
     * The puzzle's row in a round of the event (made on first use), changed by $set
     */
    private function roundRow(string $puzzleId, string $set): int
    {
        $rowId = $this->database->fetchOne('SELECT id FROM competition_round_puzzle WHERE puzzle_id = :id', ['id' => $puzzleId]);

        if ($rowId === false) {
            $rowId = self::seedPopularRoundPuzzle($this->eventId, $puzzleId);
        }

        return (int) $this->database->executeStatement("UPDATE competition_round_puzzle SET {$set} WHERE id = :id", ['id' => $rowId]);
    }

    /**
     * An unboxed round of the event holding the puzzle, its results never published (or a plain round)
     */
    private function unboxedRound(string $puzzleId, bool $unboxed): int
    {
        $this->roundRow($puzzleId, 'hide_until_round_starts = false');

        return (int) $this->database->executeStatement(
            'UPDATE competition_round SET unboxed = :unboxed, results_first_published_at = NULL WHERE id = (SELECT round_id FROM competition_round_puzzle WHERE puzzle_id = :id)',
            ['unboxed' => $unboxed ? 'true' : 'false', 'id' => $puzzleId],
        );
    }

    private function entryOf(PopularPuzzlesView $view, string $puzzleId): null|PopularPuzzle
    {
        return $this->entryOfList($view->list->entries ?? [], $puzzleId);
    }

    /**
     * @param list<PopularPuzzle> $entries
     */
    private function entryOfList(array $entries, string $puzzleId): null|PopularPuzzle
    {
        foreach ($entries as $entry) {
            if ($entry->puzzle->puzzleId === $puzzleId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param list<PopularStripPuzzle> $cards
     * @return list<string>
     */
    private function idsOf(array $cards): array
    {
        return array_map(static fn (PopularStripPuzzle $card): string => $card->puzzle->puzzleId, $cards);
    }
}
