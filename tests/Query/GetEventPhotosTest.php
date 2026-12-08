<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Results\CommunityEventPhoto;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * GetEventPhotos (docs/features/galleries.md §5.1, E1): the team's Community tab lists the finishes it hid, marked; the
 * card's facts are what the page shows to everybody - never what a signed-in viewer's own allow list adds.
 *
 * WJPC 2024: TIME_09 (John), TIME_10 (Jane - private; Michael is on her allow list), TIME_11 (the admin, two photos).
 */
final class GetEventPhotosTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->photos(PuzzleSolvingTimeFixture::TIME_09, 'wjpc-john', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_10, 'wjpc-jane', 1);
        $this->photos(PuzzleSolvingTimeFixture::TIME_11, 'wjpc-admin', 2);
        $this->connection()->executeStatement(
            'INSERT INTO event_hidden_result (id, competition_id, puzzle_solving_time_id, hidden_by_id, hidden_at) VALUES (:id, :event, :time, NULL, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'event' => self::EVENT, 'time' => PuzzleSolvingTimeFixture::TIME_11],
        );
    }

    public function testTheTeamSeesTheFinishesItHidMarkedAndEverybodyElseDoesNot(): void
    {
        $query = $this->query();

        self::assertSame(['wjpc-john-cover'], self::paths($query->community(self::EVENT, false, 50, 0)));
        self::assertSame(1, $query->summary(self::EVENT, false)->community);
        self::assertSame(0, $query->summary(self::EVENT, false)->official, 'Official uploads come with E2');

        $team = $query->community(self::EVENT, true, 50, 0);
        $hidden = array_map(static fn (SharedResultPhoto|CommunityEventPhoto $photo): string => basename($photo->path, '.jpg') . ($photo instanceof SharedResultPhoto && $photo->hiddenFromEvent ? ' (hidden)' : ''), $team);
        sort($hidden);
        self::assertSame(['wjpc-admin-cover (hidden)', 'wjpc-admin-second (hidden)', 'wjpc-john-cover'], $hidden);
        self::assertSame(3, $query->summary(self::EVENT, true)->community, 'The team\'s pages list the hidden finishes too');
        self::assertSame(2, $query->summary(self::EVENT, true)->hiddenCommunity);
        self::assertSame(1, $query->summary(self::EVENT, true)->shownCommunity(), 'What others see');
        self::assertSame(0, $query->summary(self::EVENT, false)->hiddenCommunity);
    }

    public function testTheCardShowsWhatEverybodySees(): void
    {
        // Michael is on private Jane's allow list: her finish is on his page - not on the card
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_FAVORITES);
        $query = $this->query();
        self::assertContains('wjpc-jane-cover', self::paths($query->community(self::EVENT, false, 50, 0)));

        $facts = $query->cardFacts(self::EVENT);
        self::assertNotNull($facts);
        self::assertSame('WJPC 2024', $facts->title);
        self::assertSame(['players/p/wjpc-john-cover.jpg'], $facts->covers);
        self::assertSame(1, $facts->count);

        $this->connection()->executeStatement('UPDATE competition SET approved_at = NULL WHERE id = :id', ['id' => self::EVENT]);
        self::assertNull($query->cardFacts(self::EVENT), 'Waiting for approval');
        self::assertNull($query->cardFacts('not-a-uuid'));
    }

    public function testASeriesPickIsOnNoEditionsPage(): void
    {
        $query = $this->query();
        $edition = CompetitionSeriesFixture::EDITION_EJJ_69;

        // John's finish picked for the series only (no edition): on none of its editions' pages
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET competition_id = NULL, competition_series_id = :series WHERE id = :id', ['series' => CompetitionSeriesFixture::SERIES_EJJ, 'id' => PuzzleSolvingTimeFixture::TIME_09]);
        self::assertSame([], $query->community($edition, false, 50, 0));
        self::assertSame(0, $query->summary($edition, false)->community);

        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET competition_id = :edition WHERE id = :id', ['edition' => $edition, 'id' => PuzzleSolvingTimeFixture::TIME_09]);
        self::assertSame(['wjpc-john-cover'], self::paths($query->community($edition, false, 50, 0)), 'Picked for the edition: listed - or the test proves nothing');
    }

    /**
     * The event page's Photos card (`hasPhotos`, GetCompetitionEvents::sqlHasPhotos()) is a hand-written copy of the
     * listing's rules: it must answer what the card's (everybody's) listing answers - an old event whose only finish
     * is not listed shows no card
     */
    public function testTheEventPagesHasPhotosAgreesWithTheListing(): void
    {
        $connection = $this->connection();
        $events = self::getContainer()->get(GetCompetitionEvents::class);
        $hasPhotos = fn (): bool => $events->byId(self::EVENT, withPhotos: true)->hasPhotos;
        $listed = fn (): bool => ($this->query()->cardFacts(self::EVENT)->count ?? 0) > 0;

        // John's finish is the only one left
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE id IN (:jane, :admin)', ['jane' => PuzzleSolvingTimeFixture::TIME_10, 'admin' => PuzzleSolvingTimeFixture::TIME_11]);
        self::assertTrue($hasPhotos());
        self::assertTrue($listed());

        $round = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;
        $cases = [
            'hidden by the team' => [
                "INSERT INTO event_hidden_result (id, competition_id, puzzle_solving_time_id, hidden_by_id, hidden_at) VALUES ('" . Uuid::uuid7()->toString() . "', '" . self::EVENT . "', '" . PuzzleSolvingTimeFixture::TIME_09 . "', NULL, " . TestClock::SQL_NOW . ')',
                "DELETE FROM event_hidden_result WHERE puzzle_solving_time_id = '" . PuzzleSolvingTimeFixture::TIME_09 . "'",
            ],
            'switched off' => [
                "UPDATE result_media SET photos_public = false WHERE puzzle_solving_time_id = '" . PuzzleSolvingTimeFixture::TIME_09 . "'",
                "UPDATE result_media SET photos_public = true WHERE puzzle_solving_time_id = '" . PuzzleSolvingTimeFixture::TIME_09 . "'",
            ],
            'a private player' => [
                "UPDATE player SET is_private = true WHERE id = '" . PlayerFixture::PLAYER_REGULAR . "'",
                "UPDATE player SET is_private = false WHERE id = '" . PlayerFixture::PLAYER_REGULAR . "'",
            ],
            'needs verification' => [
                "UPDATE puzzle_solving_time SET suspicious = true WHERE id = '" . PuzzleSolvingTimeFixture::TIME_09 . "'",
                "UPDATE puzzle_solving_time SET suspicious = false WHERE id = '" . PuzzleSolvingTimeFixture::TIME_09 . "'",
            ],
            'a puzzle a round keeps secret (a manual reveal not made yet), not site-wide' => [
                "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) SELECT '" . Uuid::uuid7()->toString() . "', '{$round}', pst.puzzle_id, false, false, 'automatic', false FROM puzzle_solving_time pst WHERE pst.id = '" . PuzzleSolvingTimeFixture::TIME_09 . "' AND NOT EXISTS (SELECT 1 FROM competition_round_puzzle crp WHERE crp.round_id = '{$round}' AND crp.puzzle_id = pst.puzzle_id); UPDATE competition_round_puzzle SET hide_until_round_starts = true, reveal_mode = 'manual', reveal_at = NULL, hides_everywhere = false WHERE round_id = '{$round}' AND puzzle_id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = '" . PuzzleSolvingTimeFixture::TIME_09 . "')",
                "UPDATE competition_round_puzzle SET reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE round_id = '{$round}'",
            ],
            'a puzzle a round keeps back' => [
                "UPDATE competition_round SET unboxed = true, results_first_published_at = NULL WHERE id = '{$round}'; INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) SELECT '" . Uuid::uuid7()->toString() . "', '{$round}', pst.puzzle_id, false, false, 'automatic', false FROM puzzle_solving_time pst WHERE pst.id = '" . PuzzleSolvingTimeFixture::TIME_09 . "' AND NOT EXISTS (SELECT 1 FROM competition_round_puzzle crp WHERE crp.round_id = '{$round}' AND crp.puzzle_id = pst.puzzle_id)",
                "UPDATE competition_round SET results_first_published_at = " . TestClock::SQL_NOW . " WHERE id = '{$round}'",
            ],
        ];

        foreach ($cases as $case => [$apply, $revert]) {
            $connection->executeStatement($apply);
            self::assertFalse($listed(), "{$case}: listed - the case proves nothing");
            self::assertFalse($hasPhotos(), "{$case}: the event page still shows its Photos card");
            $connection->executeStatement($revert);
            self::assertTrue($hasPhotos(), "{$case}: reverted");
        }
    }

    /**
     * @param list<SharedResultPhoto|CommunityEventPhoto> $photos
     * @return list<string>
     */
    private static function paths(array $photos): array
    {
        return array_map(static fn (SharedResultPhoto|CommunityEventPhoto $photo): string => basename($photo->path, '.jpg'), $photos);
    }

    private function photos(string $timeId, string $prefix, int $count): void
    {
        $connection = $this->connection();
        $names = ['cover', 'second', 'third'];
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $prefix . '-cover.jpg', 'id' => $timeId]);

        for ($position = 2; $position <= $count; $position++) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (:photo, :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['photo' => Uuid::uuid7()->toString(), 'id' => $timeId, 'path' => 'players/p/' . $prefix . '-' . $names[$position - 1] . '.jpg', 'position' => $position],
            );
        }

        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => $timeId],
        );
    }

    private function query(): GetEventPhotos
    {
        return self::getContainer()->get(GetEventPhotos::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
