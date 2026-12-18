<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\MessageHandler\CountRankingsWhenRoundResultsPublished;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What makes a ranking over time count a round again (docs/features/leagues/ranking.md "Lines by themselves").
 */
final class RankingsFollowingResultsTest extends KernelTestCase
{
    use WithRankingData;

    public function testEveryChangeOfPublishedResultsCountsTheRoundAgain(): void
    {
        $data = $this->rankingData();
        $spring = $data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $second = $data->round($spring['event'], 'Second chance', '2026-03-07 12:00:00');
        $unpublished = $data->round($spring['event'], 'Warm-up', '2026-03-07 08:00:00', published: false);
        $elsewhere = $data->event('Elsewhere', '2026-03-07 10:00:00', ['Robin Vale' => 1800], organizationId: null);
        $updates = self::getContainer()->get(CompetitionDisplayLiveUpdates::class);

        // No ranking anywhere: nothing to do
        $updates->resultsChanged($spring['round']);
        self::assertSame([], $this->queued());

        $ranking = $data->ranking();
        $this->queued();

        $updates->resultsChanged($spring['round']);
        self::assertSame([$ranking . ' ' . $spring['round']], $this->queued());

        $updates->resultsChangedInCompetition($spring['event']);
        $both = [$ranking . ' ' . $spring['round'], $ranking . ' ' . $second];
        sort($both);
        self::assertSame($both, $this->queued());

        $updates->roundsChanged($spring['event']);
        self::assertSame($both, $this->queued());

        $updates->resultsChanged($unpublished);
        $updates->resultsChanged($elsewhere['round']);
        self::assertSame([], $this->queued());

        // Taken back: the round still has its lines in the ranking
        $data->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE competition_id = :id', ['id' => $spring['event']]);
        $updates->roundChanged($spring['round']);
        $updates->roundChanged($second);
        self::assertSame([$ranking . ' ' . $spring['round']], $this->queued());
    }

    public function testPublishingARoundCountsIt(): void
    {
        $data = $this->rankingData();
        $ranking = $data->ranking();
        $spring = $data->event('Spring', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $this->queued();

        (self::getContainer()->get(CountRankingsWhenRoundResultsPublished::class))(new OfficialRoundResultsPublished(Uuid::fromString($spring['round'])));

        self::assertSame([$ranking . ' ' . $spring['round']], $this->queued());
    }

    public function testTheNightlyCommandQueuesEveryRanking(): void
    {
        $ranking = $this->rankingData()->ranking();
        $this->queued();
        self::assertNotNull(self::$kernel);

        (new CommandTester((new Application(self::$kernel))->find('myspeedpuzzling:recalculate-rankings')))->execute([]);

        self::assertSame([$ranking], $this->queued());
    }

    /**
     * @return list<string> "<ranking>[ <round>]" of what was queued since the last call
     */
    private function queued(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $queued = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof RecalculateRankingRound) {
                $queued[] = $message->leagueId . ' ' . $message->roundId;
            } elseif ($message instanceof RecalculateRanking) {
                $queued[] = $message->leagueId;
            }
        }

        $transport->reset();
        sort($queued);

        return $queued;
    }
}
