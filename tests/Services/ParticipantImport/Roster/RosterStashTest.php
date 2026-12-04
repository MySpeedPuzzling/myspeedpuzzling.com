<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ParticipantImport\Roster;

use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantFileReader;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\ClockedInMemoryFilesystemAdapter;
use SpeedPuzzling\Web\Value\ParticipantFileOptions;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\Roster\RosterTeam;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A kept ticketing roster (docs/features/leagues/roster-import.md "Storage"): only the joined table, the join's result
 * and the organiser's choices; a league's uploads live in their own scope and are pruned with every other upload.
 */
final class RosterStashTest extends TestCase
{
    private const string LEAGUE = '018d0004-0000-0000-0000-0000000000cc';
    private const string EVENT = '018d0004-0000-0000-0000-0000000000aa';
    private const string PLAYER = '018d0000-0000-0000-0000-000000000001';

    private Filesystem $filesystem;
    private MockClock $clock;
    private ParticipantImportStash $stash;

    protected function setUp(): void
    {
        $this->clock = new MockClock(TestClock::now());
        $this->filesystem = new Filesystem(new ClockedInMemoryFilesystemAdapter($this->clock));
        $this->stash = new ParticipantImportStash($this->filesystem, $this->clock, new NullLogger(), new ParticipantFileReader());
    }

    public function testALeaguesRosterIsKeptInItsOwnScopeAndReadBack(): void
    {
        $scope = ParticipantImportStash::leagueScope(self::LEAGUE);
        $table = self::table();

        $stashed = $this->stash->keepRoster($table, $table->toCsv(), $scope, self::PLAYER);

        self::assertNotNull($stashed);
        self::assertTrue($stashed->roster);
        self::assertSame('tickets.csv + answers.csv', $stashed->fileName);

        $again = new ParticipantImportStash($this->filesystem, $this->clock, new NullLogger(), new ParticipantFileReader());
        self::assertEquals($table, $again->roster($stashed->token, $scope));
        self::assertSame(['Avery Example', 'Blake Sample', 'Corner Crew', 'Monday Night', '1001', 'avery@example.com'], $again->sheet($stashed->token, $scope, 0, new ParticipantFileOptions())->rows[2]);

        // A token only works in its scope - a league's upload is no event's and the other way round
        self::assertNull($again->describe($stashed->token, self::EVENT));
        self::assertNull($again->roster($stashed->token, ParticipantImportStash::leagueScope(self::EVENT)));

        $again->saveChoices($stashed->token, $scope, ['teams' => ['1001' => ['division' => 'x']]]);
        self::assertSame(['teams' => ['1001' => ['division' => 'x']]], $again->choices($stashed->token, $scope));

        foreach ($this->paths() as $path) {
            self::assertStringStartsWith('tmp-imports/league-' . self::LEAGUE . '/', $path);
        }
    }

    public function testAnUploadThatIsNoRosterHasNone(): void
    {
        self::assertNull($this->stash->roster(str_repeat('a', 32), self::EVENT));
        self::assertSame([], $this->stash->choices(str_repeat('a', 32), ParticipantImportStash::leagueScope(self::LEAGUE)));
    }

    public function testAKeptRosterIsPrunedAndDiscardedWhole(): void
    {
        $scope = ParticipantImportStash::leagueScope(self::LEAGUE);
        $table = self::table();
        $first = $this->stash->keepRoster($table, $table->toCsv(), $scope, self::PLAYER);
        self::assertNotNull($first);
        $this->stash->saveChoices($first->token, $scope, ['a' => 1]);

        $this->stash->discard($first->token, $scope);
        self::assertSame([], $this->paths());

        $second = $this->stash->keepRoster($table, $table->toCsv(), $scope, self::PLAYER);
        self::assertNotNull($second);
        $this->stash->saveChoices($second->token, $scope, ['a' => 1]);
        self::assertCount(4, $this->paths());

        $this->clock->modify('+2 days');
        self::assertSame(4, $this->stash->prune());
        self::assertSame([], $this->paths());
    }

    private static function table(): RosterTable
    {
        return new RosterTable(
            teams: [new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', partner: 'Blake Sample', title: 'Monday Night', email: 'avery@example.com')],
            files: [
                ['name' => 'tickets.csv', 'format' => 'tickets_export', 'role' => RosterFileRole::Tickets],
                ['name' => 'answers.csv', 'format' => 'team_questionnaire', 'role' => RosterFileRole::Questionnaire],
            ],
            notes: [new TranslatableMessage('league_roster.join.several_tickets', ['%order%' => '1001', '%count%' => 2, '%teams%' => 'Corner Crew'])],
            hasTitle: true,
            hasPartner: true,
        );
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        return array_values($this->filesystem->listContents('tmp-imports', true)
            ->filter(static fn (StorageAttributes $item): bool => $item->isFile())
            ->map(static fn (StorageAttributes $item): string => $item->path())
            ->toArray());
    }
}
