<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The organiser's round edit says when its time limit was typed by a player recording an unfinished result while the
 * round had none (docs/features/competitions-management/unfinished-results-plan.md, status "typed time limit") - saving
 * the round makes it theirs (UnfinishedTypedTimeLimitTest covers the save).
 */
final class RoundLimitFromResultNoteTest extends WebTestCase
{
    public function testTheRoundEditSaysAPlayerAddedTheLimit(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $url = '/en/edit-event-round/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;

        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="round-limit-from-result"]'));

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET minutes_limit_filled_by_id = :player, minutes_limit_filled_at = :at WHERE id = :id',
            ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'at' => (new DateTimeImmutable('2026-11-30 10:00:00'))->format('Y-m-d H:i:s'), 'id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );

        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('A player added this time limit with their result', $crawler->filter('[data-testid="round-limit-from-result"]')->text());
    }
}
