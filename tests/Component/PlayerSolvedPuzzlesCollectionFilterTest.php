<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The owner's collection filter on their results (docs/features/collections/solved-puzzles-collection-filter.md): the
 * main collection, a custom one (members), or "not in any collection" - the owner alone sees, offers or applies it.
 * One render, many assertions: each case re-renders the same component.
 */
final class PlayerSolvedPuzzlesCollectionFilterTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testTheMemberOwnerFiltersByEachCollectionAndByNone(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $component = $this->results($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $all = $this->shownPuzzles($component->render()->crawler());
        $trefl = $this->puzzlesIn(CollectionFixture::COLLECTION_STRIPE_TREFL, PlayerFixture::PLAYER_WITH_STRIPE);
        $main = $this->puzzlesIn(null, PlayerFixture::PLAYER_WITH_STRIPE);
        $anywhere = $this->puzzlesInAny(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNotSame([], array_intersect($all, $trefl), 'The fixture: a solved puzzle in the Trefl collection');
        self::assertNotSame([], array_diff($all, $anywhere), 'The fixture: a solved puzzle in no collection');

        $crawler = $component->render()->crawler();
        $chips = $crawler->filter('input[data-model="collection"]')->each(static fn (Crawler $chip): string => (string) $chip->attr('value'));
        self::assertContains(PlayerSolvedPuzzles::COLLECTION_MAIN, $chips);
        self::assertContains(CollectionFixture::COLLECTION_STRIPE_TREFL, $chips);
        self::assertSame(PlayerSolvedPuzzles::COLLECTION_NONE, end($chips), '"Not in any collection" comes last');
        self::assertCount(1, $crawler->filter('label[for="profile-collection-' . CollectionFixture::COLLECTION_STRIPE_TREFL . '"] .collection-tile'), 'Each collection wears its tile');

        $component->set('collection', CollectionFixture::COLLECTION_STRIPE_TREFL);
        $crawler = $component->render()->crawler();
        self::assertEqualsCanonicalizing(array_values(array_intersect($all, $trefl)), $this->shownPuzzles($crawler));
        self::assertSame('1', $crawler->filter('.filter-pill-count')->text());
        self::assertCount(1, $crawler->filter('input[data-model="collection"][value="' . CollectionFixture::COLLECTION_STRIPE_TREFL . '"][checked]'));

        $component->set('collection', PlayerSolvedPuzzles::COLLECTION_MAIN);
        self::assertEqualsCanonicalizing(array_values(array_intersect($all, $main)), $this->shownPuzzles($component->render()->crawler()));

        $component->set('collection', PlayerSolvedPuzzles::COLLECTION_NONE);
        self::assertEqualsCanonicalizing(array_values(array_diff($all, $anywhere)), $this->shownPuzzles($component->render()->crawler()));

        $component->call('resetFilters');
        self::assertNull($this->component($component)->collection);
        self::assertSame($all, $this->shownPuzzles($component->render()->crawler()));

        // Anything that is none of the owner's collections is no filter - another player's collection neither
        $component->set('collection', CollectionFixture::COLLECTION_FAVORITES);
        self::assertSame($all, $this->shownPuzzles($component->render()->crawler()));
        self::assertNull($this->component($component)->collection);
    }

    public function testAVisitorNeitherSeesNorAppliesTheOwnersCollections(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $component = $this->results($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $all = $this->shownPuzzles($component->render()->crawler());

        $component->set('collection', CollectionFixture::COLLECTION_STRIPE_TREFL);
        $crawler = $component->render()->crawler();

        self::assertSame($all, $this->shownPuzzles($crawler));
        self::assertNull($this->component($component)->collection);
        self::assertCount(0, $crawler->filter('[data-model="collection"]'));
        self::assertStringNotContainsString('My Trefl Collection', $crawler->html());

        $component->set('collection', PlayerSolvedPuzzles::COLLECTION_NONE);
        self::assertSame($all, $this->shownPuzzles($component->render()->crawler()));
        self::assertNull($this->component($component)->collection);
    }

    public function testAnOwnerWithoutMembershipFiltersByTheMainCollectionOnly(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $component = $this->results($client, PlayerFixture::PLAYER_REGULAR);
        $crawler = $component->render()->crawler();

        $chips = $crawler->filter('[data-model="collection"]')->each(static fn (Crawler $chip): string => (string) $chip->attr('value'));
        self::assertNotContains(CollectionFixture::COLLECTION_FAVORITES, $chips);
        self::assertStringNotContainsString('Completed Favorites', $crawler->filter('.filter-place')->html());

        $all = $this->shownPuzzles($crawler);
        $component->set('collection', CollectionFixture::COLLECTION_FAVORITES);
        self::assertSame($all, $this->shownPuzzles($component->render()->crawler()));
        self::assertNull($this->component($component)->collection);
    }

    private function results(KernelBrowser $client, string $playerId): TestLiveComponent
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => $playerId], $client);
        $component->setRouteLocale('en');

        return $component;
    }

    private function component(TestLiveComponent $component): PlayerSolvedPuzzles
    {
        $results = $component->component();
        self::assertInstanceOf(PlayerSolvedPuzzles::class, $results);

        return $results;
    }

    /**
     * The puzzle of every solo row shown, in order
     *
     * @return list<string>
     */
    private function shownPuzzles(Crawler $crawler): array
    {
        return $crawler->filter('tr[id^="solved-solo-"]')->each(static fn (Crawler $row): string => substr((string) $row->attr('id'), strlen('solved-solo-')));
    }

    /**
     * @return list<string>
     */
    private function puzzlesIn(null|string $collectionId, string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT DISTINCT puzzle_id FROM collection_item WHERE player_id = :player AND collection_id IS NOT DISTINCT FROM :collection',
            ['player' => $playerId, 'collection' => $collectionId],
        );

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function puzzlesInAny(string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT DISTINCT puzzle_id FROM collection_item WHERE player_id = :player',
            ['player' => $playerId],
        );

        return $ids;
    }
}
