<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\DataFixtures;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ObjectManager;
use Psr\Clock\ClockInterface;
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
use SpeedPuzzling\Web\Entity\LeagueEntrantTicket;
use SpeedPuzzling\Web\Entity\LeagueEntryLink;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\League\LeagueLinkKind;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use SpeedPuzzling\Web\Services\Leagues\Rules\Count\BestNCountPolicy;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryPuzzle;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * Leagues (docs/features/leagues/README.md) - made-up names only. See .claude/fixtures.md "Leagues".
 *
 * LEAGUE_PAIRS ("Brookfield Frost Pairs League", published, home = the Brookfield series, pairs, best 4 of 5 weeks):
 * divisions Competitive and Relaxed, sides North and South (Competitive only - J16), weeks 1-5 each holding both
 * venues' rounds of each division (+ the make-up round in week 3, Competitive). Puzzles: week 2 Competitive at both
 * venues = PUZZLE_6000; week 5 Competitive at both venues is a rotation week - a pick 1-of-3 round on PUZZLE_5000,
 * PUZZLE_6000 and PUZZLE_1000_05 (Sky Pieces and Quick Corners solve 5000, Corner Crew and Piece Keepers the 1000-piece one, Blue Border
 * 6000 - the puzzle Sky Pieces had in week 2); the other rounds have no puzzle. Teams:
 * - Competitive, North: Corner Crew (T-1001, venue A; misses week 3 and plays its make-up; week 5 at venue B, where its
 *   first member has no ticket but is the same MSP player - PLAYER_ADMIN), Blue Border (T-1003, venue B; week 3 a
 *   no-show; week 4 its first member played with Night Owls' second member - a conflict, left out), Piece Keepers
 *   (T-1006, venue B, every week). South: Sky Pieces (T-1002, venue A; week 2 with its linked substitute Sam), Quick
 *   Corners (T-1005, venue B, every week) - 3 vs 2.
 * - Relaxed, no sides: Tea & Tiles (T-2001, venue A; its first member is PLAYER_PRIVATE - private, and blocked by
 *   PLAYER_REGULAR; week 3 with Sam, who is linked to it as well - one person, a team in each division), Night Owls
 *   (T-2002, venue B; week 4 with Kim - an entry override marks that entry a substitute entry of the team), Lazy Edges
 *   (two tickets: T-2003 at venue B, T-2004 at venue A; week 5 at both venues - played twice).
 * - Paper Moons (T-1004, Competitive, North): removed (a tombstone with its ticket), no entries.
 * - A walk-in pair at venue A (week 1, Relaxed) belongs to no team: "Not in the league yet".
 * Tickets (LeagueEntrantTicket) match the first member's participant external id on every read; every second member
 * and Sam have an explicit link (via import / organiser).
 *
 * LEAGUE_RIVERBEND (unpublished, home = the Riverbend organization, solo, no weeks) and LEAGUE_QUIET_PINES (published,
 * home = the draft Quiet Pines series - not public, pairs, no weeks).
 *
 * The competition side: a series of its own (no organization - a league's rounds live under its home, and a new event
 * under an existing series or organization would change what other tests count) with two venues as past editions,
 * each holding a pairs round per division per week for the last five weeks (week 1 = 35 days ago, week 5 = 7 days
 * ago), plus one make-up round at venue A in week 3. Weeks 1-4 are published, week 5 is recorded only.
 */
final class LeagueFixture extends Fixture implements DependentFixtureInterface
{
    // Published, approved, created by PLAYER_WITH_STRIPE (the organiser of every league here)
    public const string SERIES_BROOKFIELD = '018d0060-0000-0000-0000-000000000003';
    public const string SERIES_BROOKFIELD_NAME = 'Brookfield Pub Puzzle Nights';
    public const string SERIES_BROOKFIELD_SLUG = 'brookfield-pub-puzzle-nights';
    public const string VENUE_A = '018d0060-0000-0000-0000-000000000001';
    public const string VENUE_A_NAME = 'Maplewood Taproom League Nights';
    public const string VENUE_B = '018d0060-0000-0000-0000-000000000002';
    public const string VENUE_B_NAME = 'Old Mill League Nights';

    public const string DIVISION_COMPETITIVE_NAME = 'Competitive';
    public const string DIVISION_RELAXED_NAME = 'Relaxed';

    // Rounds: ROUND_{venue}_{division}_{week} - round(venue, division, week) gives the id
    public const string ROUND_A_MAKE_UP_3 = '018d0060-0000-0000-0000-000000000199';

    // Entrants' tickets (external ids, on the first member's participant at their venue)
    public const string TICKET_CORNER_CREW = 'T-1001';
    public const string TICKET_SKY_PIECES = 'T-1002';
    public const string TICKET_BLUE_BORDER = 'T-1003';
    public const string TICKET_TEA_AND_TILES = 'T-2001';
    public const string TICKET_NIGHT_OWLS = 'T-2002';
    public const string TICKET_LAZY_EDGES = 'T-2003';
    public const string TICKET_LAZY_EDGES_A = 'T-2004';
    public const string TICKET_PAPER_MOONS = 'T-1004';
    public const string TICKET_QUICK_CORNERS = 'T-1005';
    public const string TICKET_PIECE_KEEPERS = 'T-1006';

    // Participants: PARTICIPANT_{venue}_{who}
    public const string PARTICIPANT_A_CORNER_1 = '018d0060-0000-0000-0000-000000000301';
    public const string PARTICIPANT_A_CORNER_2 = '018d0060-0000-0000-0000-000000000302';
    public const string PARTICIPANT_A_SKY_1 = '018d0060-0000-0000-0000-000000000303';
    public const string PARTICIPANT_A_SKY_2 = '018d0060-0000-0000-0000-000000000304';
    public const string PARTICIPANT_A_TEA_1 = '018d0060-0000-0000-0000-000000000305';
    public const string PARTICIPANT_A_TEA_2 = '018d0060-0000-0000-0000-000000000306';
    // Sky Pieces' substitute in week 2 - linked to the team with `substitute`
    public const string PARTICIPANT_A_SUB_SAM = '018d0060-0000-0000-0000-000000000307';
    // A walk-in pair in week 1 (Relaxed) - nobody links them: "Not in the league yet"
    public const string PARTICIPANT_A_WALK_IN_1 = '018d0060-0000-0000-0000-000000000308';
    public const string PARTICIPANT_A_WALK_IN_2 = '018d0060-0000-0000-0000-000000000309';
    // Lazy Edges also play at venue A in week 5 (played twice) - the ticket on the first member again
    public const string PARTICIPANT_A_LAZY_1 = '018d0060-0000-0000-0000-000000000310';
    public const string PARTICIPANT_A_LAZY_2 = '018d0060-0000-0000-0000-000000000311';

    public const string PARTICIPANT_B_BLUE_1 = '018d0060-0000-0000-0000-000000000321';
    public const string PARTICIPANT_B_BLUE_2 = '018d0060-0000-0000-0000-000000000322';
    public const string PARTICIPANT_B_OWLS_1 = '018d0060-0000-0000-0000-000000000323';
    public const string PARTICIPANT_B_OWLS_2 = '018d0060-0000-0000-0000-000000000324';
    public const string PARTICIPANT_B_LAZY_1 = '018d0060-0000-0000-0000-000000000325';
    public const string PARTICIPANT_B_LAZY_2 = '018d0060-0000-0000-0000-000000000326';
    // Corner Crew play week 5 at venue B: the first member is the same MSP player as at venue A (no ticket here)
    public const string PARTICIPANT_B_CORNER_1 = '018d0060-0000-0000-0000-000000000327';
    public const string PARTICIPANT_B_CORNER_2 = '018d0060-0000-0000-0000-000000000328';
    // Night Owls' substitute in week 4 - not linked; the entry has an override (ENTRY_LINK_OWLS_KIM)
    public const string PARTICIPANT_B_SUB_KIM = '018d0060-0000-0000-0000-000000000329';
    public const string PARTICIPANT_B_QUICK_1 = '018d0060-0000-0000-0000-000000000330';
    public const string PARTICIPANT_B_QUICK_2 = '018d0060-0000-0000-0000-000000000331';
    public const string PARTICIPANT_B_KEEPERS_1 = '018d0060-0000-0000-0000-000000000332';
    public const string PARTICIPANT_B_KEEPERS_2 = '018d0060-0000-0000-0000-000000000333';
    // The pair entries (CompetitionTeam) the tests reference
    public const string TEAM_B_OWLS_KIM_4 = '018d0060-0000-0000-0000-000000000341';
    public const string TEAM_A_SKY_5 = '018d0060-0000-0000-0000-000000000342';
    public const string TEAM_A_WALK_IN_1 = '018d0060-0000-0000-0000-000000000343';

    public const string LEAGUE_PAIRS = '018d0060-0000-0000-0000-000000000401';
    public const string LEAGUE_PAIRS_NAME = 'Brookfield Frost Pairs League';
    public const string LEAGUE_PAIRS_SLUG = 'brookfield-frost-pairs-league';
    public const string LEAGUE_DIVISION_COMPETITIVE = '018d0060-0000-0000-0000-000000000402';
    public const string LEAGUE_DIVISION_RELAXED = '018d0060-0000-0000-0000-000000000403';
    public const string LEAGUE_GROUP_NORTH = '018d0060-0000-0000-0000-000000000404';
    public const string LEAGUE_GROUP_NORTH_NAME = 'North';
    public const string LEAGUE_GROUP_SOUTH = '018d0060-0000-0000-0000-000000000405';
    public const string LEAGUE_GROUP_SOUTH_NAME = 'South';
    // Weeks: week(1..5) gives the id
    public const string ENTRANT_CORNER_CREW = '018d0060-0000-0000-0000-000000000421';
    public const string ENTRANT_SKY_PIECES = '018d0060-0000-0000-0000-000000000422';
    public const string ENTRANT_BLUE_BORDER = '018d0060-0000-0000-0000-000000000423';
    public const string ENTRANT_TEA_AND_TILES = '018d0060-0000-0000-0000-000000000424';
    public const string ENTRANT_NIGHT_OWLS = '018d0060-0000-0000-0000-000000000425';
    public const string ENTRANT_LAZY_EDGES = '018d0060-0000-0000-0000-000000000426';
    public const string ENTRANT_PAPER_MOONS = '018d0060-0000-0000-0000-000000000427';
    public const string ENTRANT_QUICK_CORNERS = '018d0060-0000-0000-0000-000000000428';
    public const string ENTRANT_PIECE_KEEPERS = '018d0060-0000-0000-0000-000000000429';
    // Sam Stand-in → Sky Pieces (Competitive), `substitute`; and → Tea & Tiles (Relaxed)
    public const string LINK_SUB_SAM = '018d0060-0000-0000-0000-000000000431';
    public const string LINK_SAM_TEA = '018d0060-0000-0000-0000-000000000432';
    // Night Owls' week 4 entry with Kim → Night Owls, `substitute`
    public const string ENTRY_LINK_OWLS_KIM = '018d0060-0000-0000-0000-000000000433';

    public const string LEAGUE_RIVERBEND = '018d0060-0000-0000-0000-000000000501';
    public const string LEAGUE_RIVERBEND_SLUG = 'riverbend-solo-league';
    public const string LEAGUE_QUIET_PINES = '018d0060-0000-0000-0000-000000000502';
    public const string LEAGUE_QUIET_PINES_SLUG = 'quiet-pines-pairs-league';

    public function __construct(
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param 'a'|'b' $venue
     * @param 'competitive'|'relaxed' $division
     */
    public static function round(string $venue, string $division, int $week): string
    {
        $number = ($venue === 'a' ? 100 : 150) + ($division === 'competitive' ? 0 : 10) + $week;

        return sprintf('018d0060-0000-0000-0000-%012d', $number);
    }

    public static function week(int $week): string
    {
        return sprintf('018d0060-0000-0000-0000-%012d', 410 + $week);
    }

    /**
     * The season mid-way for a test: the nights of these weeks (both venues, both divisions) move four weeks later -
     * past TestClock - and lose their recorded results, so they are still to come.
     */
    public static function reopenWeeks(Connection $database, int ...$weeks): void
    {
        $rounds = [];

        foreach ($weeks as $week) {
            foreach (['a', 'b'] as $venue) {
                foreach (['competitive', 'relaxed'] as $division) {
                    $rounds[] = self::round($venue, $division, $week);
                }
            }
        }

        $database->executeStatement("UPDATE competition_round SET starts_at = starts_at + INTERVAL '28 days' WHERE id IN (:rounds)", ['rounds' => $rounds], ['rounds' => ArrayParameterType::STRING]);
        $database->executeStatement('UPDATE competition_team SET result_entered_at = NULL WHERE round_id IN (:rounds)', ['rounds' => $rounds], ['rounds' => ArrayParameterType::STRING]);
        $database->executeStatement('UPDATE competition_participant_round SET result_entered_at = NULL WHERE round_id IN (:rounds)', ['rounds' => $rounds], ['rounds' => ArrayParameterType::STRING]);
    }

    /**
     * A person on a team's roster only (no result yet - the captain of a roster import): a participant of the event,
     * linked to the team (`linked`, by the organiser). For the tests of the public league's people (leagues UI2).
     */
    public static function addRosterPerson(Connection $database, string $participantId, string $competitionId, string $name, string $entrantId, null|string $playerId = null, bool $substitute = false, null|string $registrationStatus = null, null|string $email = null): void
    {
        $database->executeStatement(
            "INSERT INTO competition_participant (id, name, source, player_id, competition_id, registration_status, email) VALUES (:id, :name, 'imported', :player, :competition, :status, :email)",
            ['id' => $participantId, 'name' => $name, 'player' => $playerId, 'competition' => $competitionId, 'status' => $registrationStatus, 'email' => $email],
        );
        $database->executeStatement(
            "INSERT INTO league_entrant_link (id, kind, via, created_at, substitute, league_id, entrant_id, participant_id) VALUES (:id, 'linked', 'organiser', " . TestClock::SQL_NOW . ", :substitute, :league, :entrant, :participant)",
            ['id' => Uuid::uuid7()->toString(), 'substitute' => $substitute ? 'true' : 'false', 'league' => self::LEAGUE_PAIRS, 'entrant' => $entrantId, 'participant' => $participantId],
        );
    }

    /**
     * "Your puzzle" on the page of LEAGUE_PAIRS (docs/features/leagues/puzzle-plan.md "Who sees the plan"), as SQL to run:
     * the plan is open to the teams before the night, a team of the Relaxed division plays PUZZLE_1000_01 next week at the
     * venue ("Week 6", in no other week), and the player is one of its people.
     *
     * @return list<string>
     */
    public static function yourPuzzle(string $venueId, string $entrantId, string $playerId): array
    {
        [$league, $division, $puzzle] = [self::LEAGUE_PAIRS, self::LEAGUE_DIVISION_RELAXED, PuzzleFixture::PUZZLE_1000_01];
        $id = static fn (int $number): string => '018d0060-0000-0000-0000-0000000098' . $number;

        return [
            "UPDATE league SET plan_visibility = 'before_night' WHERE id = '{$league}'",
            "INSERT INTO league_week (id, league_id, position) VALUES ('{$id(10)}', '{$league}', 6)",
            "INSERT INTO competition_round (id, competition_id, name, starts_at) VALUES ('{$id(11)}', '{$venueId}', 'Week 6', " . TestClock::SQL_NOW . " + INTERVAL '7 days')",
            "INSERT INTO league_week_round (id, week_id, round_id, league_division_id, make_up) VALUES ('{$id(12)}', '{$id(10)}', '{$id(11)}', '{$division}', false)",
            "INSERT INTO league_planned_puzzle (id, league_id, entrant_id, round_id, puzzle_id, by_hand) VALUES ('{$id(13)}', '{$league}', '{$entrantId}', '{$id(11)}', '{$puzzle}', false)",
            "INSERT INTO competition_participant (id, name, source, player_id, connected_via, competition_id) VALUES ('{$id(14)}', 'Robin Vale', 'imported', '{$playerId}', 'organiser', '{$venueId}')",
            "INSERT INTO league_entrant_link (id, kind, via, created_at, substitute, league_id, entrant_id, participant_id) VALUES ('{$id(15)}', 'linked', 'organiser', " . TestClock::SQL_NOW . ", false, '{$league}', '{$entrantId}', '{$id(14)}')",
        ];
    }

    public function load(ObjectManager $manager): void
    {
        $now = $this->clock->now();
        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable($now->setTimezone($utc)->format('Y-m-d'), $utc);

        $organiser = $this->getReference(PlayerFixture::PLAYER_WITH_STRIPE, Player::class);
        $admin = $this->getReference(PlayerFixture::PLAYER_ADMIN, Player::class);
        $private = $this->getReference(PlayerFixture::PLAYER_PRIVATE, Player::class);

        $brookfield = new CompetitionSeries(
            id: Uuid::fromString(self::SERIES_BROOKFIELD),
            name: self::SERIES_BROOKFIELD_NAME,
            slug: self::SERIES_BROOKFIELD_SLUG,
            logo: null,
            description: null,
            link: null,
            isOnline: false,
            location: 'Brookfield',
            locationCountryCode: 'us',
            addedByPlayer: $organiser,
            approvedAt: $now->modify('-60 days'),
            approvedByPlayer: $admin,
            createdAt: $now->modify('-60 days'),
        );
        $manager->persist($brookfield);
        $this->addReference(self::SERIES_BROOKFIELD, $brookfield);

        $weekDay = static fn (int $week): DateTimeImmutable => $today->modify('-' . ((6 - $week) * 7) . ' days');

        $venueA = $this->venue($manager, self::VENUE_A, self::VENUE_A_NAME, 'maplewood-taproom-league-nights', $weekDay(1), $weekDay(5), $brookfield, $organiser);
        $venueB = $this->venue($manager, self::VENUE_B, self::VENUE_B_NAME, 'old-mill-league-nights', $weekDay(1)->modify('+1 day'), $weekDay(5)->modify('+1 day'), $brookfield, $organiser);

        /** @var array<string, CompetitionRound> $rounds */
        $rounds = [];

        foreach (['a' => $venueA, 'b' => $venueB] as $venue => $competition) {
            foreach (['competitive' => [self::DIVISION_COMPETITIVE_NAME, 90], 'relaxed' => [self::DIVISION_RELAXED_NAME, 120]] as $division => [$divisionName, $limit]) {
                for ($week = 1; $week <= 5; $week++) {
                    $startsAt = $venue === 'a' ? $weekDay($week)->modify('+19 hours') : $weekDay($week)->modify('+1 day +19 hours');

                    if ($division === 'relaxed') {
                        $startsAt = $startsAt->modify('+30 minutes');
                    }

                    $id = self::round($venue, $division, $week);
                    $rounds[$id] = $this->leagueRound($manager, $id, $competition, sprintf('Week %d · %s', $week, $divisionName), sprintf('week-%d-%s', $week, $division), $startsAt, $limit, published: $week <= 4);
                }
            }
        }

        // Week 2 Competitive: one puzzle at both venues; week 5 Competitive: a rotation week - pick 1 of 3
        $puzzle = fn (string $puzzleId): Puzzle => $this->getReference($puzzleId, Puzzle::class);
        $roundPuzzles = [];

        foreach (['a', 'b'] as $venue) {
            $this->roundPuzzle($manager, $rounds[self::round($venue, 'competitive', 2)], $puzzle(PuzzleFixture::PUZZLE_6000));
            $pick = $rounds[self::round($venue, 'competitive', 5)];

            foreach ([PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_1000_05] as $puzzleId) {
                $roundPuzzles[$venue][$puzzleId] = $this->roundPuzzle($manager, $pick, $puzzle($puzzleId));
            }

            $pick->puzzleFormat = RoundPuzzleFormat::Pick;
            $pick->puzzlesToSolve = 1;
        }

        $makeUp = $this->leagueRound($manager, self::ROUND_A_MAKE_UP_3, $venueA, 'Week 3 make-up · Competitive', 'week-3-make-up-competitive', $weekDay(3)->modify('+3 days +18 hours'), 90, published: true);

        // Venue A
        $cornerA1 = $this->participant($manager, self::PARTICIPANT_A_CORNER_1, 'Mia Hollow', 'us', $venueA, self::TICKET_CORNER_CREW, $admin);
        $cornerA2 = $this->participant($manager, self::PARTICIPANT_A_CORNER_2, 'Noah Hollow', 'us', $venueA);
        $skyA1 = $this->participant($manager, self::PARTICIPANT_A_SKY_1, 'Ava Linden', 'us', $venueA, self::TICKET_SKY_PIECES);
        $skyA2 = $this->participant($manager, self::PARTICIPANT_A_SKY_2, 'Liam Linden', 'us', $venueA);
        // The first member of Tea & Tiles is the private player (and the one PLAYER_REGULAR blocks)
        $teaA1 = $this->participant($manager, self::PARTICIPANT_A_TEA_1, 'Ivy Brook', 'us', $venueA, self::TICKET_TEA_AND_TILES, $private);
        $teaA2 = $this->participant($manager, self::PARTICIPANT_A_TEA_2, 'Owen Brook', 'us', $venueA);
        $subSam = $this->participant($manager, self::PARTICIPANT_A_SUB_SAM, 'Sam Stand-in', 'us', $venueA);
        $walkIn1 = $this->participant($manager, self::PARTICIPANT_A_WALK_IN_1, 'Ella Walker', 'us', $venueA);
        $walkIn2 = $this->participant($manager, self::PARTICIPANT_A_WALK_IN_2, 'Jack Walker', 'us', $venueA);
        $lazyA1 = $this->participant($manager, self::PARTICIPANT_A_LAZY_1, 'Ruby Lane', 'us', $venueA, self::TICKET_LAZY_EDGES_A);
        $lazyA2 = $this->participant($manager, self::PARTICIPANT_A_LAZY_2, 'Leo Lane', 'us', $venueA);

        // Venue B
        $blueB1 = $this->participant($manager, self::PARTICIPANT_B_BLUE_1, 'Zoe Marsh', 'us', $venueB, self::TICKET_BLUE_BORDER);
        $blueB2 = $this->participant($manager, self::PARTICIPANT_B_BLUE_2, 'Finn Marsh', 'us', $venueB);
        $owlsB1 = $this->participant($manager, self::PARTICIPANT_B_OWLS_1, 'Nora Vale', 'us', $venueB, self::TICKET_NIGHT_OWLS);
        $owlsB2 = $this->participant($manager, self::PARTICIPANT_B_OWLS_2, 'Eli Vale', 'us', $venueB);
        $lazyB1 = $this->participant($manager, self::PARTICIPANT_B_LAZY_1, 'Ruby Lane', 'us', $venueB, self::TICKET_LAZY_EDGES);
        $lazyB2 = $this->participant($manager, self::PARTICIPANT_B_LAZY_2, 'Leo Lane', 'us', $venueB);
        $cornerB1 = $this->participant($manager, self::PARTICIPANT_B_CORNER_1, 'Mia Hollow', 'us', $venueB, null, $admin);
        $cornerB2 = $this->participant($manager, self::PARTICIPANT_B_CORNER_2, 'Noah Hollow', 'us', $venueB);
        $subKim = $this->participant($manager, self::PARTICIPANT_B_SUB_KIM, 'Kim Spare', 'us', $venueB);
        $quickB1 = $this->participant($manager, self::PARTICIPANT_B_QUICK_1, 'Ada Swift', 'us', $venueB, self::TICKET_QUICK_CORNERS);
        $quickB2 = $this->participant($manager, self::PARTICIPANT_B_QUICK_2, 'Ben Swift', 'us', $venueB);
        $keepersB1 = $this->participant($manager, self::PARTICIPANT_B_KEEPERS_1, 'Cora Field', 'us', $venueB, self::TICKET_PIECE_KEEPERS);
        $keepersB2 = $this->participant($manager, self::PARTICIPANT_B_KEEPERS_2, 'Dan Field', 'us', $venueB);

        $team = function (string $roundId, array $members, RoundEntryResult $result, null|CompetitionRoundPuzzle $chosen = null, null|string $teamId = null) use ($manager, $rounds, $makeUp, $organiser): CompetitionTeam {
            /** @var list<CompetitionParticipant> $members */
            $round = $rounds[$roundId] ?? $makeUp;

            return $this->pair($manager, $round, $members, $result, $organiser, $round->startsAt->modify('+2 hours'), $chosen, $teamId);
        };

        // Competitive at venue A: Corner Crew (misses week 3, plays the make-up; week 5 at venue B) and Sky Pieces
        // (week 2 with their substitute)
        foreach ([1 => 3500, 2 => 3420, 4 => 3380] as $week => $seconds) {
            $team(self::round('a', 'competitive', $week), [$cornerA1, $cornerA2], RoundEntryResult::finished($seconds));
        }
        $team(self::ROUND_A_MAKE_UP_3, [$cornerA1, $cornerA2], RoundEntryResult::finished(3450));
        $team(self::round('b', 'competitive', 5), [$cornerB1, $cornerB2], RoundEntryResult::finished(3300), $roundPuzzles['b'][PuzzleFixture::PUZZLE_1000_05]);

        foreach ([1 => 3600, 3 => 3550, 4 => 3700] as $week => $seconds) {
            $team(self::round('a', 'competitive', $week), [$skyA1, $skyA2], RoundEntryResult::finished($seconds));
        }
        $team(self::round('a', 'competitive', 5), [$skyA1, $skyA2], RoundEntryResult::finished(3480), $roundPuzzles['a'][PuzzleFixture::PUZZLE_5000], self::TEAM_A_SKY_5);
        $team(self::round('a', 'competitive', 2), [$skyA1, $subSam], RoundEntryResult::finished(3900));

        // Competitive at venue B: Blue Border - week 3 a no-show, week 4 its first member played with Night Owls' second
        // member (a conflict, left out)
        foreach ([1 => 3650, 2 => 3610] as $week => $seconds) {
            $team(self::round('b', 'competitive', $week), [$blueB1, $blueB2], RoundEntryResult::finished($seconds));
        }
        $team(self::round('b', 'competitive', 5), [$blueB1, $blueB2], RoundEntryResult::finished(3590), $roundPuzzles['b'][PuzzleFixture::PUZZLE_6000]);

        // Competitive at venue B: Quick Corners (South) and Piece Keepers (North) every week
        foreach ([1 => 3400, 2 => 3450, 3 => 3380, 4 => 3420, 5 => 3360] as $week => $seconds) {
            $team(self::round('b', 'competitive', $week), [$quickB1, $quickB2], RoundEntryResult::finished($seconds), $week === 5 ? $roundPuzzles['b'][PuzzleFixture::PUZZLE_5000] : null);
        }

        foreach ([1 => 3750, 2 => 3700, 3 => 3720, 4 => 3680, 5 => 3640] as $week => $seconds) {
            $team(self::round('b', 'competitive', $week), [$keepersB1, $keepersB2], RoundEntryResult::finished($seconds), $week === 5 ? $roundPuzzles['b'][PuzzleFixture::PUZZLE_1000_05] : null);
        }
        $team(self::round('b', 'competitive', 3), [$blueB1, $blueB2], RoundEntryResult::didNotStart());
        $team(self::round('b', 'competitive', 4), [$blueB1, $owlsB2], RoundEntryResult::finished(3520));

        // Relaxed at venue A: Tea & Tiles every week; the walk-in pair in week 1; Lazy Edges in week 5 (played twice)
        foreach ([1 => 5200, 2 => 5100, 4 => 4950, 5 => 4900] as $week => $seconds) {
            $team(self::round('a', 'relaxed', $week), [$teaA1, $teaA2], RoundEntryResult::finished($seconds));
        }
        $team(self::round('a', 'relaxed', 3), [$teaA1, $subSam], RoundEntryResult::finished(5000));
        $team(self::round('a', 'relaxed', 1), [$walkIn1, $walkIn2], RoundEntryResult::finished(5400), teamId: self::TEAM_A_WALK_IN_1);
        $team(self::round('a', 'relaxed', 5), [$lazyA1, $lazyA2], RoundEntryResult::finished(5050));

        // Relaxed at venue B: Night Owls (week 4 with an unlinked substitute), Lazy Edges
        foreach ([1 => 5300, 2 => 5250, 3 => 5150, 5 => 5000] as $week => $seconds) {
            $team(self::round('b', 'relaxed', $week), [$owlsB1, $owlsB2], RoundEntryResult::finished($seconds));
        }
        $owlsWithKim = $team(self::round('b', 'relaxed', 4), [$owlsB1, $subKim], RoundEntryResult::finished(5350), teamId: self::TEAM_B_OWLS_KIM_4);

        foreach ([1 => 5500, 2 => 5450, 3 => 5600, 4 => 5380, 5 => 5150] as $week => $seconds) {
            $team(self::round('b', 'relaxed', $week), [$lazyB1, $lazyB2], RoundEntryResult::finished($seconds));
        }

        $this->leagues($manager, $brookfield, $rounds, $makeUp, $organiser, $weekDay, [
            'corner2' => [$cornerA2, $cornerB2],
            'sky2' => [$skyA2],
            'tea2' => [$teaA2],
            'lazy2' => [$lazyA2, $lazyB2],
            'blue2' => [$blueB2],
            'owls2' => [$owlsB2],
            'quick2' => [$quickB2],
            'keepers2' => [$keepersB2],
            'subSam' => [$subSam],
        ], $owlsWithKim);

        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [
            PlayerFixture::class,
            OrganizationFixture::class,
            UserBlockFixture::class,
            PuzzleFixture::class,
        ];
    }

    /**
     * @param array<string, CompetitionRound> $rounds
     * @param Closure(int): DateTimeImmutable $weekDay
     * @param array<string, list<CompetitionParticipant>> $linked
     */
    private function leagues(ObjectManager $manager, CompetitionSeries $brookfield, array $rounds, CompetitionRound $makeUp, Player $organiser, Closure $weekDay, array $linked, CompetitionTeam $owlsWithKim): void
    {
        $now = $this->clock->now();

        $pairs = new League(
            id: Uuid::fromString(self::LEAGUE_PAIRS),
            name: self::LEAGUE_PAIRS_NAME,
            slug: self::LEAGUE_PAIRS_SLUG,
            series: $brookfield,
            organization: null,
            category: RoundCategory::Duo,
            rules: new LeagueRules(count: new LeagueRuleChoice(BestNCountPolicy::KEY, ['n' => 4])),
            createdAt: $weekDay(1)->modify('-14 days'),
            createdByPlayer: $organiser,
            description: 'Pairs every week at two venues - the best four of five weeks count.',
            publishedAt: $weekDay(1)->modify('-7 days'),
        );
        $manager->persist($pairs);
        $this->addReference(self::LEAGUE_PAIRS, $pairs);

        $competitive = new LeagueDivision(Uuid::fromString(self::LEAGUE_DIVISION_COMPETITIVE), $pairs, self::DIVISION_COMPETITIVE_NAME, 1);
        $relaxed = new LeagueDivision(Uuid::fromString(self::LEAGUE_DIVISION_RELAXED), $pairs, self::DIVISION_RELAXED_NAME, 2);
        $north = new LeagueGroup(Uuid::fromString(self::LEAGUE_GROUP_NORTH), $pairs, self::LEAGUE_GROUP_NORTH_NAME, 1);
        $south = new LeagueGroup(Uuid::fromString(self::LEAGUE_GROUP_SOUTH), $pairs, self::LEAGUE_GROUP_SOUTH_NAME, 2);

        foreach ([$competitive, $relaxed, $north, $south] as $item) {
            $manager->persist($item);
        }

        for ($number = 1; $number <= 5; $number++) {
            $week = new LeagueWeek(Uuid::fromString(self::week($number)), $pairs, $number, null, $weekDay($number));
            $manager->persist($week);
            $this->addReference(self::week($number), $week);

            foreach (['a', 'b'] as $venue) {
                $manager->persist(new LeagueWeekRound(Uuid::uuid7(), $week, $rounds[self::round($venue, 'competitive', $number)], $competitive));
                $manager->persist(new LeagueWeekRound(Uuid::uuid7(), $week, $rounds[self::round($venue, 'relaxed', $number)], $relaxed));
            }

            if ($number === 3) {
                $manager->persist(new LeagueWeekRound(Uuid::uuid7(), $week, $makeUp, $competitive, makeUp: true));
            }
        }

        $entrants = [];

        foreach (
            [
            'corner2' => [self::ENTRANT_CORNER_CREW, 'Corner Crew', [self::TICKET_CORNER_CREW], $competitive, $north],
            'sky2' => [self::ENTRANT_SKY_PIECES, 'Sky Pieces', [self::TICKET_SKY_PIECES], $competitive, $south],
            'blue2' => [self::ENTRANT_BLUE_BORDER, 'Blue Border', [self::TICKET_BLUE_BORDER], $competitive, $north],
            'quick2' => [self::ENTRANT_QUICK_CORNERS, 'Quick Corners', [self::TICKET_QUICK_CORNERS], $competitive, $south],
            'keepers2' => [self::ENTRANT_PIECE_KEEPERS, 'Piece Keepers', [self::TICKET_PIECE_KEEPERS], $competitive, $north],
            'paper' => [self::ENTRANT_PAPER_MOONS, 'Paper Moons', [self::TICKET_PAPER_MOONS], $competitive, $north],
            'tea2' => [self::ENTRANT_TEA_AND_TILES, 'Tea & Tiles', [self::TICKET_TEA_AND_TILES], $relaxed, null],
            'owls2' => [self::ENTRANT_NIGHT_OWLS, 'Night Owls', [self::TICKET_NIGHT_OWLS], $relaxed, null],
            'lazy2' => [self::ENTRANT_LAZY_EDGES, 'Lazy Edges', [self::TICKET_LAZY_EDGES, self::TICKET_LAZY_EDGES_A], $relaxed, null],
            ] as $key => [$id, $name, $tickets, $division, $group]
        ) {
            $entrant = new LeagueEntrant(Uuid::fromString($id), $pairs, $name, LeagueEntrantSource::Import, $pairs->createdAt, $division, $group);
            $manager->persist($entrant);
            $this->addReference($id, $entrant);
            $entrants[$key] = $entrant;

            foreach ($tickets as $ticket) {
                $manager->persist(new LeagueEntrantTicket(Uuid::uuid7(), $pairs, $entrant, LeagueEntrant::externalIdKey($ticket), $pairs->createdAt));
            }
        }

        /** @var array{corner2: LeagueEntrant, sky2: LeagueEntrant, blue2: LeagueEntrant, quick2: LeagueEntrant, keepers2: LeagueEntrant, paper: LeagueEntrant, tea2: LeagueEntrant, owls2: LeagueEntrant, lazy2: LeagueEntrant} $entrants */

        // Paper Moons was removed by the organiser - kept with its ticket (a re-import does not bring it back)
        $entrants['paper']->remove($weekDay(2));

        // The second members, linked by the roster import
        foreach ($entrants as $key => $entrant) {
            foreach ($linked[$key] ?? [] as $participant) {
                $manager->persist(new LeagueEntrantLink(Uuid::uuid7(), $pairs, $entrant, $participant, LeagueLinkKind::Linked, LeagueLinkVia::Import, $pairs->createdAt));
            }
        }

        $manager->persist(new LeagueEntrantLink(Uuid::fromString(self::LINK_SUB_SAM), $pairs, $entrants['sky2'], $linked['subSam'][0], LeagueLinkKind::Linked, LeagueLinkVia::Organiser, $weekDay(2)->modify('+1 day'), substitute: true, createdByPlayer: $organiser));
        // Sam also plays for Tea & Tiles in Relaxed - one linked team per division
        $manager->persist(new LeagueEntrantLink(Uuid::fromString(self::LINK_SAM_TEA), $pairs, $entrants['tea2'], $linked['subSam'][0], LeagueLinkKind::Linked, LeagueLinkVia::Organiser, $weekDay(3)->modify('+1 day'), createdByPlayer: $organiser));
        // Night Owls' week 4 entry with Kim: an override marks it a substitute entry of the team
        $manager->persist(new LeagueEntryLink(Uuid::fromString(self::ENTRY_LINK_OWLS_KIM), $pairs, null, $owlsWithKim, $entrants['owls2'], $weekDay(4)->modify('+2 days'), substitute: true, createdByPlayer: $organiser));

        $riverbend = new League(
            id: Uuid::fromString(self::LEAGUE_RIVERBEND),
            name: 'Riverbend Solo League',
            slug: self::LEAGUE_RIVERBEND_SLUG,
            series: null,
            organization: $this->getReference(OrganizationFixture::ORGANIZATION_RIVERBEND, Organization::class),
            category: RoundCategory::Solo,
            rules: new LeagueRules(),
            createdAt: $now->modify('-3 days'),
            createdByPlayer: $organiser,
        );
        $manager->persist($riverbend);
        $this->addReference(self::LEAGUE_RIVERBEND, $riverbend);

        $quietPines = new League(
            id: Uuid::fromString(self::LEAGUE_QUIET_PINES),
            name: 'Quiet Pines Pairs League',
            slug: self::LEAGUE_QUIET_PINES_SLUG,
            series: $this->getReference(OrganizationFixture::SERIES_QUIET_PINES_DRAFT, CompetitionSeries::class),
            organization: null,
            category: RoundCategory::Duo,
            rules: new LeagueRules(),
            createdAt: $now->modify('-3 days'),
            createdByPlayer: $organiser,
            publishedAt: $now->modify('-2 days'),
        );
        $manager->persist($quietPines);
        $this->addReference(self::LEAGUE_QUIET_PINES, $quietPines);
    }

    private function venue(ObjectManager $manager, string $id, string $name, string $slug, DateTimeImmutable $from, DateTimeImmutable $to, CompetitionSeries $series, Player $organiser): Competition
    {
        $competition = new Competition(
            id: Uuid::fromString($id),
            name: $name,
            slug: $slug,
            shortcut: null,
            logo: null,
            description: null,
            link: null,
            registrationLink: null,
            resultsLink: null,
            location: 'Brookfield',
            locationCountryCode: 'us',
            dateFrom: $from,
            dateTo: $to,
            tag: null,
            isOnline: false,
            series: $series,
            addedByPlayer: $organiser,
            approvedAt: $from->modify('-30 days'),
            createdAt: $from->modify('-30 days'),
        );
        $manager->persist($competition);
        $this->addReference($id, $competition);

        return $competition;
    }

    private function leagueRound(ObjectManager $manager, string $id, Competition $competition, string $name, string $slug, DateTimeImmutable $startsAt, int $minutesLimit, bool $published): CompetitionRound
    {
        $round = new CompetitionRound(
            id: Uuid::fromString($id),
            competition: $competition,
            name: $name,
            minutesLimit: $minutesLimit,
            startsAt: $startsAt,
            category: RoundCategory::Duo,
            slug: $slug,
            timezone: 'America/Chicago',
            resultsPublishedAt: $published ? $startsAt->modify('+3 hours') : null,
            resultsFirstPublishedAt: $published ? $startsAt->modify('+3 hours') : null,
        );
        $manager->persist($round);
        $this->addReference($id, $round);

        return $round;
    }

    private function participant(ObjectManager $manager, string $id, string $name, string $country, Competition $competition, null|string $externalId = null, null|Player $player = null): CompetitionParticipant
    {
        $participant = new CompetitionParticipant(
            id: Uuid::fromString($id),
            name: $name,
            country: $country,
            competition: $competition,
            source: ParticipantSource::Imported,
        );
        $participant->updateExternalId($externalId);

        if ($player !== null) {
            $participant->connect($player, $this->clock->now()->modify('-40 days'));
        }

        $manager->persist($participant);
        $this->addReference($id, $participant);

        return $participant;
    }

    /**
     * @param list<CompetitionParticipant> $members
     */
    private function pair(ObjectManager $manager, CompetitionRound $round, array $members, RoundEntryResult $result, Player $enteredBy, DateTimeImmutable $enteredAt, null|CompetitionRoundPuzzle $chosen, null|string $teamId): CompetitionTeam
    {
        $team = new CompetitionTeam($teamId !== null ? Uuid::fromString($teamId) : Uuid::uuid7(), $round);
        $team->recordResult($result, $enteredBy, $enteredAt);

        // A pick round's entry names the puzzle it chose (K = 1, finished)
        if ($chosen !== null) {
            $team->recordPuzzles(RoundEntryPuzzles::of([new RoundEntryPuzzle($chosen->id->toString(), true, $result->seconds)]));
        }

        $manager->persist($team);

        foreach ($members as $member) {
            $manager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $member, $round, $team));
        }

        return $team;
    }

    private function roundPuzzle(ObjectManager $manager, CompetitionRound $round, Puzzle $puzzle): CompetitionRoundPuzzle
    {
        $roundPuzzle = new CompetitionRoundPuzzle(Uuid::uuid7(), $round, $puzzle);
        $manager->persist($roundPuzzle);

        return $roundPuzzle;
    }
}
