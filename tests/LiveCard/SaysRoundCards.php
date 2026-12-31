<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\LiveCard;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Services\LiveCard\RoundCards;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\TestClock;

/**
 * For the canaries: a round two players solve as a pair, and all its card on the lock screen says to one of them - waiting,
 * running, over and with the results out (docs/features/mobile-apps/lock-screen.md "A round")
 */
trait SaysRoundCards
{
    private function pairInARound(string $playerId, string $partnerId, string $partnerName): void
    {
        $database = self::getContainer()->get(Connection::class);
        $roundId = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement('DELETE FROM competition_participant_round WHERE round_id = ?', [$roundId]);
        $database->executeStatement('UPDATE competition SET competitor_pages = true, competitor_pages_live_results = true WHERE id = ?', [CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024]);
        $database->insert('competition_team', ['id' => $teamId, 'round_id' => $roundId, 'name' => $partnerName . ' and me', 'result_seconds' => 3492]);

        foreach ([$playerId => 'Me', $partnerId => $partnerName] as $id => $name) {
            $participantId = Uuid::uuid7()->toString();
            $database->executeStatement('DELETE FROM competition_participant WHERE competition_id = ? AND player_id = ?', [CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $id]);
            $database->insert('competition_participant', ['id' => $participantId, 'name' => $name, 'competition_id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'player_id' => $id, 'source' => 'self_joined']);
            $database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $participantId, 'round_id' => $roundId, 'team_id' => $teamId]);
        }
    }

    private function everythingTheRoundCardSaysTo(string $playerId): string
    {
        $database = self::getContainer()->get(Connection::class);
        $getRoundCard = self::getContainer()->get(GetRoundCard::class);
        $roundCards = self::getContainer()->get(RoundCards::class);
        $roundId = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $inMinutes = static fn (int $minutes): string => TestClock::now()->modify(sprintf('%+d minutes', $minutes))->format('Y-m-d H:i:s');
        $said = '';

        foreach (
            [
                ['starts_at' => $inMinutes(10), 'stopwatch_status' => null, 'stopwatch_started_at' => null],
                ['starts_at' => $inMinutes(-10), 'stopwatch_status' => 'running', 'stopwatch_started_at' => $inMinutes(-10)],
                ['starts_at' => $inMinutes(-95), 'stopwatch_status' => 'running', 'stopwatch_started_at' => $inMinutes(-95)],
                ['results_published_at' => $inMinutes(-1)],
            ] as $state
        ) {
            $database->update('competition_round', ['category' => 'duo', 'minutes_limit' => 90, 'day_known' => 'true', 'start_time_known' => 'true', ...$state], ['id' => $roundId]);
            $facts = $getRoundCard->facts($roundId);
            $person = $getRoundCard->people($roundId, [$playerId])[$playerId] ?? null;
            self::assertNotNull($facts);
            self::assertNotNull($person, 'No canary: they have no card');
            $card = $roundCards->compose($facts, $person, $roundCards->official($facts), 1);
            self::assertNotNull($card);
            $said .= json_encode($card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        }

        self::assertStringContainsString('58:12', $said, 'No canary: their own time is not there');

        return $said;
    }
}
