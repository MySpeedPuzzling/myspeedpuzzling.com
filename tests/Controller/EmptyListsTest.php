<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Lists with nothing in them (templates/_nothing_here.html.twig): the owner reads what will be there and gets one button that
 * helps, anybody else only that there is nothing.
 */
final class EmptyListsTest extends WebTestCase
{
    public function testTheOwnersEmptyListsOfferOneThingToDo(): void
    {
        $browser = self::createClient();
        $player = $this->newcomer($browser);
        $toDo = $this->collection($browser, $player, CollectionType::ToDo);
        TestingLogin::asPlayer($browser, $player->id->toString());
        $id = $player->id->toString();

        foreach (
            [
            '/en/solved-puzzles/' . $id => ['Your solved puzzles will be here', 'With a time or without', '/en/puzzle-add'],
            '/en/player-profile/' . $id => ['Your solved puzzles will be here', 'With a time or without', '/en/puzzle-add'],
            '/en/wish-list/' . $id => ['Which puzzle would you love to have?', 'Tap the heart', '/en/puzzle'],
            '/en/puzzle-collection/' . $id => ['Nothing in this collection yet', 'Add the puzzles you have at home.', '/en/puzzle'],
            // Puzzles to solve are not all at home
            '/en/collection/' . $toDo => ['Nothing in this collection yet', null, '/en/puzzle'],
            ] as $page => [$title, $text, $button]
        ) {
            $list = $this->emptyList($browser, $page);

            self::assertSame($title, $list->filter('.nothing-here-title')->text(), $page);
            self::assertSame([$button], $list->filter('.btn-primary')->extract(['href']), $page);
            // A small icon and the words, nothing that looks like a row still on its way
            self::assertSame(['nothing-here-icon', 'nothing-here-words'], $list->children()->extract(['class']), $page);
            self::assertSame('true', $list->filter('.nothing-here-icon > .own-icon')->attr('aria-hidden'), $page);

            if ($text === null) {
                self::assertCount(0, $list->filter('.nothing-here-text'), $page);
            } else {
                self::assertStringContainsString($text, $list->filter('.nothing-here-text')->text(), $page);
            }
        }

        // A profile without one result has nothing to filter, to sort or to switch between
        $crawler = $browser->request('GET', '/en/player-profile/' . $id);
        self::assertCount(0, $crawler->filter('.filter-place, .puzzle-category-types'));

        // Nor has an empty collection anything to display in another way
        $crawler = $browser->request('GET', '/en/puzzle-collection/' . $id);
        self::assertCount(0, $crawler->filter('.collection-display'));
    }

    public function testSomebodyElsesEmptyListSaysOnlyThatThereIsNothing(): void
    {
        $browser = self::createClient();
        $id = $this->newcomer($browser)->id->toString();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/en/solved-puzzles/', '/en/player-profile/', '/en/wish-list/', '/en/puzzle-collection/', '/en/unsolved-puzzles/', '/en/sell-swap-list/'] as $page) {
            $list = $this->emptyList($browser, $page . $id);

            self::assertSame('No puzzles here yet.', $list->filter('.nothing-here-words')->text(), $page);
            self::assertCount(0, $list->filter('a, button'), $page);
        }
    }

    public function testEveryOtherListOfAPlayersOwnReadsTheSameWay(): void
    {
        $browser = self::createClient();
        $player = $this->newcomer($browser);
        $id = $player->id->toString();
        $collection = $this->collection($browser, $player, CollectionType::ToDo);
        TestingLogin::asPlayer($browser, $id);

        foreach (
            [
            '/en/unsolved-puzzles/' . $id => [['No puzzle is waiting to be solved'], ['/en/puzzle']],
            '/en/sell-swap-list/' . $id => [['Which puzzle could go to somebody else?'], ['/en/puzzle-collection/' . $id]],
            '/en/sold-swapped-history/' . $id => [['What you sell and swap will be here'], []],
            '/en/lend-borrow-list/' . $id => [['Puzzles you lend will be here', 'Puzzles you borrow will be here'], []],
            '/en/lend-borrow-history/' . $id => [['What you lend and borrow will be here'], []],
            '/en/my-data/previously-owned' => [['Puzzles that leave your home will be here'], []],
            '/en/player-favorites/' . $id => [['Who would you like to follow?', 'People who follow you will be here'], ['/en/puzzlers']],
            '/en/messages' => [['Your conversations will be here'], []],
            '/en/messages?tab=requests' => [['Nobody is waiting for your answer'], []],
            '/en/messages?tab=ignored' => [["You don't ignore anybody"], []],
            '/en/notifications' => [['Your notifications will be here'], ['/en/puzzlers']],
            '/en/blocked-users' => [["You haven't blocked anybody"], []],
            '/en/borrow-requests' => [['Puzzles you ask to borrow will be here'], ['/en/wish-list/' . $id]],
            '/en/borrow-requests?tab=received' => [["When somebody asks to borrow a puzzle of yours, it's here"], []],
            '/en/sell-swap-requests' => [['Puzzles you ask sellers for will be here'], ['/en/marketplace']],
            '/en/sell-swap-requests?tab=received' => [["When somebody asks for a puzzle you offer, it's here"], []],
            '/en/my-photos/select' => [['Photos of your finished puzzles will be here'], ['/en/player-profile/' . $id]],
            '/en/who-can-see-collection/' . $collection => [['Nobody else sees it yet'], []],
            '/en/my-comments' => [['Your comments will be here'], ['/en/recent-activity']],
            '/en/my/karma' => [['Your karma will be here'], ['/en/how-karma-works']],
            '/en/my/xp-history' => [['Your XP will be here'], ['/en/puzzle-add']],
            '/en/custom-fields' => [['No fields yet'], []],
            '/en/hub?chip=following' => [["You don't follow anybody yet"], ['/en/puzzlers']],
            ] as $page => [$titles, $buttons]
        ) {
            $lists = $browser->request('GET', $page)->filter('.nothing-here');

            self::assertResponseIsSuccessful($page);
            self::assertSame($titles, $lists->filter('.nothing-here-title')->each(static fn (Crawler $title): string => $title->text()), $page);
            self::assertSame($buttons, $lists->filter('a')->extract(['href']), $page);

            // Every icon has the coral filling: one that is only a line would look like a fault among them
            foreach ($lists->filter('.nothing-here-icon') as $icon) {
                self::assertGreaterThan(0, new Crawler($icon)->filter('.own-icon__tone')->count(), $page);
            }
        }
    }

    public function testAResultWithoutXpIsNotAskedForTheFirstResult(): void
    {
        $browser = self::createClient();
        $player = $this->newcomer($browser);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET player_id = :player WHERE id = :time',
            ['player' => $player->id->toString(), 'time' => PuzzleSolvingTimeFixture::TIME_01],
        );
        TestingLogin::asPlayer($browser, $player->id->toString());

        $list = $this->emptyList($browser, '/en/my/xp-history');

        self::assertSame('Your XP will be here You get it for the puzzles you finish.', $list->filter('.nothing-here-words')->text());
        self::assertCount(0, $list->filter('a'));
    }

    public function testALaterPageThatBecameEmptySaysNothingMore(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $this->newcomer($browser)->id->toString());

        $page = $browser->request('GET', '/en/my-comments?offset=' . GetResultComments::MINE_PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame('Nothing more here.', $page->filter('[data-testid="no-more"]')->text());
        self::assertCount(0, $page->filter('.nothing-here'));
        self::assertCount(1, $page->filter('.page-numbers a[rel~="prev"]'));
    }

    /**
     * A small part of a page (comments, photos, a day, the bell) says one quiet line (templates/_status_line.html.twig): not the
     * icon in the middle, and a way on only where there is none beside it
     */
    public function testASmallPartOfAPageSaysOneQuietLine(): void
    {
        $browser = self::createClient();
        $id = $this->newcomer($browser)->id->toString();
        $puzzle = PuzzleFixture::PUZZLE_9000;
        $comments = '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_NEW;
        TestingLogin::asPlayer($browser, $id);

        foreach (
            [
            // Only a member can write a comment
            $comments => ['feature-request-no-comments', 'No comments yet.', []],
            '/en/puzzle/' . $puzzle . '/photos' => ['result-photos-empty', 'No photos yet.', []],
            '/en/share-my-photos' => ['photo-wall-preview-empty', 'No photos yet.', []],
            '/en/activity-calendar/' . $id . '?year=2016&month=2' => ['calendar-month-empty', 'No puzzles in the calendar this month.', []],
            '/en/notifications/times' => ['notifications-times-empty', 'No times from people you follow yet. Find puzzlers', ['/en/puzzlers']],
            '/en/notifications-dropdown' => ['bell-empty', 'Your notifications will be here. Follow puzzlers to see their new times here. Find puzzlers', ['/en/puzzlers']],
            ] as $page => [$testId, $words, $links]
        ) {
            $line = $browser->request('GET', $page, server: str_ends_with($page, 'dropdown') ? ['HTTP_TURBO_FRAME' => 'notifications-dropdown'] : [])->filter('[data-testid="' . $testId . '"]');

            self::assertResponseIsSuccessful($page);
            self::assertCount(1, $line, $page);
            self::assertSame($words, $line->text(), $page);
            self::assertSame($links, $line->filter('a')->extract(['href']), $page);
            self::assertCount(1, $line->filter('.status-line-icon'), $page);
        }

        // Tips and questions: the buttons to ask and to add one stand under the line. An admin sees them with the switch off too
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertSame('No tips or questions yet.', $browser->request('GET', '/en/puzzle/' . $puzzle)->filter('[data-testid="puzzle-qa-empty"]')->text());
        self::assertSame('No questions yet.', $browser->request('GET', '/en/puzzle/' . $puzzle . '/tips-and-questions?kind=questions')->filter('[data-testid="puzzle-qa-empty"]')->text());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame('No comments yet. Write the first one.', $browser->request('GET', $comments)->filter('[data-testid="feature-request-no-comments"]')->text());
    }

    private function emptyList(KernelBrowser $browser, string $page): Crawler
    {
        $list = $browser->request('GET', $page)->filter('.nothing-here');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $list, $page);

        return $list;
    }

    private function newcomer(KernelBrowser $browser): Player
    {
        $player = new Player(Uuid::uuid7(), 'newcomer9', 'msp|' . Uuid::uuid7()->toString(), 'Nora Newcomer', TestClock::now());
        $player->changePuzzleCollectionVisibility(CollectionVisibility::Public);
        $player->changeSolvedPuzzlesVisibility(CollectionVisibility::Public);
        $player->changeWishListVisibility(CollectionVisibility::Public);
        $player->changeUnsolvedPuzzlesVisibility(CollectionVisibility::Public);
        $this->save($browser, $player);

        return $player;
    }

    private function collection(KernelBrowser $browser, Player $player, CollectionType $type): string
    {
        $collection = new Collection(Uuid::uuid7(), $player, 'Next ones', null, CollectionVisibility::Public, TestClock::now(), $type);
        $this->save($browser, $collection);

        return $collection->id->toString();
    }

    private function save(KernelBrowser $browser, object $entity): void
    {
        $entityManager = $browser->getContainer()->get('doctrine')->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($entity);
        $entityManager->flush();
    }
}
