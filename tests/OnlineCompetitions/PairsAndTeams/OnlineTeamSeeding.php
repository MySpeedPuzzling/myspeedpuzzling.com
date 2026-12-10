<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\PairsAndTeams;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * An online event of its own with one pair/team round using online timing and one pair/team the organiser created
 * (docs/features/online-competitions/join-link.md §3.3) - every member with a personal link. Seeded per test (DAMA
 * rolls it back), so the fixture's Online Test Cup and its characterisation tests stay untouched.
 *
 * @phpstan-type SeededTeam array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>}
 */
trait OnlineTeamSeeding
{
    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param list<string> $memberNames
     * @return SeededTeam
     */
    private function seedTeam(RoundCategory $category, array $memberNames, null|string $teamName = null, bool $withTokens = true): array
    {
        $em = $this->em();
        $admin = $em->find(Player::class, PlayerFixture::PLAYER_ADMIN);
        assert($admin instanceof Player);
        $puzzle = $em->find(Puzzle::class, PuzzleFixture::PUZZLE_500_01);
        assert($puzzle instanceof Puzzle);

        $now = TestClock::now();
        $startsAt = $now->modify('+7 days')->setTime(18, 0);
        $setUpAt = $now->modify('-1 day');

        $competition = new Competition(
            id: Uuid::uuid7(),
            name: 'Team Online Cup',
            slug: 'team-online-cup-' . substr(Uuid::uuid7()->getHex()->toString(), -8),
            shortcut: null,
            logo: null,
            description: null,
            link: null,
            registrationLink: null,
            resultsLink: null,
            location: null,
            locationCountryCode: null,
            dateFrom: $startsAt,
            dateTo: $startsAt,
            tag: null,
            isOnline: true,
            addedByPlayer: $admin,
            approvedAt: $setUpAt,
            approvedByPlayer: $admin,
            createdAt: $setUpAt,
            isDraft: true,
        );
        $em->persist($competition);

        $round = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $competition,
            name: $category === RoundCategory::Duo ? 'Pairs Online' : 'Teams Online',
            minutesLimit: 60,
            startsAt: $startsAt,
            category: $category,
            slug: 'online-' . $category->value,
            timezone: 'Europe/Prague',
        );
        $em->persist($round);
        $em->persist(new CompetitionRoundPuzzle(id: Uuid::uuid7(), round: $round, puzzle: $puzzle));
        $em->persist(new OnlineRound(id: Uuid::uuid7(), round: $round, enabledAt: $setUpAt, enabledBy: $admin));

        $team = new CompetitionTeam(Uuid::uuid7(), $round, $teamName);
        $em->persist($team);

        $members = [];

        foreach ($memberNames as $name) {
            $participant = new CompetitionParticipant(
                id: Uuid::uuid7(),
                name: $name,
                country: 'cz',
                competition: $competition,
                source: ParticipantSource::Imported,
            );
            $token = OnlineToken::generate();

            if ($withTokens) {
                $participant->assignOnlineToken($token, $setUpAt);
            }

            $em->persist($participant);

            $row = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round, $team);
            $em->persist($row);

            $members[] = [
                'participantId' => $participant->id->toString(),
                'rowId' => $row->id->toString(),
                'token' => $token,
                'name' => $name,
            ];
        }

        $em->flush();

        return [
            'competitionId' => $competition->id->toString(),
            'roundId' => $round->id->toString(),
            'teamId' => $team->id->toString(),
            'members' => $members,
        ];
    }

    /**
     * Another pair/team in the same round, each member with a link
     *
     * @param list<string> $memberNames
     * @return array{teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>}
     */
    private function seedAnotherTeam(string $roundId, array $memberNames): array
    {
        $em = $this->em();
        $round = $em->find(CompetitionRound::class, $roundId);
        assert($round instanceof CompetitionRound);
        $team = new CompetitionTeam(Uuid::uuid7(), $round);
        $em->persist($team);
        $members = [];

        foreach ($memberNames as $name) {
            $participant = new CompetitionParticipant(
                id: Uuid::uuid7(),
                name: $name,
                country: 'cz',
                competition: $round->competition,
                source: ParticipantSource::Imported,
            );
            $token = OnlineToken::generate();
            $participant->assignOnlineToken($token, TestClock::now()->modify('-1 day'));
            $em->persist($participant);
            $row = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round, $team);
            $em->persist($row);
            $members[] = ['participantId' => $participant->id->toString(), 'rowId' => $row->id->toString(), 'token' => $token, 'name' => $name];
        }

        $em->flush();

        return ['teamId' => $team->id->toString(), 'members' => $members];
    }

    /**
     * A later round of the same event using online timing, nobody entered in it - its id
     */
    private function seedLaterOnlineRound(string $roundId): string
    {
        $em = $this->em();
        $earlier = $em->find(CompetitionRound::class, $roundId);
        assert($earlier instanceof CompetitionRound);
        $admin = $em->find(Player::class, PlayerFixture::PLAYER_ADMIN);
        assert($admin instanceof Player);

        $round = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $earlier->competition,
            name: 'Later Online',
            minutesLimit: 60,
            startsAt: TestClock::now()->modify('+1 day'),
            category: $earlier->category,
            slug: 'later-online',
            timezone: 'Europe/Prague',
        );
        $em->persist($round);
        $em->persist(new OnlineRound(id: Uuid::uuid7(), round: $round, enabledAt: TestClock::now()->modify('-1 day'), enabledBy: $admin));
        $em->flush();

        return $round->id->toString();
    }

    /**
     * The round's clock started $secondsAgo seconds ago - its start in epoch ms
     */
    private function startRound(string $roundId, int $secondsAgo = 1800): int
    {
        $round = $this->em()->find(CompetitionRound::class, $roundId);
        assert($round instanceof CompetitionRound);
        $round->startStopwatch(TestClock::now()->modify("-{$secondsAgo} seconds"));
        $this->em()->flush();

        $startedAt = $round->stopwatchStartedAt;
        assert($startedAt !== null);

        return RoundClock::milliseconds($startedAt);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function phoneEvent(string $type, int $clientMs, string $roundId, array $data = []): array
    {
        return [
            'id' => Uuid::uuid7()->toString(),
            'type' => $type,
            'clientMs' => $clientMs,
            'perfMs' => 1_000.5,
            'offsetMs' => -12.5,
            'rttMs' => 40,
            'roundId' => $roundId,
            'data' => $data,
        ];
    }
}
