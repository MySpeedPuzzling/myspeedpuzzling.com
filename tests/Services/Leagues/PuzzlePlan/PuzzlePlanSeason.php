<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantLink;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryPuzzle;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * A pairs league for the puzzle plan's tests: evenings (each an event of its own, with one round a week), their teams
 * entered into every night, and the puzzles on the first night only or on all of them ("pick 1").
 */
final class PuzzlePlanSeason
{
    public string $leagueId = '';
    /** @var array<string, string> team name => entrant id */
    public array $teams = [];
    /** @var array<string, string> evening => event id */
    public array $events = [];
    /** @var array<string, array<int, string>> evening => week (1..) => round id */
    public array $rounds = [];
    /** @var array<int, string> week (1..) => id */
    public array $weeks = [];
    /** @var array<string, string> division name => id */
    public array $divisions = [];
    /** @var array<string, array<int, string>> team name => week => entry id (CompetitionTeam) */
    public array $entries = [];

    private function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<string, array{teams: list<string>, day?: int, division?: string, side?: string, puzzles?: list<string>}> $evenings by the event's name; day = days after the first night
     * @param list<string> $puzzles on the nights of every evening without its own
     */
    public static function create(EntityManagerInterface $entityManager, string $organiserId, DateTimeImmutable $firstNight, int $weeks, array $evenings, array $puzzles, bool $onEveryNight = true, string $name = 'Lantern Street Puzzle League'): self
    {
        $season = new self($entityManager);
        $organiser = $entityManager->find(Player::class, $organiserId) ?? throw new \LogicException('No organiser.');
        $slug = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
        $created = $firstNight->modify('-30 days');
        $series = new CompetitionSeries(
            id: Uuid::uuid7(),
            name: $name,
            slug: $slug($name),
            logo: null,
            description: null,
            link: null,
            isOnline: false,
            location: 'Brookfield',
            locationCountryCode: 'us',
            addedByPlayer: $organiser,
            approvedAt: $created,
            createdAt: $created,
        );
        $league = new League(Uuid::uuid7(), $name, $slug($name), $series, null, RoundCategory::Duo, new LeagueRules(), $created, $organiser, publishedAt: $created);
        $season->leagueId = $league->id->toString();
        $entityManager->persist($series);
        $entityManager->persist($league);
        $divisions = [];
        $sides = [];
        $leagueWeeks = [];

        for ($number = 1; $number <= $weeks; $number++) {
            $leagueWeeks[$number] = new LeagueWeek(Uuid::uuid7(), $league, $number, null, $firstNight->modify(sprintf('+%d weeks', $number - 1)));
            $season->weeks[$number] = $leagueWeeks[$number]->id->toString();
            $entityManager->persist($leagueWeeks[$number]);
        }

        foreach ($evenings as $evening => $facts) {
            $starts = $firstNight->modify(sprintf('+%d days', $facts['day'] ?? 0));
            $division = isset($facts['division']) ? $divisions[$facts['division']] ??= $season->persist(new LeagueDivision(Uuid::uuid7(), $league, $facts['division'], count($divisions) + 1)) : null;
            $side = isset($facts['side']) ? $sides[$facts['side']] ??= $season->persist(new LeagueGroup(Uuid::uuid7(), $league, $facts['side'], count($sides) + 1)) : null;

            if ($division !== null) {
                $season->divisions[$division->name] = $division->id->toString();
            }

            $event = $season->persist(new Competition(
                id: Uuid::uuid7(),
                name: $evening,
                slug: $slug($name . ' ' . $evening),
                shortcut: null,
                logo: null,
                description: null,
                link: null,
                registrationLink: null,
                resultsLink: null,
                location: 'Brookfield',
                locationCountryCode: 'us',
                dateFrom: $starts,
                dateTo: $starts->modify(sprintf('+%d weeks', $weeks - 1)),
                tag: null,
                isOnline: false,
                series: $series,
                addedByPlayer: $organiser,
                approvedAt: $created,
                createdAt: $created,
            ));
            $season->events[$evening] = $event->id->toString();
            $members = [];

            foreach ($facts['teams'] as $team) {
                $entrant = $season->persist(new LeagueEntrant(Uuid::uuid7(), $league, $team, LeagueEntrantSource::Manual, $created, $division, $side));
                $season->teams[$team] = $entrant->id->toString();

                foreach ([$team . ' One', $team . ' Two'] as $person) {
                    $participant = $season->persist(new CompetitionParticipant(id: Uuid::uuid7(), name: $person, country: 'us', competition: $event, source: ParticipantSource::Imported));
                    $season->persist(new LeagueEntrantLink(Uuid::uuid7(), $league, $entrant, $participant, LeagueLinkKind::Linked, LeagueLinkVia::Organiser, $created));
                    $members[$team][] = $participant;
                }
            }

            foreach ($leagueWeeks as $number => $week) {
                $round = $season->persist(new CompetitionRound(
                    id: Uuid::uuid7(),
                    competition: $event,
                    name: 'Week ' . $number,
                    minutesLimit: 90,
                    startsAt: $starts->modify(sprintf('+%d weeks', $number - 1)),
                    category: RoundCategory::Duo,
                    slug: 'week-' . $number,
                    timezone: 'America/Chicago',
                ));
                $season->rounds[$evening][$number] = $round->id->toString();
                $season->persist(new LeagueWeekRound(Uuid::uuid7(), $week, $round, $division, leagueGroup: $side));

                if ($onEveryNight || $number === 1) {
                    foreach ($facts['puzzles'] ?? $puzzles as $position => $puzzleId) {
                        $row = $season->persist(new CompetitionRoundPuzzle(Uuid::uuid7(), $round, $entityManager->find(Puzzle::class, $puzzleId) ?? throw new \LogicException('No puzzle.')));
                        $row->placeAt($position + 1, null);
                    }

                    $round->puzzleFormat = RoundPuzzleFormat::Pick;
                    $round->puzzlesToSolve = 1;
                }

                foreach ($members as $team => $people) {
                    $entry = $season->persist(new CompetitionTeam(Uuid::uuid7(), $round));
                    $season->entries[$team][$number] = $entry->id->toString();

                    foreach ($people as $participant) {
                        $season->persist(new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round, $entry));
                    }
                }
            }
        }

        $entityManager->flush();
        $entityManager->clear();

        return $season;
    }

    /**
     * One more night ("pick 1") at an evening's event - a make-up of these weeks, or a regular night for those marked so.
     * It and its entries are kept under its number, next to the weeks' ones (record() takes it too).
     *
     * @param list<array{week: int, division?: string, regular?: bool}> $for
     * @param list<string> $teams of any evening
     * @param list<string> $puzzles
     */
    public function addNight(string $evening, int $number, array $for, array $teams, array $puzzles): string
    {
        $event = $this->entityManager->find(Competition::class, $this->events[$evening]) ?? throw new \LogicException('No event.');
        $league = $this->entityManager->find(League::class, $this->leagueId) ?? throw new \LogicException('No league.');
        $round = $this->persist(new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $event,
            name: 'Night ' . $number,
            minutesLimit: 90,
            startsAt: new DateTimeImmutable('2026-12-01 00:00:00'),
            category: RoundCategory::Duo,
            slug: 'night-' . $number,
            timezone: 'America/Chicago',
        ));
        $round->puzzleFormat = RoundPuzzleFormat::Pick;
        $round->puzzlesToSolve = 1;
        $this->rounds[$evening][$number] = $round->id->toString();

        foreach ($for as $mapping) {
            $this->persist(new LeagueWeekRound(
                Uuid::uuid7(),
                $this->entityManager->find(LeagueWeek::class, $this->weeks[$mapping['week']]) ?? throw new \LogicException('No week.'),
                $round,
                isset($mapping['division']) ? $this->entityManager->find(LeagueDivision::class, $this->divisions[$mapping['division']]) : null,
                makeUp: ($mapping['regular'] ?? false) === false,
            ));
        }

        foreach ($puzzles as $position => $puzzleId) {
            $row = $this->persist(new CompetitionRoundPuzzle(Uuid::uuid7(), $round, $this->entityManager->find(Puzzle::class, $puzzleId) ?? throw new \LogicException('No puzzle.')));
            $row->placeAt($position + 1, null);
        }

        foreach ($teams as $team) {
            $entry = $this->persist(new CompetitionTeam(Uuid::uuid7(), $round));
            $this->entries[$team][$number] = $entry->id->toString();
            $entrant = $this->entityManager->find(LeagueEntrant::class, $this->teams[$team]) ?? throw new \LogicException('No team.');

            foreach ([$team . ' One', $team . ' Two'] as $person) {
                $participant = $this->entityManager->getRepository(CompetitionParticipant::class)->findOneBy(['competition' => $event, 'name' => $person]);

                if ($participant === null) {
                    $participant = $this->persist(new CompetitionParticipant(id: Uuid::uuid7(), name: $person, country: 'us', competition: $event, source: ParticipantSource::Imported));
                    $this->persist(new LeagueEntrantLink(Uuid::uuid7(), $league, $entrant, $participant, LeagueLinkKind::Linked, LeagueLinkVia::Organiser, $event->createdAt ?? $round->startsAt));
                }

                $this->persist(new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round, $entry));
            }
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        return $round->id->toString();
    }

    /**
     * A result as the desk records it - with the puzzle the team really had, or without one.
     */
    public function record(string $team, int $week, null|string $puzzleId, RoundEntryResult $result): void
    {
        $entry = $this->entityManager->find(CompetitionTeam::class, $this->entries[$team][$week]) ?? throw new \LogicException('No entry.');
        $entry->recordResult($result, null, $entry->round->startsAt->modify('+2 hours'));

        if ($puzzleId !== null) {
            $row = $this->entityManager->getRepository(CompetitionRoundPuzzle::class)->findOneBy(['round' => $entry->round, 'puzzle' => $puzzleId]) ?? throw new \LogicException('Not on the night.');
            $entry->recordPuzzles(RoundEntryPuzzles::of([new RoundEntryPuzzle($row->id->toString(), true, $result->seconds)]));
        }

        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @template T of object
     * @param T $entity
     * @return T
     */
    private function persist(object $entity): object
    {
        $this->entityManager->persist($entity);

        return $entity;
    }
}
