<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\ChangeEventVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\ForgetOnlineVenueDevices;
use SpeedPuzzling\Web\Message\RenewOnlineVenueDoorKey;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueDoorPasscode;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorWho;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The online venue's door (docs/features/online-competitions/venue.md §3 "As built: the door"), decided by
 * CheckInToVenueHandler under the event's lock: who is recognised and so types no passcode (a signed-in player with a
 * proven place, a remembered device - valid, expired, forgotten, taken back -, the venue's QR code - current, old after
 * each way it changes -, a host), unknown people with and without the passcode under each preset, a signed-in player not
 * on the list, an event's own door, and how each check-in came in (`via`). The invariants hold under every preset
 * (data provider): a typed name never opens a place linked to an account, a substitute always waits for a host, a
 * closed venue lets nobody in, an account-only door lets no guest in - nor a host's yes to one.
 */
final class OnlineVenueDoorTest extends KernelTestCase
{
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private string $venueId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->venueId = OnlineVenueScene::build($this->database, $this->messageBus);
    }

    public function testANewVenueAndAnOldOneHaveTheBalancedDoor(): void
    {
        $venue = self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId);
        self::assertTrue($venue->door()->equals(VenueDoorPolicy::balanced()));

        // A venue from before the switches, as every one is on the deploy: the columns' defaults, read again
        $this->database->executeStatement("UPDATE online_venue SET door = '{}', door_key_seed = NULL, devices_forgotten_at = NULL WHERE id = :id", ['id' => $this->venueId]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
        $old = self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId);
        self::assertNull($old->doorKeySeed);
        self::assertTrue($old->door()->equals(VenueDoorPolicy::balanced()));
        // Its QR key: a secret of its own all the same, never empty, never the passcode
        $keys = self::getContainer()->get(VenueDoorKeys::class);
        $oldKey = $keys->keyOf($old);
        self::assertTrue(OnlineToken::looksValid($oldKey));
        self::assertNotSame(OnlineVenueScene::PASSCODE, $oldKey);
        self::assertFalse($keys->matches($old, ''));
        self::assertFalse($keys->matches($old, null));
        self::assertTrue($this->checkIn(name: 'Arthur Anonymous', passcode: '', doorKey: $oldKey)->isIn());
        // "Make a new QR code" gives it a seed: the old key is dead
        $this->messageBus->dispatch(new RenewOnlineVenueDoorKey(OnlineVenueScene::ORGANIZATION));
        self::assertNotSame($oldKey, $this->doorKey());
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', doorKey: $oldKey));

        // A damaged value is never wider than Balanced
        self::assertTrue(VenueDoorPolicy::fromArray([])->equals(VenueDoorPolicy::balanced()));
        self::assertTrue(VenueDoorPolicy::fromArray(['who' => 'everybody', 'passcode' => 7, 'remember_days' => 999])->equals(VenueDoorPolicy::balanced()));
    }

    public function testASignedInPlayerWithAProvenPlaceTypesNoPasscodeUnderBalanced(): void
    {
        // PLAYER_REGULAR is Olivia's account, her link confirmed
        $outcome = $this->checkIn(playerId: PlayerFixture::PLAYER_REGULAR, passcode: '');

        self::assertTrue($outcome->isIn());
        self::assertSame(self::OLIVIA, $outcome->participantId);
        self::assertSame('account', $this->viaOf($outcome->checkInId));

        // Most secure: everybody types it
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(playerId: PlayerFixture::PLAYER_REGULAR, passcode: ''));
        self::assertTrue($this->checkIn(playerId: PlayerFixture::PLAYER_REGULAR)->isIn());
    }

    public function testAClaimAloneIsNoProof(): void
    {
        // A place merely claimed ("This is me", not confirmed): the player is not recognised
        $this->database->executeStatement("UPDATE competition_participant SET online_link_confirmed_at = NULL, connected_via = 'claim' WHERE id = :id", ['id' => self::OLIVIA]);

        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(playerId: PlayerFixture::PLAYER_REGULAR, passcode: ''));
    }

    public function testASignedInPlayerNotOnTheListTypesThePasscodeAndWaitsForAHost(): void
    {
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(playerId: PlayerFixture::PLAYER_ADMIN, passcode: ''));
        $asked = $this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN);
        self::assertFalse($asked->isIn());
        self::assertSame('pending', $this->statusOf($asked->checkInId));
        self::assertSame('passcode', $this->viaOf($asked->checkInId));

        // Only my list: turned away, no request
        $this->database->executeStatement('DELETE FROM online_check_in_request');
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListOnly, VenueDoorPasscode::Strangers, true, 60, false));
        self::assertSame(VenueCheckInRefusal::NotOnList, $this->refusal(playerId: PlayerFixture::PLAYER_ADMIN));
        // Nor "instead of" a name nobody on the list has - that would be anybody's way to ask the hosts
        self::assertSame(VenueCheckInRefusal::NotOnList, $this->refusal(playerId: PlayerFixture::PLAYER_ADMIN, insteadOf: 'Nobody Known'));
        self::assertSame(VenueCheckInRefusal::NotOnList, $this->refusal(name: 'Quinn Newcomer', insteadOf: 'Nobody Known'));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM online_check_in_request'));
        // Instead of somebody on it: a host decides
        self::assertFalse($this->checkIn(name: 'Quinn Newcomer', insteadOf: 'Arthur Anonymous')->isIn());
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE status = 'pending'"));
    }

    public function testAnUnknownGuestUnderEachPreset(): void
    {
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        // Balanced: the passcode, then a host
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Quinn Newcomer', passcode: ''));
        $asked = $this->checkIn(name: 'Quinn Newcomer');
        self::assertFalse($asked->isIn());
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Quinn Newcomer'"));

        // Most secure: no guest at all - the door first, so a wrong passcode reads the same
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Rowan Newcomer', passcode: ''));
        self::assertSame(VenueCheckInRefusal::AccountRequired, $this->refusal(name: 'Rowan Newcomer'));
        // Not even a name on the list
        self::assertSame(VenueCheckInRefusal::AccountRequired, $this->refusal(name: 'Arthur Anonymous'));

        // Most convenient: no passcode, a new name joins by the join link's rules
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $joined = $this->checkIn(name: 'Rowan Newcomer', passcode: '');
        self::assertTrue($joined->isIn());
        self::assertSame('open', $this->viaOf($joined->checkInId));
        self::assertSame('join_link', $this->database->fetchOne('SELECT source FROM competition_participant WHERE id = :id', ['id' => $joined->participantId]));
    }

    public function testARememberedDeviceSkipsThePasscodeOnlyWhileItIsRemembered(): void
    {
        $first = $this->checkIn(name: 'Arthur Anonymous');
        self::assertTrue($first->isIn());
        self::assertSame('passcode', $this->viaOf($first->checkInId));
        $since = TestClock::now()->getTimestamp() - 3600;

        // Valid: no passcode - and only the passcode: the list still decides (Nora's free name, as anybody typing it)
        $again = $this->checkIn(name: 'Nora Notoken', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: $since);
        self::assertTrue($again->isIn());
        self::assertSame(self::NORA, $again->participantId);
        self::assertSame('device', $this->viaOf($again->checkInId));
        // A name nobody has: a host decides
        self::assertFalse($this->checkIn(name: 'Quinn Newcomer', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: $since)->isIn());

        // Expired: older than the door's days
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Quinn Newcomer', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: TestClock::now()->getTimestamp() - 61 * 86400));
        // Remember off
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListAndAsked, VenueDoorPasscode::Strangers, true, 0, false));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Quinn Newcomer', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: $since));
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::balanced());

        // A check-in id the device never got
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Quinn Newcomer', passcode: '', rememberedCheckInId: Uuid::uuid7()->toString(), rememberedSince: $since));

        // Forgotten: "Forget all devices"
        $this->messageBus->dispatch(new ForgetOnlineVenueDevices(OnlineVenueScene::ORGANIZATION));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Quinn Newcomer', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: $since));
    }

    public function testATakenBackCheckInIsNoRememberedDevice(): void
    {
        $first = $this->checkIn(name: 'Arthur Anonymous');
        $since = TestClock::now()->getTimestamp() - 60;
        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, self::ARTHUR, PlayerFixture::PLAYER_WITH_STRIPE));

        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: $since));
    }

    public function testASignedInPlayerIsRememberedByTheirAccount(): void
    {
        // Not on the list: their check-in at the venue a host said yes to remembers the account
        $asked = $this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $asked->checkInId, PlayerFixture::PLAYER_WITH_STRIPE, true, null, true, [OnlineVenueScene::SOLO], 'Admin Puzzler'));

        // Their own place now: in without the passcode
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = NULL WHERE player_id = :player AND competition_id = :competition', ['player' => PlayerFixture::PLAYER_ADMIN, 'competition' => OnlineVenueScene::COMPETITION]);
        self::assertTrue($this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN, passcode: '')->isIn());
    }

    public function testTheVenueQrCodeSkipsThePasscodeUntilItChanges(): void
    {
        $key = $this->doorKey();
        $outcome = $this->checkIn(name: 'Arthur Anonymous', passcode: '', doorKey: $key);
        self::assertTrue($outcome->isIn());
        self::assertSame('qr', $this->viaOf($outcome->checkInId));

        // Never the passcode, never a made-up key, never empty
        self::assertNotSame(OnlineVenueScene::PASSCODE, $key);
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', doorKey: OnlineToken::generate()));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', doorKey: ''));

        // "Make a new QR code"
        $this->messageBus->dispatch(new RenewOnlineVenueDoorKey(OnlineVenueScene::ORGANIZATION));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', doorKey: $key));
        $key = $this->doorKey();

        // A new passcode
        $this->messageBus->dispatch(new UpdateOnlineVenue(OnlineVenueScene::ORGANIZATION, OnlineVenueScene::SLUG, 'Maple Leaf'));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', doorKey: $key));
        $key = $this->doorKey();

        // Closing (and opening again)
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, true));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', doorKey: $key));

        // The current one, while the door lets it
        self::assertTrue($this->checkIn(name: 'Nora Notoken', passcode: '', doorKey: $this->doorKey())->isIn());
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListAndAsked, VenueDoorPasscode::Strangers, false, 60, false));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Quinn Newcomer', passcode: '', doorKey: $this->doorKey()));
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(playerId: PlayerFixture::PLAYER_REGULAR, passcode: '', doorKey: $this->doorKey()));
    }

    public function testAHostNeverTypesThePasscode(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());
        OnlineVenueScene::addParticipant($this->database, 'Stripe Host', PlayerFixture::PLAYER_WITH_STRIPE);
        $this->database->executeStatement("UPDATE competition_participant SET connected_via = 'organiser', online_link_confirmed_at = " . TestClock::SQL_NOW . " WHERE name = 'Stripe Host'");

        self::assertTrue($this->checkIn(playerId: PlayerFixture::PLAYER_WITH_STRIPE, passcode: '', host: true)->isIn());
    }

    public function testAnEventsOwnDoorWinsOverTheVenuesAndGoesBack(): void
    {
        $this->messageBus->dispatch(new ChangeEventVenueDoor(OnlineVenueScene::COMPETITION, VenueDoorPolicy::mostSecure()));
        self::assertSame(VenueCheckInRefusal::AccountRequired, $this->refusal(name: 'Arthur Anonymous'));

        $this->messageBus->dispatch(new ChangeEventVenueDoor(OnlineVenueScene::COMPETITION, null));
        self::assertTrue($this->checkIn(name: 'Arthur Anonymous')->isIn());
    }

    /**
     * @return iterable<string, array{VenueDoorPolicy}>
     */
    public static function presets(): iterable
    {
        yield 'most secure' => [VenueDoorPolicy::mostSecure()];
        yield 'balanced' => [VenueDoorPolicy::balanced()];
        yield 'most convenient' => [VenueDoorPolicy::mostConvenient()];
        yield 'anybody, no passcode, no account needed, no memory' => [new VenueDoorPolicy(VenueDoorWho::Anyone, VenueDoorPasscode::Nobody, false, 0, false)];
    }

    #[DataProvider('presets')]
    public function testATypedNameNeverOpensAPlaceLinkedToAnAccount(VenueDoorPolicy $door): void
    {
        OnlineVenueScene::door($this->messageBus, $door);
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        try {
            $outcome = $this->checkIn(name: 'Olivia Online', doorKey: $this->doorKey());
            self::assertFalse($outcome->isIn());
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(VenueCheckInRefused::class, $failed->getPrevious());
        }

        self::assertNull($this->database->fetchOne('SELECT checked_in_at FROM competition_participant WHERE id = :id', ['id' => self::OLIVIA]));
    }

    #[DataProvider('presets')]
    public function testASubstituteAlwaysWaitsForAHost(VenueDoorPolicy $door): void
    {
        OnlineVenueScene::door($this->messageBus, $door);

        // Signed in (any door takes them) and as a guest (where guests are welcome)
        self::assertFalse($this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN, insteadOf: 'Arthur Anonymous', doorKey: $this->doorKey())->isIn());

        if ($door->takesGuests()) {
            self::assertFalse($this->checkIn(name: 'Sam Stand-in', insteadOf: 'Arthur Anonymous', doorKey: $this->doorKey())->isIn());
        }

        self::assertSame(0, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE status <> 'pending'"));
        self::assertNull($this->database->fetchOne('SELECT checked_in_at FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));
    }

    #[DataProvider('presets')]
    public function testAClosedVenueLetsNobodyIn(VenueDoorPolicy $door): void
    {
        OnlineVenueScene::door($this->messageBus, $door);
        $key = $this->doorKey();
        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));

        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Arthur Anonymous', doorKey: $key));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(playerId: PlayerFixture::PLAYER_REGULAR));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(playerId: PlayerFixture::PLAYER_WITH_STRIPE, host: true));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM online_check_in_request'));
    }

    public function testAnAccountOnlyDoorTakesNoHostsYesToAGuest(): void
    {
        $asked = $this->checkIn(name: 'Quinn Newcomer');
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostSecure());

        try {
            $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $asked->checkInId, PlayerFixture::PLAYER_WITH_STRIPE, true, null, true, [OnlineVenueScene::SOLO], 'Quinn Newcomer'));
            self::fail('A guest was let in at an account-only door');
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();
            self::assertInstanceOf(VenueAnswerRefused::class, $refused);
            self::assertSame(VenueAnswerRefusal::AccountRequired, $refused->refusal);
        }

        // A no stays possible
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $asked->checkInId, PlayerFixture::PLAYER_WITH_STRIPE, false, null));
        self::assertSame('declined', $this->statusOf($asked->checkInId));
    }

    public function testOnlyAnOpenDoorTakesNewPartnersByName(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $checkIn = fn (string $name, string $partner): CheckInToVenue => new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: OnlineVenueScene::PASSCODE,
            playerId: null,
            typedName: $name,
            insteadOfName: null,
            waitToken: OnlineToken::generate(),
            teams: [new VenueTeam($pairs, [new OnlineJoinMember($partner)])],
        );

        // Balanced: a partner nobody has is no new person
        $this->messageBus->dispatch($checkIn('Arthur Anonymous', 'Brand New Partner'));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Brand New Partner'"));

        // Most convenient: the same check-in brings the partner in (so the line above says something)
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch($checkIn('Nora Notoken', 'Other New Partner'));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Other New Partner'"));
    }

    private function doorKey(): string
    {
        $venue = self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId);

        return self::getContainer()->get(VenueDoorKeys::class)->keyOf($venue);
    }

    private function checkIn(null|string $name = null, null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|string $insteadOf = null, null|string $doorKey = null, bool $host = false, null|string $rememberedCheckInId = null, null|int $rememberedSince = null): VenueCheckInOutcome
    {
        $outcome = $this->messageBus->dispatch(new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: $passcode,
            playerId: $playerId,
            typedName: $name,
            insteadOfName: $insteadOf,
            waitToken: OnlineToken::generate(),
            doorKey: $doorKey,
            host: $host,
            rememberedCheckInId: $rememberedCheckInId,
            rememberedSince: $rememberedSince,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        return $outcome;
    }

    private function refusal(null|string $name = null, null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|string $doorKey = null, bool $host = false, null|string $rememberedCheckInId = null, null|int $rememberedSince = null, null|string $insteadOf = null): null|VenueCheckInRefusal
    {
        try {
            $this->checkIn($name, $playerId, $passcode, $insteadOf, $doorKey, $host, $rememberedCheckInId, $rememberedSince);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueCheckInRefused ? $previous->refusal : null;
        }

        return null;
    }

    private function viaOf(string $checkInId): null|string
    {
        $via = $this->database->fetchOne('SELECT via FROM online_check_in_request WHERE id = :id', ['id' => $checkInId]);

        return is_string($via) ? $via : null;
    }

    private function statusOf(string $checkInId): string
    {
        $status = $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $checkInId]);
        self::assertIsString($status);

        return $status;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        $value = $this->database->fetchOne($sql, $parameters);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
