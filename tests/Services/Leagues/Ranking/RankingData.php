<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEventCounts;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Made-up events with published individual results for the ranking tests: the Riverbend organization's, unless said
 * otherwise. Rows are written as SQL - what the ranking reads is what the results desk leaves behind.
 */
final readonly class RankingData
{
    public function __construct(
        public Connection $database,
        public MessageBusInterface $bus,
        public LeagueRankingRepository $repository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return string the address of its public page
     */
    public function published(string $rankingId): string
    {
        $this->bus->dispatch(new PublishLeague($rankingId));
        $slug = $this->database->fetchOne('SELECT slug FROM league WHERE id = :id', ['id' => $rankingId]);
        assert(is_string($slug));

        return '/en/leagues/' . $slug;
    }

    /**
     * @param list<RankingImportedLine> $lines
     */
    public function import(string $rankingId, array $lines, bool $namesMayBeShown = true): void
    {
        $this->bus->dispatch(new ImportRankingPoints($rankingId, Uuid::uuid7()->toString(), false, 'points.csv', $lines, $namesMayBeShown, PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    public function ranking(null|RankingRules $rules = null, string $name = 'Riverbend Ranking', null|string $organizationId = OrganizationFixture::ORGANIZATION_RIVERBEND, null|string $seriesId = null): string
    {
        $id = Uuid::uuid7();
        $this->bus->dispatch(new CreateLeague($id, $name, RoundCategory::Solo, $seriesId, $organizationId, PlayerFixture::PLAYER_WITH_FAVORITES, rankingRules: $rules ?? self::rules()));

        return $id->toString();
    }

    public static function rules(int $months = 24, null|int $best = null, int $needed = 0, string $scoring = 'points_field_size', RankingEventCounts $eventCounts = RankingEventCounts::Once): RankingRules
    {
        return new RankingRules(
            eventCounts: $eventCounts,
            scoring: new LeagueRuleChoice($scoring),
            period: new LeagueRuleChoice('last_months', ['months' => $months]),
            count: new LeagueRuleChoice('best_n', ['n' => $best, 'minWeeks' => $needed, 'dropTiming' => 'every_week']),
        );
    }

    /**
     * An event with one published individual round.
     *
     * @param array<string, int|array<string, mixed>> $results name => seconds, or columns of the participant + `seconds` / `pieces` / `didNotStart`
     *
     * @return array{event: string, round: string, entries: array<string, string>, participants: array<string, string>}
     */
    public function event(string $name, string $startsAt, array $results, null|string $organizationId = OrganizationFixture::ORGANIZATION_RIVERBEND, null|string $seriesId = null): array
    {
        $eventId = Uuid::uuid7()->toString();
        $day = substr($startsAt, 0, 10);
        $this->database->executeStatement(
            "INSERT INTO competition (id, name, slug, organization_id, series_id, approved_at, created_at, date_from, date_to, location_country_code) VALUES (:id, :name, :slug, :organization, :series, :at, :at, :day, :day, 'cz')",
            ['id' => $eventId, 'name' => $name, 'slug' => 'ranking-' . $eventId, 'organization' => $organizationId, 'series' => $seriesId, 'at' => $startsAt, 'day' => $day],
        );
        $round = $this->round($eventId, 'Final', $startsAt);
        [$entries, $participants] = $this->results($eventId, $round, $results);

        return ['event' => $eventId, 'round' => $round, 'entries' => $entries, 'participants' => $participants];
    }

    public function round(string $eventId, string $name, string $startsAt, bool $published = true, string $category = 'solo'): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO competition_round (id, competition_id, name, slug, starts_at, minutes_limit, category, results_published_at) VALUES (:id, :event, :name, :slug, :startsAt, 60, :category, :published)',
            ['id' => $id, 'event' => $eventId, 'name' => $name, 'slug' => 'round-' . $id, 'startsAt' => $startsAt, 'category' => $category, 'published' => $published ? $startsAt : null],
        );

        return $id;
    }

    /**
     * The round's puzzles on record (what counts as one competition, GetRankingRounds::sqlCountKey())
     */
    public function puzzles(string $roundId, string ...$puzzleIds): void
    {
        foreach ($puzzleIds as $puzzleId) {
            $this->database->executeStatement('INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (:id, :round, :puzzle)', ['id' => Uuid::uuid7()->toString(), 'round' => $roundId, 'puzzle' => $puzzleId]);
        }
    }

    /**
     * @param array<string, int|array<string, mixed>> $results a name written twice in one round carries a `#2` behind it
     *
     * @return array{array<string, string>, array<string, string>} entries and participants by name
     */
    public function results(string $eventId, string $roundId, array $results): array
    {
        $entries = [];
        $participants = [];

        foreach ($results as $name => $result) {
            $result = is_int($result) ? ['seconds' => $result] : $result;
            $participants[$name] = is_string($result['participant'] ?? null) ? $result['participant'] : Uuid::uuid7()->toString();

            if (!isset($result['participant'])) {
                $this->database->executeStatement(
                    "INSERT INTO competition_participant (id, name, source, competition_id, country, email, external_id, player_id) VALUES (:id, :name, 'imported', :event, :country, :email, :ticket, :player)",
                    ['id' => $participants[$name], 'name' => explode('#', $name)[0], 'event' => $eventId, 'country' => $result['country'] ?? null, 'email' => $result['email'] ?? null, 'ticket' => $result['ticket'] ?? null, 'player' => $result['player'] ?? null],
                );
            }

            $entries[$name] = Uuid::uuid7()->toString();
            $this->database->executeStatement(
                'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_pieces_placed, result_did_not_start, result_entered_at) VALUES (:id, :participant, :round, :seconds, :pieces, :didNotStart, (SELECT starts_at FROM competition_round WHERE id = :round))',
                ['id' => $entries[$name], 'participant' => $participants[$name], 'round' => $roundId, 'seconds' => $result['seconds'] ?? null, 'pieces' => $result['pieces'] ?? null, 'didNotStart' => ($result['didNotStart'] ?? false) === true ? 'true' : 'false'],
            );
        }

        return [$entries, $participants];
    }

    /**
     * @return list<string> "<event or round day> <line's name> -> <person's name, or the reason it waits>: <points>", by day, name and points
     */
    public function lines(string $rankingId): array
    {
        $lines = array_map(static fn (LeagueRankingPoint $line): array => [$line->day->format('Y-m-d'), $line->name, $line->points / 100, $line->person?->id->toString(), $line->waitsBecause?->value], $this->repository->points($this->league($rankingId)));
        sort($lines);
        $people = [];

        return array_map(static function (array $line) use (&$people): string {
            if ($line[3] !== null) {
                $people[$line[3]] ??= 'P' . (count($people) + 1);
            }

            return sprintf('%s %s -> %s: %s', $line[0], $line[1], $line[3] !== null ? $people[$line[3]] : $line[4], $line[2]);
        }, $lines);
    }

    public function league(string $rankingId): League
    {
        $this->entityManager->clear();

        return $this->repository->ranking($rankingId);
    }

    public static function imported(string $name, string $event, string $day, int $points, null|string $country = null, null|string $code = null, int $events = 1, int $occurrence = 1): RankingImportedLine
    {
        return new RankingImportedLine($name, $event, (new DateTimeImmutable($day))->format('Y-m-d'), $points * 100, $events, country: $country, code: $code, occurrence: $occurrence);
    }
}
