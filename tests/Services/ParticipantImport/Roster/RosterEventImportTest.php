<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ParticipantImport\Roster;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Results\ParticipantImportPlan;
use SpeedPuzzling\Web\Results\ParticipantImportRow;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportApplier;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPlanner;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantImportOperations;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\ParticipantImportField;
use SpeedPuzzling\Web\Value\ParticipantImportMode;
use SpeedPuzzling\Web\Value\ParticipantImportRowAction;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\Roster\RosterTeam;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A ticketing roster imported into a plain event (participant-import-preview.md "As built: ticketing roster"): the
 * synthetic table maps as team tickets with the captain carrying the ticket and the e-mail, a ticket type may mean
 * several rounds, and a late partner joins the captain's pair on a re-import (Q23). Made-up people only.
 */
final class RosterEventImportTest extends KernelTestCase
{
    private const string EVENT = CompetitionSeriesFixture::EDITION_OFFLINE_1;

    private ParticipantImportPlanner $planner;
    private Connection $database;
    private EntityManagerInterface $entityManager;
    private string $monday;
    private string $tuesday;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->planner = self::getContainer()->get(ParticipantImportPlanner::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->monday = $this->addRound('Monday week 1', '+40 days');
        $this->tuesday = $this->addRound('Monday week 2', '+47 days');
    }

    public function testTheCaptainCarriesTheTicketAndATicketMeansEveryNight(): void
    {
        $table = self::table([
            new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', title: 'Monday Night', email: 'avery@example.com'),
            new RosterTeam(3, '1002', '1002', 'Blake Sample', 'Edge Lords', partner: 'Casey Demo', title: 'Monday Night'),
        ]);
        $sheet = $table->toSheet();
        $rounds = $this->planner->rounds(self::EVENT);

        $detected = ColumnMapping::detect($sheet->headers, $rounds, captainCarriesTicket: true);
        self::assertEquals([
            0 => ParticipantImportField::MemberName,
            1 => ParticipantImportField::MemberName,
            2 => ParticipantImportField::Team,
            3 => ParticipantImportField::TicketType,
            4 => ParticipantImportField::ExternalId,
            5 => ParticipantImportField::Email,
        ], $detected->fields);
        self::assertSame([], $detected->errors());

        // Without the roster flag the same table keeps the per-person columns out, as any team-ticket file
        self::assertNotContains(ParticipantImportField::ExternalId, ColumnMapping::detect($sheet->headers, $rounds)->fields);

        $mapping = $this->mapping($sheet, $this->monday . ',' . $this->tuesday);
        $plan = $this->planner->plan(self::EVENT, $mapping->toRows($sheet), ParticipantImportMode::Update);

        self::assertSame([], $plan->errors);
        self::assertSame(['Avery Example', 'Blake Sample', 'Casey Demo'], array_map(static fn (ParticipantImportRow $row): string => $row->name, $plan->rows));
        self::assertSame(['Monday week 1', 'Monday week 2'], $plan->rows[0]->roundsAdded);
        self::assertSame(['Monday week 1', 'Monday week 2'], $plan->rows[2]->roundsAdded);

        $this->apply($plan);

        self::assertSame(['1001', 'avery@example.com'], $this->ticketAndEmail('Avery Example'));
        self::assertSame(['1002', null], $this->ticketAndEmail('Blake Sample'));
        // The partner never gets the captain's ticket or address
        self::assertSame([null, null], $this->ticketAndEmail('Casey Demo'));
        self::assertSame(['Blake Sample', 'Casey Demo'], $this->members($this->tuesday, 'Edge Lords'));

        // The same roster again changes nothing
        $again = $this->planner->plan(self::EVENT, $mapping->toRows($sheet), ParticipantImportMode::Update);
        self::assertTrue(self::operations($again)->isEmpty());
    }

    public function testALatePartnerJoinsTheCaptainsPairOnAReImport(): void
    {
        $captainOnly = self::table([new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', title: 'Monday Night')])->toSheet();
        $this->apply($this->planner->plan(self::EVENT, $this->mapping($captainOnly, $this->monday)->toRows($captainOnly), ParticipantImportMode::Update));
        self::assertSame(['Avery Example'], $this->members($this->monday, 'Corner Crew'));

        $withPartner = self::table([new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', partner: 'Blake Sample', title: 'Monday Night')])->toSheet();
        $plan = $this->planner->plan(self::EVENT, $this->mapping($withPartner, $this->monday)->toRows($withPartner), ParticipantImportMode::Update);

        self::assertSame([ParticipantImportRowAction::Unchanged, ParticipantImportRowAction::New], array_map(static fn (ParticipantImportRow $row): ParticipantImportRowAction => $row->action, $plan->rows));
        self::assertSame(['Monday week 1' => 'Corner Crew'], $plan->rows[1]->teams);

        $this->apply($plan);
        self::assertSame(['Avery Example', 'Blake Sample'], $this->members($this->monday, 'Corner Crew'));
    }

    public function testALatePartnerOfAPairRenamedOnTheSiteIsNotGuessed(): void
    {
        $captainOnly = self::table([new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', title: 'Monday Night')])->toSheet();
        $this->apply($this->planner->plan(self::EVENT, $this->mapping($captainOnly, $this->monday)->toRows($captainOnly), ParticipantImportMode::Update));
        $this->database->executeStatement("UPDATE competition_team SET name = 'Corner Crew Deluxe' WHERE round_id = ?", [$this->monday]);

        $withPartner = self::table([new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', partner: 'Blake Sample', title: 'Monday Night')])->toSheet();
        $plan = $this->planner->plan(self::EVENT, $this->mapping($withPartner, $this->monday)->toRows($withPartner), ParticipantImportMode::Update);

        // The captain stays where the organiser put them; the partner gets no pair of one person - added on the sheet
        self::assertSame('team_kept', self::messageKey($plan->rows[0]->messages));
        self::assertSame([], $plan->rows[1]->teams);
        self::assertSame([], $plan->rows[1]->roundsAdded);
        self::assertSame('add_partner_on_sheet', self::messageKey($plan->rows[1]->messages));
        self::assertSame(['%name%' => 'Blake Sample', '%team%' => 'Corner Crew Deluxe', '%round%' => 'Monday week 1'], $plan->rows[1]->messages[0]->getParameters());
        self::assertSame(0, $plan->count(ParticipantImportRowAction::New), 'Nobody is added');
    }

    /**
     * Q23, the common case: a whole pair the organiser renamed on the site (or a partner added there by hand) - a
     * re-import says only that both stay, nothing to add on the sheet.
     */
    public function testAPairRenamedOnTheSiteWithBothMembersStaysAsItIs(): void
    {
        $pair = self::table([new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', partner: 'Blake Sample', title: 'Monday Night')])->toSheet();
        $this->apply($this->planner->plan(self::EVENT, $this->mapping($pair, $this->monday)->toRows($pair), ParticipantImportMode::Update));
        $this->database->executeStatement("UPDATE competition_team SET name = 'Corner Crew Deluxe' WHERE round_id = ?", [$this->monday]);

        $plan = $this->planner->plan(self::EVENT, $this->mapping($pair, $this->monday)->toRows($pair), ParticipantImportMode::Update);

        self::assertSame('team_kept', self::messageKey($plan->rows[0]->messages));
        self::assertSame('team_kept', self::messageKey($plan->rows[1]->messages));
        self::assertSame(0, $plan->count(ParticipantImportRowAction::New));
    }

    private function mapping(ParticipantSheet $sheet, string $rounds): ColumnMapping
    {
        $all = $this->planner->rounds(self::EVENT);
        $detected = ColumnMapping::detect($sheet->headers, $all, captainCarriesTicket: true);

        return ColumnMapping::fromQuery($detected->toQuery($sheet->headers), $sheet->headers, $all, false, [ColumnMapping::ticketKey('Monday Night') => $rounds], [], true);
    }

    /**
     * @param list<RosterTeam> $teams
     */
    private static function table(array $teams): RosterTable
    {
        return new RosterTable(teams: $teams, hasTitle: true, hasPartner: true);
    }

    /**
     * @return array{null|string, null|string}
     */
    private function ticketAndEmail(string $name): array
    {
        $row = $this->database->fetchAssociative('SELECT external_id, email FROM competition_participant WHERE competition_id = ? AND name = ?', [self::EVENT, $name]);
        self::assertIsArray($row);

        return [self::nullableString($row['external_id']), self::nullableString($row['email'])];
    }

    private static function nullableString(mixed $value): null|string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function members(string $roundId, string $teamName): array
    {
        /** @var list<string> $names */
        $names = $this->database->fetchFirstColumn(
            'SELECT cp.name FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             INNER JOIN competition_team ct ON ct.id = cpr.team_id
             WHERE ct.round_id = :round AND ct.name = :team ORDER BY cp.name',
            ['round' => $roundId, 'team' => $teamName],
        );

        return $names;
    }

    private function apply(ParticipantImportPlan $plan): void
    {
        self::getContainer()->get(ParticipantImportApplier::class)->apply(self::EVENT, $plan);
        $this->entityManager->flush();
    }

    private function addRound(string $name, string $when): string
    {
        $competition = $this->entityManager->find(Competition::class, self::EVENT);
        assert($competition instanceof Competition);

        $round = new CompetitionRound(Uuid::uuid7(), $competition, $name, 60, TestClock::now()->modify($when), category: RoundCategory::Duo);
        $this->entityManager->persist($round);
        $this->entityManager->flush();

        return $round->id->toString();
    }

    private static function operations(ParticipantImportPlan $plan): ParticipantImportOperations
    {
        assert($plan->operations instanceof ParticipantImportOperations);

        return $plan->operations;
    }

    /**
     * @param list<TranslatableMessage> $messages
     */
    private static function messageKey(array $messages): null|string
    {
        return isset($messages[0]) ? str_replace('competition.participants.import.', '', $messages[0]->getMessage()) : null;
    }
}
