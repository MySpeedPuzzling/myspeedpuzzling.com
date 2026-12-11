<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Insights;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Insights\ViewerLineUps;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LineUpKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The viewer's line-ups of the estimate card (docs/features/pair-team-predictions/README.md D2, D3, D7): the picker's
 * order, the default tab from the last 30 days, blocked either way never, private partners masked, archived kept out.
 */
final class ViewerLineUpsTest extends KernelTestCase
{
    use ComparisonSeeding;

    public function testTheOrderIsThePickersAndTheTabFollowsTheHabit(): void
    {
        self::bootKernel();
        $now = TestClock::now();
        $viewer = $this->seedPlayer('Viewer');
        $anna = $this->seedPlayer('Anna');
        $tom = $this->seedPlayer('Tom');
        $eva = $this->seedPlayer('Eva');

        // Puzzled with often long ago, with Tom + Eva once recently, with Anna recently and more than once
        $old = $this->seedTeam([$viewer, $eva]);
        $recentTeam = $this->seedTeam([$viewer, $tom, $eva]);
        $recentPair = $this->seedTeam([$viewer, $anna]);
        $guestPair = $this->seedTeam([$viewer], ['Grandma']);

        foreach (range(1, 6) as $i) {
            $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_01, 3600, $now->modify("-{$i} months -40 days"), teamId: $old);
        }

        $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_02, 2400, $now->modify('-5 days'), teamId: $recentTeam);

        foreach (range(1, 3) as $i) {
            $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_03, 2000, $now->modify("-{$i} days"), teamId: $recentPair);
        }

        $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_04, 2000, $now->modify('-200 days'), teamId: $guestPair);
        $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_05, 4000, $now->modify('-2 days'));

        $choices = $this->lineUps()->forViewer($this->profile($viewer));

        self::assertSame([$recentPair, $recentTeam, $old, $guestPair], array_map(static fn ($lineUp): null|string => $lineUp->teamId, $choices->lineUps), 'recent first (latest), then by results together');
        self::assertSame($recentPair, $choices->defaultPair?->teamId);
        self::assertSame($recentTeam, $choices->defaultTeam?->teamId);
        // Last 30 days: 3 pair results, 1 team, 1 solo
        self::assertSame(LineUpKind::Pair, $choices->defaultTabKind());

        $pair = $choices->byTeamId($recentPair);
        self::assertNotNull($pair);
        self::assertSame(3, $pair->resultsTogether);
        self::assertSame('Anna', $pair->membersLabel());
        self::assertNotContains($viewer, array_map(static fn ($member): null|string => $member->playerId, $pair->members), 'the viewer is never one of the members shown');
        self::assertSame(LineUpKind::Pair, $choices->byTeamId($guestPair)?->kind(), 'a guest counts toward the size');
        self::assertNull($choices->byTeamId('018d0000-0000-0000-0000-00000000dead'), 'a team the viewer is not in is no choice');
    }

    public function testATieOrNoRecentResultsOpensSolo(): void
    {
        self::assertSame(LineUpKind::Solo, ViewerLineUps::habit(null));
        self::assertSame(LineUpKind::Solo, ViewerLineUps::habit('{"solo": 2, "pair": 2, "team": 0}'));
        self::assertSame(LineUpKind::Pair, ViewerLineUps::habit('{"solo": 1, "pair": 2, "team": 0}'));
        self::assertSame(LineUpKind::Team, ViewerLineUps::habit('{"solo": 0, "pair": 1, "team": 4}'));
        self::assertSame(LineUpKind::Solo, ViewerLineUps::habit('{"solo": 0, "pair": 0, "team": 0}'));
    }

    public function testATeamWithAPlayerBlockedEitherWayIsNoChoice(): void
    {
        self::bootKernel();
        $now = TestClock::now();
        $viewer = $this->seedPlayer('Viewer');
        $blockedByViewer = $this->seedPlayer('Blocked by viewer');
        $blockerOfViewer = $this->seedPlayer('Blocks the viewer');
        $friend = $this->seedPlayer('Friend');

        $first = $this->seedTeam([$viewer, $blockedByViewer]);
        $second = $this->seedTeam([$viewer, $blockerOfViewer, $friend]);
        $kept = $this->seedTeam([$viewer, $friend]);

        foreach ([$first, $second, $kept] as $team) {
            $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_01, 3000, $now->modify('-3 days'), teamId: $team);
        }

        $this->seedBlock($viewer, $blockedByViewer);
        $this->seedBlock($blockerOfViewer, $viewer);

        $choices = $this->lineUps()->forViewer($this->profile($viewer));

        self::assertSame([$kept], array_map(static fn ($lineUp): null|string => $lineUp->teamId, $choices->lineUps));
        self::assertNull($choices->defaultTeam, 'the team with the player who blocked the viewer is gone');
    }

    public function testAPrivatePartnerIsMaskedWithoutAnId(): void
    {
        self::bootKernel();
        $viewer = $this->seedPlayer('Viewer');
        $private = $this->seedPlayer('Secret Partner', private: true, code: 'secretp1');
        $team = $this->seedTeam([$viewer, $private]);
        $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_01, 3000, TestClock::now()->modify('-3 days'), teamId: $team);

        $lineUp = $this->lineUps()->forViewer($this->profile($viewer))->byTeamId($team);

        self::assertNotNull($lineUp);
        self::assertCount(1, $lineUp->members);
        self::assertTrue($lineUp->members[0]->masked);
        self::assertNull($lineUp->members[0]->playerId, 'a masked member carries no player id');
        self::assertNull($lineUp->members[0]->avatar);
        self::assertSame('#SECRETP1', $lineUp->members[0]->label, 'the code, as the add form shows a private co-puzzler');
    }

    public function testAnArchivedTeamStaysOutOfTheChoices(): void
    {
        self::bootKernel();
        $viewer = $this->seedPlayer('Viewer');
        $anna = $this->seedPlayer('Anna');
        $team = $this->seedTeam([$viewer, $anna]);
        $this->seedTime($viewer, PuzzleFixture::PUZZLE_500_01, 3000, TestClock::now()->modify('-3 days'), teamId: $team);
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO puzzling_team_archive (id, team_id, player_id, archived_at) VALUES (:id, :team, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'team' => $team, 'player' => $viewer],
        );

        self::assertTrue($this->lineUps()->forViewer($this->profile($viewer))->isEmpty());
    }

    private function lineUps(): ViewerLineUps
    {
        /** @var ViewerLineUps $lineUps */
        $lineUps = self::getContainer()->get(ViewerLineUps::class);
        $lineUps->reset();

        return $lineUps;
    }

    private function profile(string $playerId): PlayerProfile
    {
        /** @var GetPlayerProfile $profiles */
        $profiles = self::getContainer()->get(GetPlayerProfile::class);

        return $profiles->byId($playerId);
    }
}
