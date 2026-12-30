<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\MspRatingCardController;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\MessageHandler\RecalculatePuzzleStatisticsOnSolvingTimeChange;
use SpeedPuzzling\Web\Services\Karma\KarmaRecalculator;
use SpeedPuzzling\Web\Services\Xp\XpRecomputer;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\InsightsLadderSeeding;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The lists that open the puzzle's card beside the libraries and the lists of results (PuzzleCardControllerTest): Statistics,
 * Compare, Insights, the calendar, pairs and teams, My activity, the Times boards, XP and karma, photos
 * (docs/features/puzzle-card.md "What a list says"). A row says the shape the card then has, also where it comes later: in a
 * lazy frame, a stream - and the page around it has what stands in the card until it is there.
 */
final class PuzzleCardOnListsTest extends WebTestCase
{
    use ComparisonSeeding;
    use InsightsLadderSeeding;
    use LeaderboardSeeding;

    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FREE = PlayerFixture::PLAYER_REGULAR;

    /** docs/features/puzzle-card.md "One tap, one meaning" */
    private const array WITH_LINES_OF_ONE_RESULT = ['own statistics', 'insights', 'my activity'];

    /** @var array<string, string> by the player who is in it */
    private array $pairs = [];

    /** @var list<string> */
    private array $puzzles = [];

    /** @var array<string, string> the shape of each card, by viewer and address */
    private array $shapes = [];

    /** @var array<string, int> */
    private array $rows = [];

    /** @var array<string, string> */
    private array $wrong = [];

    public function testEveryListSaysTheShapeOfTheCards(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, self::MEMBER);
        $this->joinInsightsLadder($browser, self::MEMBER, 'Card pair', fn (Connection $database) => $this->everyKindOfTime($database), fitGroupModel: true);
        self::getContainer()->get(KarmaRecalculator::class)->recalculateAll();
        $this->whatCounts();
        $this->seedSoloSolvers($this->puzzles[0], 60, firstSeconds: 9000);
        $this->countNumbers();

        foreach ([self::MEMBER, self::FREE] as $player) {
            self::getContainer()->get(XpRecomputer::class)->recomputeForPlayer($player);
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new SharePhotoWall($player));
        }

        $this->read($browser, self::MEMBER, $this->pages(self::MEMBER, self::FREE));
        $this->readWhatComesLater($browser, self::MEMBER);
        // Predictions off: a time alone is one line then, one together beside one that waits still two
        $this->comparisonDatabase()->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);
        $this->read($browser, self::MEMBER . ' without predictions', $this->pages(self::MEMBER, self::FREE));

        $this->readWhatComesLater($browser, self::MEMBER . ' without predictions');

        TestingLogin::asPlayer($browser, self::FREE);
        $this->read($browser, self::FREE, $this->pages(self::FREE, self::MEMBER));

        self::assertSame([], array_keys($this->rows, 0, true), 'Every list has rows that open a card');
        self::assertSame([], $this->wrong);
    }

    /**
     * @return array<string, string>
     */
    private function pages(string $viewer, string $owner): array
    {
        $wall = $this->comparisonDatabase()->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => $owner]);
        self::assertIsString($wall);

        return [
            'statistics' => '/en/player-statistics/' . $owner,
            'own statistics' => '/en/player-statistics/' . $viewer,
            'calendar' => '/en/activity-calendar/' . $owner,
            'own calendar' => '/en/activity-calendar/' . $viewer,
            'own pair' => '/en/teams/' . $this->pairs[$viewer],
            'pair of others' => '/en/teams/' . $this->pairs[$owner],
            'times board' => '/en/ladder/solo/500-pieces',
            'compare' => '/en/compare?kind=solo&view=table',
            'compare, cards' => '/en/compare?kind=solo&view=cards',
            'photos' => '/en/player-profile/' . $owner . '/photos',
            'photo wall' => '/en/gallery/' . $wall,
            'own photo wall' => '/en/share-my-photos',
            'results of a guest' => '/en/pairs-and-teams/find-me/' . $owner . '?guest=g:grandma',
            'own photos' => '/en/player-profile/' . $viewer . '/photos',
            'insights' => '/en/insights?period=all',
            'my activity' => '/en/my/activity',
            'xp' => '/en/my/xp-history',
            'karma' => '/en/my/karma',
        ];
    }

    /**
     * What comes after the page, which has the waiting card already
     */
    private function readWhatComesLater(KernelBrowser $browser, string $viewer): void
    {
        foreach (['rating', 'shelf', 're-solve', 'pairs-and-teams'] as $frame) {
            $page = $browser->request('GET', '/en/insights/' . $frame . '?period=all', server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful($frame);
            $this->compare($browser, $viewer, 'insights, ' . $frame, $page);
        }

        $page = $browser->request('GET', '/en/msp-rating/card/' . self::MEMBER, server: ['HTTP_TURBO_FRAME' => MspRatingCardController::PROFILE_FRAME_ID]);
        self::assertResponseIsSuccessful();
        $this->compare($browser, $viewer, 'what counts', $page);
        // The same list in the rating's card, which is a card itself: the puzzle's page
        self::assertCount(0, $browser->request('GET', '/en/msp-rating/card/' . self::MEMBER)->filter('[data-opens-puzzle-card]'));

        $browser->request('GET', '/en/ladder-rows/solo/500?step=more&limit=25&total=64', server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']);
        self::assertStringStartsWith('text/vnd.turbo-stream.html', (string) $browser->getResponse()->headers->get('Content-Type'));
        preg_match('~<template>(\s*<tr.*?)</template>~s', (string) $browser->getResponse()->getContent(), $rows);
        $this->compare($browser, $viewer, 'more of the times board', new Crawler('<table>' . ($rows[1] ?? '') . '</table>'));
    }

    private function whatCounts(): void
    {
        $this->comparisonDatabase()->executeStatement(
            'INSERT INTO player_elo (id, player_id, pieces_count, elo_rating, computed_at) VALUES (:id, :player, 500, 1.5, ' . TestClock::SQL_NOW . ') ON CONFLICT DO NOTHING',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::MEMBER],
        );
        $this->comparisonDatabase()->executeStatement(
            "INSERT INTO player_rating_entry (player_id, pieces_count, puzzle_id, portfolio, seconds, solved_at, percentile, difficulty_weight, decay, points, in_top, computed_at)
            SELECT DISTINCT player_id, 500, puzzle_id, 'best_time', 1200, date '2026-06-10', 0.6, 1.0, 1.0, 0.8, true, " . TestClock::SQL_NOW . "
            FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id IN (SELECT id FROM puzzle WHERE name LIKE 'alone%') ON CONFLICT DO NOTHING",
            ['player' => self::MEMBER],
        );
    }

    private function everyKindOfTime(Connection $database): void
    {
        $now = TestClock::now();
        // A puzzle has a brand (GetPuzzleOverview), those of the ladder come without
        $database->executeStatement('UPDATE puzzle SET manufacturer_id = :brand WHERE manufacturer_id IS NULL', ['brand' => $this->seedManufacturer('Ladder brand')]);

        foreach ([self::MEMBER, self::FREE] as $player) {
            $pair = $this->pairs[$player] = $this->seedTeam([$player], ['Grandma']);
            $brand = $this->seedManufacturer('Card brand');

            foreach (['alone', 'alone and together', 'together', 'together, alone waits', 'waits', 'no time'] as $name) {
                $puzzle = $this->seedPuzzle(500, $name, $brand);

                $this->puzzles[] = $puzzle;

                if (str_starts_with($name, 'alone')) {
                    $this->photo($database, $this->seedTime($player, $puzzle, 1200, $now));
                }

                if (str_contains($name, 'together')) {
                    $this->photo($database, $this->seedTime($player, $puzzle, 1000, $now, teamId: $pair));
                }

                if (str_ends_with($name, 'waits')) {
                    $this->seedTime($player, $puzzle, 300, $now, suspicious: true);
                }

                if ($name === 'no time') {
                    $this->photo($database, $this->seedTime($player, $puzzle, null, $now));
                }
            }
        }
    }

    private function countNumbers(): void
    {
        foreach ([...$this->puzzles, ...array_map(self::ladderPuzzle(...), range(1, 5))] as $puzzleId) {
            self::getContainer()->get(RecalculatePuzzleStatisticsOnSolvingTimeChange::class)(new PuzzleSolved(Uuid::uuid7(), Uuid::fromString($puzzleId)));
        }

        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function photo(Connection $database, string $timeId): void
    {
        $database->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $timeId . '.jpg', 'id' => $timeId]);
        $database->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => $timeId]);
    }

    /**
     * @param array<string, string> $pages
     */
    private function read(KernelBrowser $browser, string $viewer, array $pages): void
    {
        foreach ($pages as $name => $address) {
            $page = $browser->request('GET', $address);
            self::assertResponseIsSuccessful($name);
            $this->compare($browser, $viewer, $name, $page);

            // Best times and Insights are for members
            if (in_array($name, self::WITH_LINES_OF_ONE_RESULT, true) && str_starts_with($viewer, self::MEMBER)) {
                $results = $page->filter('.puzzle-row-result, .pstats-best');
                self::assertGreaterThan(0, $results->count(), $name);
                // The picture and the name, and the time that the rest of the line opens
                $links = $results->each(static fn (Crawler $row): array => [$row->filter('a[data-opens-puzzle-card]')->count(), $row->filter('a[data-row-link-target="link"][data-turbo-frame="modal-frame"][href*="/result/"]')->count()]);
                self::assertSame([[2, 1]], array_values(array_unique($links, SORT_REGULAR)), $name);
            }

            if ($this->rows[$name] > 0) {
                self::assertCount(1, $page->filter('template#puzzle-card-waiting'), $name);
            }
        }
    }

    private function compare(KernelBrowser $browser, string $viewer, string $name, Crawler $list): void
    {
        $rows = $list->filter('[data-opens-puzzle-card]');
        $this->rows[$name] = ($this->rows[$name] ?? 0) + $rows->count();

        foreach ($rows as $row) {
            self::assertInstanceOf(\DOMElement::class, $row);
            $card = $row->getAttribute('data-opens-puzzle-card');
            $says = $row->getAttribute('data-card-box');

            if (!isset($this->shapes[$viewer . $card])) {
                $this->shapes[$viewer . $card] = PuzzleCardControllerTest::shape($browser->request('GET', $card, server: ['HTTP_TURBO_FRAME' => 'puzzle-card']));
                self::assertResponseIsSuccessful($card);
            }

            $has = $this->shapes[$viewer . $card];

            if ($has !== $says) {
                $this->wrong["{$viewer}, {$name}: " . $row->getAttribute('data-card-name')] = $says . ', not ' . $has;
            }
        }
    }
}
