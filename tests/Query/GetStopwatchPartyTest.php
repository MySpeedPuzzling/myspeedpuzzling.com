<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchParty;
use SpeedPuzzling\Web\Query\GetStopwatchToJoin;
use SpeedPuzzling\Web\Results\StopwatchPartyMember;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Who reads the list of a stopwatch where everybody has their own time, and what of each other
 */
final class GetStopwatchPartyTest extends KernelTestCase
{
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OWNER_USER = PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string PRIVATE = PlayerFixture::PLAYER_PRIVATE;
    private const string PRIVATE_USER = PlayerFixture::PLAYER_PRIVATE_USER_ID;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testOnlyTheOwnerAndWhoJoinedReadIt(): void
    {
        [$id] = $this->party(['Aunt Zoe', $this->codeOf(PlayerFixture::PLAYER_ADMIN)]);
        $query = self::getContainer()->get(GetStopwatchParty::class);

        foreach ([self::OWNER => self::OWNER_USER, self::EVA => self::EVA_USER] as $playerId => $userId) {
            self::assertCount(5, $query->members($id, $playerId));
            self::assertNotNull($query->state($id, $userId));
        }

        // On the list but not in it, somebody else, and one that never was
        foreach ([PlayerFixture::PLAYER_ADMIN => 'auth0|admin003', PlayerFixture::PLAYER_REGULAR => PlayerFixture::PLAYER_REGULAR_USER_ID] as $playerId => $userId) {
            self::assertSame([], $query->members($id, $playerId));
            self::assertNull($query->state($id, $userId));
        }

        self::assertNull($query->state(Uuid::uuid7()->toString(), self::OWNER_USER));
        self::assertNull($query->state('no-id', self::OWNER_USER));

        $this->database->executeStatement("UPDATE stopwatch SET kind = 'own' WHERE id = ?", [$id]);
        self::assertSame([], $query->members($id, self::OWNER));
        self::assertNull($query->state($id, self::OWNER_USER));
    }

    public function testAPrivateAndABlockedPlayerAreAnotherPuzzlerWithTheirTime(): void
    {
        [$id, $code] = $this->party(['Aunt Zoe']);
        $this->database->executeStatement("UPDATE stopwatch SET status = 'paused', laps = jsonb_set(laps::jsonb, '{0,end}', '\"2126-01-01 00:00:00.000\"') WHERE id = (SELECT own_stopwatch_id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id = ?)", [$id, self::PRIVATE]);

        // The one who joined beside them
        [$nameless] = array_values(array_filter($this->seenBy($id, self::EVA), static fn (StopwatchPartyMember $member): bool => $member->name === null));
        self::assertSame([null, null, null, null], [$nameless->playerId, $nameless->countryCode, $nameless->avatar, $nameless->personId]);
        self::assertGreaterThan(0, $nameless->milliseconds);
        self::assertStringNotContainsString(self::PRIVATE, (string) json_encode($this->seenBy($id, self::EVA)));

        // They let the owner see their profile. Without that it is their code, as in the owner's own list of people
        self::assertContains(PlayerFixture::PLAYER_PRIVATE, array_column($this->seenBy($id, self::OWNER), 'playerId'));
        $this->database->executeStatement('DELETE FROM private_profile_viewer WHERE viewer_id = ?', [self::OWNER]);
        self::assertNotContains(PlayerFixture::PLAYER_PRIVATE, array_column($this->seenBy($id, self::OWNER), 'playerId'));
        self::assertContains($this->codeOf(self::PRIVATE), array_column($this->seenBy($id, self::OWNER), 'name'));
        self::assertNotContains(null, array_column($this->seenBy($id, self::PRIVATE), 'name'));

        // A private owner is named, as on the page before joining, and not shown
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = ?', [self::OWNER]);
        [$owner] = array_values(array_filter($this->seenBy($id, self::EVA), static fn (StopwatchPartyMember $member): bool => $member->isOwner));
        self::assertNotNull($owner->name);
        self::assertSame([null, null], [$owner->playerId, $owner->avatar]);

        // A block goes one way: whoever blocks does not read the name, the other one is told nothing
        $this->database->executeStatement('UPDATE player SET is_private = false WHERE id IN (?, ?)', [self::OWNER, self::PRIVATE]);
        self::assertNotContains(null, array_column($this->seenBy($id, self::EVA), 'name'));
        $this->database->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_uuid_v7(), ?, ?, '2026-01-01')", [self::EVA, self::PRIVATE]);
        self::assertCount(1, array_keys(array_column($this->seenBy($id, self::EVA), 'name'), null, true));
        self::assertNotContains(null, array_column($this->seenBy($id, self::PRIVATE), 'name'));

        // The same block the page before joining warns of
        $this->database->executeStatement('DELETE FROM stopwatch_person WHERE stopwatch_id = ? AND player_id = ?', [$id, self::EVA]);
        $this->viewedBy(self::EVA);
        self::assertTrue(self::getContainer()->get(GetStopwatchToJoin::class)->byCode(StopwatchJoinCode::hashOf($code), self::EVA)?->hasSomebodyTheyBlocked);
    }

    public function testWhoStopsWhom(): void
    {
        [$id] = $this->party(['Aunt Zoe']);
        $withId = static fn (array $members): array => array_values(array_map(static fn (StopwatchPartyMember $member): null|string => $member->name, array_filter($members, static fn (StopwatchPartyMember $member): bool => $member->personId !== null)));

        self::assertSame(['Aunt Zoe'], $withId($this->seenBy($id, self::OWNER)), 'who has no clock, by the owner alone');
        self::assertSame([], $withId($this->seenBy($id, self::EVA)));
    }

    public function testTheMarkChangesWithTheListAndNeverTellsThatSomebodySaved(): void
    {
        [$id] = $this->party(['Aunt Zoe']);
        $mark = fn (): null|string => self::getContainer()->get(GetStopwatchParty::class)->state($id, self::OWNER_USER)?->mark;
        $clock = $this->database->fetchOne('SELECT own_stopwatch_id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id = ?', [$id, self::EVA]);
        $before = $mark();
        self::assertSame($before, $mark());

        foreach (
            [
                'stopped' => ["UPDATE stopwatch SET status = 'paused', laps = jsonb_set(laps::jsonb, '{0,end}', '\"2126-01-01 00:00:00.000\"') WHERE id = ?", $clock],
                'done on the owner\'s phone' => ['UPDATE stopwatch_person SET done_after_milliseconds = 5000 WHERE stopwatch_id = ? AND player_id IS NULL', $id],
                'left' => ['UPDATE stopwatch_person SET gone_at = added_at WHERE own_stopwatch_id = ?', $clock],
            ] as $what => [$statement, $parameter]
        ) {
            $this->database->executeStatement($statement, [$parameter]);
            self::assertNotSame($before, $mark(), $what);
            $before = $mark();

            if ($what === 'stopped') {
                $this->database->executeStatement("UPDATE stopwatch SET status = 'finished' WHERE id = ?", [$clock]);
                self::assertSame($before, $mark());
            }
        }
    }

    /**
     * @param list<string> $people
     * @return array{string, string} started, with Eva and a private player in it
     */
    private function party(array $people): array
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, $people);

        foreach ([self::EVA_USER, self::PRIVATE_USER] as $userId) {
            $bus->dispatch(new JoinStopwatch(Uuid::fromString($id), $userId, StopwatchJoinCode::hashOf($code)));
        }

        $bus->dispatch(new StartStopwatch(Uuid::fromString($id), self::OWNER_USER, null));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return [$id, $code];
    }

    /**
     * @return list<StopwatchPartyMember>
     */
    private function seenBy(string $stopwatchId, string $playerId): array
    {
        $this->viewedBy($playerId);

        return self::getContainer()->get(GetStopwatchParty::class)->members($stopwatchId, $playerId);
    }

    private function viewedBy(string $playerId): void
    {
        $container = self::getContainer();
        $player = $container->get(PlayerRepository::class)->get($playerId);
        assert($player->userId !== null);
        $account = $container->get(UserAccountRepository::class)->findByUserId($player->userId)
            ?? new UserAccount(Uuid::uuid7(), $player->userId, $player->code . '@test.local', TestClock::now());
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($account, 'main', $account->getRoles()));

        $container->get(RetrieveLoggedUserProfile::class)->reset();
        $container->get(HiddenPlayers::class)->reset();
        $container->get(PrivateProfileAccess::class)->reset();
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }
}
