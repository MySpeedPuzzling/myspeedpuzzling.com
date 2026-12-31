<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PlayerElo;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\FoldAssertions;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MspRatingLadderControllerTest extends WebTestCase
{
    use FoldAssertions;

    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/msp-rating');

        $this->assertResponseIsSuccessful();
        // On a phone everybody's search goes to the top (assets/search_to_top.js)
        self::assertCount(1, $crawler->filter('.search-field[data-controller~="search-to-top"]'));
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/msp-rating');

        $this->assertResponseIsSuccessful();

        // Not rated yet: what is missing, readable while it is folded; closing it by its line is remembered
        $missing = $crawler->filter('[data-testid="rating-qualification"]');
        self::assertCount(1, $missing);
        self::assertNotNull($missing->attr('open'));
        // Two facts, each in one piece; the dot between them is drawn, so none stands at the end of a line on a phone
        $facts = $missing->filter('summary .fold-note.facts-line--auto > span')->each(static fn (Crawler $fact): string => $fact->text());
        self::assertCount(2, $facts);
        self::assertMatchesRegularExpression('~^\d+\x{A0}/\x{A0}\d+\x{A0}first\x{A0}attempts$~u', $facts[0]);
        self::assertMatchesRegularExpression('~^\d+\x{A0}/\x{A0}\d+\x{A0}total\x{A0}solves$~u', $facts[1]);
        // A German noun keeps its capital
        $german = $browser->request('GET', '/de/msp-rating')->filter('[data-testid="rating-qualification"] .fold-note')->text();
        self::assertMatchesRegularExpression('~^\d+\x{A0}/\x{A0}\d+\x{A0}Erstversuche \d+\x{A0}/\x{A0}\d+\x{A0}Gesamtlösungen$~u', $german);
        self::assertSame('toggle->collapsible-hint#toggled', $missing->attr('data-action'));
        self::assertSame('msp_rating_qualification', $missing->attr('data-collapsible-hint-type-value'));
        self::assertSame('true', $missing->attr('data-collapsible-hint-signed-in-value'));
        self::assertCount(1, $missing->filter('button[data-action="collapsible-hint#hide"]'));

        $browser->request('POST', '/en/dismiss-hint', ['type' => 'msp_rating_qualification']);
        self::assertFolds([''], $browser->request('GET', '/en/msp-rating')->filter('[data-testid="rating-qualification"]'));
    }

    public function testOldUrlRedirects(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/msp-elo');

        $this->assertResponseRedirects('/en/msp-rating', 301);
    }

    public function testThePositionLineAndTheRatingCardShowTheSameRankAndTotal(): void
    {
        // Reported 2026-10-06: #300 of 1126 on the ladder, #303 of 1136 on the profile at the same moment - the
        // profile card still counted the players who opted out of rankings. The ladder's card became the position line
        // of the board (design-spec §4), on the unfiltered list it must still say what the rating card says (on Statistics since 2026-12-27)
        $browser = self::createClient();
        $container = self::getContainer();

        /** @var PlayerRepository $players */
        $players = $container->get(PlayerRepository::class);
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);

        $ratings = [
            PlayerFixture::PLAYER_ADMIN => 1500.0,
            PlayerFixture::PLAYER_WITH_FAVORITES => 1450.0,
            PlayerFixture::PLAYER_REGULAR => 1400.0,
            PlayerFixture::PLAYER_WITH_STRIPE => 1200.0,
        ];

        foreach ($ratings as $playerId => $rating) {
            $em->persist(new PlayerElo(id: Uuid::uuid7(), player: $players->get($playerId), piecesCount: 500, computedAt: TestClock::now(), eloRating: $rating));
        }

        $players->get(PlayerFixture::PLAYER_ADMIN)->changeRankingOptedOut(true);
        $em->flush();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $ladder = $browser->request('GET', '/en/msp-rating');
        $this->assertResponseIsSuccessful();
        $positionLine = $ladder->filter('[data-testid="lb-position"]')->text();

        $statistics = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);
        $this->assertResponseIsSuccessful();
        $ratingCard = $statistics->filter('[data-live-name-value="PlayerRatingProfile"]')->text();

        self::assertStringContainsString('Ranked among 3 players', $ratingCard);
        self::assertStringContainsString('#2', $ratingCard);
        self::assertStringContainsString('#2', $positionLine);
        self::assertStringContainsString('3', $positionLine);
        self::assertSame('2', trim($ladder->filter('#my-rating-row .lb-rank')->text()));
        self::assertCount(1, $ladder->filter('#my-rating-row .lb-player-you'), '"You" goes under the name where there is no room beside it');
    }

    public function testTheBoardHasNoPageNumbersAndAnOldPageLinkLandsOnTheWindow(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/msp-rating?page=13');

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.pagination'));
    }

    public function testAGuestIsAskedToSignInToSeeWhereTheyStand(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/msp-rating');

        self::assertStringContainsString('See where you stand on this board', $crawler->filter('[data-testid="lb-not-on-board"]')->text());
        self::assertStringStartsWith('/login', (string) $crawler->filter('[data-testid="lb-not-on-board"] a')->attr('href'));
    }

    public function testAPrivateProfileIsToldWhyItIsNotListed(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $browser->request('GET', '/en/msp-rating');

        self::assertStringContainsString('Your profile is private', $crawler->filter('[data-testid="lb-not-on-board"]')->text());
    }
}
