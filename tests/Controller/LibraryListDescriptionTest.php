<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The line under a built-in list's title says "you": only the owner reads it, a visitor has the owner's name there already.
 */
final class LibraryListDescriptionTest extends WebTestCase
{
    public function testOnlyTheOwnerReadsYou(): void
    {
        $browser = self::createClient();
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $owner = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($owner);
        $owner->changeSolvedPuzzlesVisibility(CollectionVisibility::Public);
        $owner->changeUnsolvedPuzzlesVisibility(CollectionVisibility::Public);
        $owner->changeWishListVisibility(CollectionVisibility::Public);
        $entityManager->flush();

        $lists = [
            '/en/solved-puzzles/' => 'All puzzles you have completed',
            '/en/unsolved-puzzles/' => "Puzzles in your collection, but haven't solved yet",
            '/en/wish-list/' => 'Puzzles you want to get',
        ];

        // A guest, another player, the owner
        foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($lists as $path => $line) {
                $page = $browser->request('GET', $path . PlayerFixture::PLAYER_REGULAR);
                $lines = $page->filter('p.small')->each(static fn ($paragraph): string => $paragraph->text());

                self::assertResponseIsSuccessful();
                // The list itself, not "This list is private"
                self::assertCount(1, $page->filter('[data-controller~="collection-filter"]'), $path);
                self::assertSame($viewer === PlayerFixture::PLAYER_REGULAR, in_array($line, $lines, true), $path . ' for ' . ($viewer ?? 'a guest'));
            }
        }
    }
}
