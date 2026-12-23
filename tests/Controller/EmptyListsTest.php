<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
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
            self::assertSame('true', $list->filter('.nothing-here-rows')->attr('aria-hidden'), $page);

            if ($text === null) {
                self::assertCount(0, $list->filter('.nothing-here-text'), $page);
            } else {
                self::assertStringContainsString($text, $list->filter('.nothing-here-text')->text(), $page);
            }
        }

        // A profile without one result has nothing to filter, to sort or to switch between
        $crawler = $browser->request('GET', '/en/player-profile/' . $id);
        self::assertCount(0, $crawler->filter('#filtersDropdown, #sortingDropdown, .puzzle-category-types'));

        // Nor has an empty collection anything to display in another way
        $crawler = $browser->request('GET', '/en/puzzle-collection/' . $id);
        self::assertCount(0, $crawler->filter('.collection-display'));
    }

    public function testSomebodyElsesEmptyListSaysOnlyThatThereIsNothing(): void
    {
        $browser = self::createClient();
        $id = $this->newcomer($browser)->id->toString();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/en/solved-puzzles/', '/en/player-profile/', '/en/wish-list/', '/en/puzzle-collection/'] as $page) {
            $list = $this->emptyList($browser, $page . $id);

            self::assertSame('No puzzles here yet.', $list->filter('.nothing-here-words')->text(), $page);
            self::assertCount(0, $list->filter('a, button'), $page);
        }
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
