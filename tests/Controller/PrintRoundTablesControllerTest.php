<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class PrintRoundTablesControllerTest extends WebTestCase
{
    public function testPrintPageRendersForMaintainer(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/print-round-tables/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        $this->assertResponseIsSuccessful();
        // The row's own name, its position not glued to it ("Row 11")
        self::assertSame(['Row 1', 'Row 2'], $crawler->filter('.row-label')->each(static fn (Crawler $label): string => $label->text()));
        self::assertCount(1, $crawler->filter('.print-bar .print'));
    }

    public function testWithoutATablePlanThereIsNothingToPrint(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/print-round-tables/' . CompetitionRoundFixture::ROUND_WJPC_FINAL);

        self::assertCount(0, $crawler->filter('.print-bar .print'));
        self::assertSame('No table plan yet', $crawler->filter('.no-plan p')->text());
        self::assertSame('/en/generate-table-layout/' . CompetitionRoundFixture::ROUND_WJPC_FINAL, $crawler->filter('.no-plan a')->attr('href'));
    }
}
