<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A list's search goes to the top on a phone (assets/search_to_top.js): only an admin's page asks for the script until it was
 * tried on real phones (docs/features/feature_flags.md). Goes with the gate.
 */
final class SearchToTopGateTest extends WebTestCase
{
    #[DataProvider('provideEverybodyElse')]
    public function testNobodyElseGetsAnythingOfIt(null|string $playerId, bool $moderator): void
    {
        $browser = self::createClient();

        if ($playerId !== null && $moderator) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole($playerId));
            self::assertTrue(self::getContainer()->get(PlayerRepository::class)->get($playerId)->isModerator());
        }

        $page = self::pageOf($browser, $playerId);

        self::assertStringContainsString('<div class="search-field" data-controller="search-field">', $page);
        self::assertStringNotContainsString('search-to-top', $page);
    }

    /**
     * @return iterable<string, array{null|string, bool}>
     */
    public static function provideEverybodyElse(): iterable
    {
        yield 'a visitor' => [null, false];
        yield 'a player' => [PlayerFixture::PLAYER_REGULAR, false];
        yield 'a moderator' => [PlayerFixture::PLAYER_REGULAR, true];
    }

    public function testAnAdminHasIt(): void
    {
        $page = self::pageOf(self::createClient(), PlayerFixture::PLAYER_ADMIN);

        self::assertStringContainsString('<div class="search-field" data-controller="search-field search-to-top">', $page);
    }

    private static function pageOf(KernelBrowser $browser, null|string $playerId): string
    {
        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        $browser->request('GET', '/en/msp-rating');
        self::assertResponseIsSuccessful();

        return (string) $browser->getResponse()->getContent();
    }
}
