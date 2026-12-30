<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * RoundNames on the pages: a name we made is in the reader's language and the same everywhere on the page, a typed one
 * stays, and what is not a players' page keeps the stored name.
 */
final class RoundNamesOnPagesTest extends WebTestCase
{
    public function testTheEventAndItsRoundSayOurNameInTheReadersLanguage(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);

        /** @var list<array{id: string, slug: string}> $rounds */
        $rounds = $database->fetchAllAssociative('SELECT id, slug FROM competition_round WHERE competition_id = :id ORDER BY starts_at, id', ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        self::assertGreaterThan(1, count($rounds));
        [$ours, $typed] = $rounds;
        $database->executeStatement("UPDATE competition_round SET name = 'Pairs 2', generated_name = '{\"kind\": \"category\", \"category\": \"duo\", \"numbers\": [2]}' WHERE id = :id", ['id' => $ours['id']]);
        $database->executeStatement("UPDATE competition_round SET name = 'Pairs 7' WHERE id = :id", ['id' => $typed['id']]);

        foreach (['/en/events/results-cup' => 'Pairs 2', '/eventy/results-cup' => 'Dvojice 2'] as $url => $name) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $names = $crawler->filter('.ev-round-name')->each(static fn ($node): string => trim($node->text()));
            self::assertContains($name, $names);
            self::assertContains('Pairs 7', $names);
            // A dot of the round's colour and dark words, no box
            self::assertCount(0, $crawler->filter('.ev-round-name[style]'));
            self::assertCount(count($names), $crawler->filter('.ev-round-name > .round-dot[style^="background-color: #"]'));
        }

        self::assertStringNotContainsString('Pairs 2', $crawler->filter('main')->text());

        $crawler = $browser->request('GET', '/eventy/results-cup/vysledky/' . $ours['slug']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dvojice 2', $crawler->filter('title')->text());
        self::assertSame('Dvojice 2', trim($crawler->filter('h1 .ev-round-name')->text()));
        self::assertStringNotContainsString('Pairs 2', (string) $browser->getResponse()->getContent());
        self::assertStringContainsString('Pairs 7', $crawler->filter('.ev-round-nav')->text());
    }
}
