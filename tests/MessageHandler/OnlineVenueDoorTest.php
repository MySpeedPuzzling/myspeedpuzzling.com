<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OnlineJoinRefused;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\ChangeEventVenueDoor;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\ForgetOnlineVenueDevices;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Message\RenewOnlineVenueDoorKey;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\MessageHandler\CheckInToVenueHandler;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueAttempts;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoorKeys;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinRefusal;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueDoorPasscode;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorSignedIn;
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
        // Balanced, with signed-in people not on the list waiting for a host (Balanced itself lets them pick or join:
        // OnlineVenueSignedInDoorTest)
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListAndAsked, VenueDoorPasscode::Strangers, true, VenueDoorPolicy::REMEMBER_DAYS, false, VenueDoorSignedIn::Wait));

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
        // The QR code's key: something proven, so a free name on the list is theirs (OnlineVenueDoorTest's "no secret" case)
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
            doorKey: $this->doorKey(),
        );

        // Balanced: a partner nobody has is no new person
        $this->messageBus->dispatch($checkIn('Arthur Anonymous', 'Brand New Partner'));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Brand New Partner'"));

        // Anyone may come (the QR code still proves the guest's free name): the same check-in brings the partner in, so
        // the line above says something
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::Anyone, VenueDoorPasscode::Strangers, true, 60, false));
        $this->messageBus->dispatch($checkIn('Nora Notoken', 'Other New Partner'));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Other New Partner'"));
    }

    public function testAnOpenDoorsCheckInIsNoRememberedDeviceOnceTheDoorIsTighter(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $open = $this->checkIn(name: 'Rowan Newcomer', passcode: '');
        self::assertTrue($open->isIn());
        self::assertSame('open', $this->viaOf($open->checkInId));
        $since = TestClock::now()->getTimestamp() - 60;

        // Balanced again: the open door proved nothing, so it remembers nobody - the passcode
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::balanced());
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Rowan Newcomer', passcode: '', rememberedCheckInId: $open->checkInId, rememberedSince: $since));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', rememberedCheckInId: $open->checkInId, rememberedSince: $since));

        // The same with a check-in that typed the passcode: remembered (so the line above says something)
        $typed = $this->checkIn(name: 'Arthur Anonymous');
        self::assertTrue($this->checkIn(name: 'Nora Notoken', passcode: '', rememberedCheckInId: $typed->checkInId, rememberedSince: $since)->isIn());
    }

    public function testARememberedGuestWhosePlaceWasLinkedToAnAccountSinceIsNobody(): void
    {
        $first = $this->checkIn(name: 'Arthur Anonymous');
        $since = TestClock::now()->getTimestamp() - 60;
        // Arthur's place is an account's now: the device that typed his name proves nothing of that account
        OnlineVenueScene::link($this->database, self::ARTHUR, PlayerFixture::PLAYER_ADMIN, ParticipantLinkMethod::Organiser);

        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: $since));
    }

    public function testAnotherVenuesKeyAndCheckInOpenNothingHere(): void
    {
        // Another organisation's venue, with a check-in of its own id
        $otherId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SetUpOnlineVenue($otherId, OrganizationFixture::ORGANIZATION_MAPLE_PENDING));
        $this->messageBus->dispatch(new UpdateOnlineVenue(OrganizationFixture::ORGANIZATION_MAPLE_PENDING, 'maple-door', 'Acorn 3'));
        $other = self::getContainer()->get(OnlineVenueRepository::class)->get($otherId);
        $otherKey = self::getContainer()->get(VenueDoorKeys::class)->keyOf($other);
        self::assertNotSame($this->doorKey(), $otherKey);

        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Arthur Anonymous', passcode: '', doorKey: $otherKey));

        // A check-in of this venue, moved to the other one: not this venue's memory
        $first = $this->checkIn(name: 'Arthur Anonymous');
        $this->database->executeStatement('UPDATE online_check_in_request SET venue_id = :other WHERE id = :id', ['other' => $otherId, 'id' => $first->checkInId]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: TestClock::now()->getTimestamp() - 60));
    }

    public function testANewParticipantByTheDoorCountsInTheJoinLinksOwnLimits(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $event = self::getContainer()->get('limiter.online_join_event')->create(OnlineVenueScene::COMPETITION);
        $left = $event->consume(0)->getRemainingTokens();

        self::assertTrue($this->checkIn(name: 'Rowan Newcomer', passcode: '', clientIp: '203.0.113.7')->isIn());
        // Down (the fixture event's bucket is shared with the join link's own suites, which may run alongside)
        self::assertLessThan($left, $event->consume(0)->getRemainingTokens(), 'the join link\'s per-event bucket');

        // The address's bucket used up (by the join page or by the door - the same one): no new person, a calm refusal.
        // The limiter's store outlives the test (config/packages/test/rate_limiter.php): a network of this run only
        $network = sprintf('2001:db8:%x:%x', random_int(1, 0xFFFF), random_int(1, 0xFFFF));
        $ip = self::getContainer()->get('limiter.online_join_ip')->create(OnlineVenueAttempts::addressOf($network . '::7'));
        $ip->consume($ip->consume(0)->getRemainingTokens());
        self::assertSame(VenueCheckInRefusal::TooMany, $this->refusal(name: 'Sky Newcomer', passcode: '', clientIp: $network . '::7'));
        // Another address of the same /64 is the same client: no way around the bucket
        self::assertSame(VenueCheckInRefusal::TooMany, $this->refusal(name: 'Sky Newcomer', passcode: '', clientIp: $network . ':0:dead:beef:1'));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Sky Newcomer'"));
    }

    public function testWithoutAnySecretAFreeNameOnTheListIsAHostsDecision(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        // Nora's free name, typed by anybody: a request - never in as Nora
        $asked = $this->checkIn(name: 'Nora Notoken', passcode: '');
        self::assertFalse($asked->isIn());
        self::assertSame('pending', $this->statusOf($asked->checkInId));
        self::assertNull($this->database->fetchOne('SELECT checked_in_at FROM competition_participant WHERE id = :id', ['id' => self::NORA]));
        // A new name joins at once, as the preset says
        self::assertTrue($this->checkIn(name: 'Rowan Newcomer', passcode: '')->isIn());

        // Custom, the passcode from nobody: the same
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListAndAsked, VenueDoorPasscode::Nobody, false, 0, false));
        self::assertFalse($this->checkIn(name: 'Arthur Anonymous', passcode: '')->isIn());
        self::assertNull($this->database->fetchOne('SELECT checked_in_at FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));

        // Where a secret was given - the passcode under Balanced - the free name is theirs
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::balanced());
        self::assertTrue($this->checkIn(name: 'Arthur Anonymous')->isIn());
    }

    public function testANameWaitsOnceAndABrowserWaitsForOneAnswer(): void
    {
        // The open door, where every name of the list typed is a host's request: the flood the queue must not take
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $requests = 'SELECT COUNT(*) FROM online_check_in_request WHERE competition_id = :c';
        $before = $this->number($requests, ['c' => OnlineVenueScene::COMPETITION]);

        $nora = $this->checkIn(name: 'Nora Notoken', passcode: '');
        self::assertNotNull($nora->waitToken);

        // The same browser again (a new form, Back): the same request, no second row
        $again = $this->checkIn(name: 'nora  NOTOKEN', passcode: '', deviceWaitToken: $nora->waitToken);
        self::assertSame($nora->checkInId, $again->checkInId);
        self::assertSame($nora->waitToken, $again->waitToken);

        // Another browser, the name with first and last swapped: refused - and never handed the first one's secret
        self::assertSame(VenueCheckInRefusal::NameWaiting, $this->refusal(name: 'Notoken Nora', passcode: ''));
        self::assertSame(VenueCheckInRefusal::NameWaiting, $this->refusal(name: 'Nora Notoken', passcode: '', deviceWaitToken: OnlineToken::generate()));
        self::assertSame($before + 1, $this->number($requests, ['c' => OnlineVenueScene::COMPETITION]));

        // The browser asks for another name: it waits for that one now, the first is withdrawn
        $arthur = $this->checkIn(name: 'Arthur Anonymous', passcode: '', deviceWaitToken: $nora->waitToken);
        self::assertNotSame($nora->checkInId, $arthur->checkInId);
        self::assertSame('withdrawn', $this->statusOf($nora->checkInId));
        self::assertSame('pending', $this->statusOf($arthur->checkInId));

        // Nora's name is free to ask for again - by anybody, once
        $noraAgain = $this->checkIn(name: 'Nora Notoken', passcode: '');
        self::assertSame('pending', $this->statusOf($noraAgain->checkInId));
        self::assertSame(2, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE competition_id = :c AND status = 'pending'", ['c' => OnlineVenueScene::COMPETITION]));
    }

    public function testTheHostsQueueHasACeiling(): void
    {
        // Balanced: a name nobody has on the list is a host's request
        $first = $this->checkIn(name: 'Quinn Queue');
        $going = $this->number("SELECT COUNT(*) FROM competition_participant WHERE competition_id = :c AND deleted_at IS NULL AND (registration_status IS NULL OR registration_status <> 'waitlisted')", ['c' => OnlineVenueScene::COMPETITION]);
        $cap = max(CheckInToVenueHandler::MIN_PENDING_CAP, 2 * $going);
        self::assertSame(CheckInToVenueHandler::MIN_PENDING_CAP, $cap, 'the scene\'s few people: the floor holds');

        // Fill the queue up to the cap with copies of that request under other names (no wait secret)
        $columns = array_values(array_filter($this->database->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'online_check_in_request' ORDER BY ordinal_position"), is_string(...)));
        $select = array_map(static fn (string $column): string => match ($column) {
            'id' => 'gen_uuid_v7()',
            'typed_name' => "'Queued ' || n",
            'wait_token' => 'NULL',
            default => $column,
        }, $columns);
        $this->database->executeStatement(sprintf(
            'INSERT INTO online_check_in_request (%s) SELECT %s FROM online_check_in_request, generate_series(1, :more) AS n WHERE id = :id',
            implode(', ', $columns),
            implode(', ', $select),
        ), ['more' => $cap - 1, 'id' => $first->checkInId]);
        self::assertSame($cap, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE competition_id = :c AND status = 'pending'", ['c' => OnlineVenueScene::COMPETITION]));

        // Full: a new name is refused, nothing written
        self::assertSame(VenueCheckInRefusal::TooMany, $this->refusal(name: 'Rhea Late'));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE typed_name = 'Rhea Late'"));
        // The browser that already waits may still change its name - its request goes, the new one takes its place
        self::assertNotNull($first->waitToken);
        $changed = $this->checkIn(name: 'Quinn Queuer', deviceWaitToken: $first->waitToken);
        self::assertSame('withdrawn', $this->statusOf($first->checkInId));
        self::assertSame('pending', $this->statusOf($changed->checkInId));
        // A signed-in player can still ask when the guests' queue is full: a script filling it keeps no account out
        $player = $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertFalse($player->isIn());
        self::assertSame('pending', $this->statusOf($player->checkInId));
        self::assertSame(VenueCheckInRefusal::TooMany, $this->refusal(name: 'Rhea Late'), 'their request takes no guest\'s place');

        // A host answers one: there is room again
        $this->database->executeStatement("UPDATE online_check_in_request SET status = 'declined', decided_at = " . TestClock::SQL_NOW . " WHERE typed_name = 'Queued 1'");
        self::assertSame('pending', $this->statusOf($this->checkIn(name: 'Rhea Late')->checkInId));
    }

    public function testOneAddressDoesNotFillTheGuestsQueue(): void
    {
        // The limiter's store outlives the test (config/packages/test/rate_limiter.php): a network of this run only, its
        // bucket left with the production limit's last few tokens
        $network = sprintf('2001:db8:%x:%x', random_int(1, 0xFFFF), random_int(1, 0xFFFF));
        $bucket = self::getContainer()->get('limiter.online_venue_requests')->create(OnlineVenueAttempts::addressOf($network . '::1'));
        $bucket->consume($bucket->consume(0)->getRemainingTokens() - 2);

        // Balanced: a name nobody has on the list is a host's request - two more from this /64, then no more
        self::assertSame('pending', $this->statusOf($this->checkIn(name: 'Quinn Queue', clientIp: $network . '::1')->checkInId));
        self::assertSame('pending', $this->statusOf($this->checkIn(name: 'Rhea Queue', clientIp: $network . ':0:dead:beef:2')->checkInId));
        self::assertSame(VenueCheckInRefusal::TooMany, $this->refusal(name: 'Sky Queue', clientIp: $network . '::3'));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE typed_name = 'Sky Queue'"));

        // The same browser asking again takes nothing: its own request back
        $again = $this->checkIn(name: 'Quinn Queue', clientIp: $network . '::1', deviceWaitToken: $this->waitTokenOf('Quinn Queue'));
        self::assertSame('pending', $this->statusOf($again->checkInId));
        // A signed-in player from that address is not counted, nor is anybody from another address
        self::assertSame('pending', $this->statusOf($this->checkIn(playerId: PlayerFixture::PLAYER_WITH_STRIPE, clientIp: $network . '::4')->checkInId));
        self::assertSame('pending', $this->statusOf($this->checkIn(name: 'Sky Queue', clientIp: sprintf('2001:db8:%x::1', random_int(1, 0xFFFF)))->checkInId));
    }

    public function testANameNoHostTookUpIsNotHeldForever(): void
    {
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        // Somebody typed Nora's name first; within the time a name is held, another browser is refused
        $first = $this->checkIn(name: 'Nora Notoken', passcode: '');
        self::assertSame(VenueCheckInRefusal::NameWaiting, $this->refusal(name: 'Nora Notoken', passcode: ''));

        // No host took it up for longer: the new request takes its place, never the first one's secret
        $this->database->executeStatement(
            'UPDATE online_check_in_request SET created_at = ' . TestClock::SQL_NOW . " - make_interval(secs => :held) WHERE id = :id",
            ['held' => CheckInToVenueHandler::NAME_HELD_FOR_SECONDS, 'id' => $first->checkInId],
        );
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
        $second = $this->checkIn(name: 'nora notoken', passcode: '');
        self::assertNotSame($first->checkInId, $second->checkInId);
        self::assertNotSame($first->waitToken, $second->waitToken);
        self::assertSame('withdrawn', $this->statusOf($first->checkInId));
        self::assertSame('pending', $this->statusOf($second->checkInId));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE competition_id = :c AND status = 'pending' AND lower(typed_name) = 'nora notoken'", ['c' => OnlineVenueScene::COMPETITION]));
        // ...and holds the name in turn
        self::assertSame(VenueCheckInRefusal::NameWaiting, $this->refusal(name: 'Nora Notoken', passcode: ''));
    }

    public function testTheHandlerReadsTheDoorAgainUnderTheLock(): void
    {
        $first = $this->checkIn(name: 'Arthur Anonymous');
        $since = TestClock::now()->getTimestamp() - 60;
        $repository = self::getContainer()->get(OnlineCheckInRequestRepository::class);

        // The page read the check-in (admitted) before the lock; a host's take-back commits in between
        self::assertNotNull($repository->find($first->checkInId));
        $this->database->executeStatement("UPDATE online_check_in_request SET status = 'taken_back' WHERE id = :id", ['id' => $first->checkInId]);
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Nora Notoken', passcode: '', rememberedCheckInId: $first->checkInId, rememberedSince: $since));

        // The event's own door, changed in between: Most secure takes no guest
        self::getContainer()->get(CompetitionRepository::class)->get(OnlineVenueScene::COMPETITION);
        $this->database->executeStatement('UPDATE competition SET online_door = :door WHERE id = :id', ['door' => json_encode(VenueDoorPolicy::mostSecure()->toArray()), 'id' => OnlineVenueScene::COMPETITION]);
        self::assertSame(VenueCheckInRefusal::AccountRequired, $this->refusal(name: 'Nora Notoken'));
    }

    public function testTheVenueDoorRulesTheEventsJoinLink(): void
    {
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        // Balanced and Most convenient: the link as ever
        self::assertNull($this->joinRefusal(null, 'Gina Guest'));
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        self::assertNull($this->joinRefusal(null, 'Hugo Guest'));

        // Accounts only: a guest signs in first, an account joins
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::Anyone, VenueDoorPasscode::Strangers, true, 60, true));
        self::assertSame(OnlineJoinRefusal::AccountRequired, $this->joinRefusal(null, 'Ivy Guest'));
        self::assertNull($this->joinRefusal(PlayerFixture::PLAYER_ADMIN, null));

        // Only my list: nobody joins by the link, an account neither
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListOnly, VenueDoorPasscode::Strangers, true, 60, false));
        self::assertSame(OnlineJoinRefusal::ListOnly, $this->joinRefusal(null, 'Jade Guest'));
        self::assertSame(OnlineJoinRefusal::ListOnly, $this->joinRefusal(PlayerFixture::PLAYER_WITH_FAVORITES, null));

        // The event's own door wins: Most secure on the event, Most convenient on the venue
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::mostConvenient());
        $this->messageBus->dispatch(new ChangeEventVenueDoor(OnlineVenueScene::COMPETITION, VenueDoorPolicy::mostSecure()));
        self::assertSame(OnlineJoinRefusal::ListOnly, $this->joinRefusal(null, 'Kim Guest'));

        // The venue's door changed after the page read it, before the lock: the handler reads it again
        $this->messageBus->dispatch(new ChangeEventVenueDoor(OnlineVenueScene::COMPETITION, null));
        self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId);
        $this->database->executeStatement('UPDATE online_venue SET door = :door WHERE id = :id', ['door' => json_encode(VenueDoorPolicy::mostSecure()->toArray()), 'id' => $this->venueId]);
        self::assertSame(OnlineJoinRefusal::ListOnly, $this->joinRefusal(null, 'Lia Guest'));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name IN ('Ivy Guest', 'Jade Guest', 'Kim Guest', 'Lia Guest')"));
        self::assertSame(2, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name IN ('Gina Guest', 'Hugo Guest')"));
    }

    /**
     * The rest of the invariants under every door (the first three above): a wrong key reads exactly like a wrong
     * passcode, a guest's check-in never links an account (only a proven account brings results to a profile)
     */
    #[DataProvider('presets')]
    public function testAWrongKeyIsAWrongPasscodeAndAGuestNeverLinksAnAccount(VenueDoorPolicy $door): void
    {
        OnlineVenueScene::door($this->messageBus, $door);
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $linked = $this->number('SELECT COUNT(*) FROM competition_participant WHERE player_id IS NOT NULL AND competition_id = :id', ['id' => OnlineVenueScene::COMPETITION]);

        self::assertSame(
            $this->refusal(name: 'Quinn Newcomer', passcode: 'wrong'),
            $this->refusal(name: 'Quinn Newcomer', passcode: 'wrong', doorKey: OnlineToken::generate()),
        );

        foreach (['Arthur Anonymous', 'Nora Notoken', 'Olivia Online', 'Zoe Newcomer'] as $name) {
            $this->refusal(name: $name, doorKey: $this->doorKey());
        }

        self::assertSame($linked, $this->number('SELECT COUNT(*) FROM competition_participant WHERE player_id IS NOT NULL AND competition_id = :id', ['id' => OnlineVenueScene::COMPETITION]));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM online_check_in_request WHERE player_id IS NOT NULL'));
    }

    private function joinRefusal(null|string $playerId, null|string $name): null|OnlineJoinRefusal
    {
        $token = $this->database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        self::assertIsString($token);

        try {
            $this->messageBus->dispatch(new JoinOnlineRound(
                competitionId: OnlineVenueScene::COMPETITION,
                roundId: OnlineVenueScene::SOLO,
                joinToken: $token,
                playerId: $playerId,
                joinerName: $name,
                country: null,
                members: [],
                teamName: null,
                email: null,
                knownParticipantToken: null,
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();
            self::assertInstanceOf(OnlineJoinRefused::class, $previous);

            return $previous->refusal;
        }

        return null;
    }

    private function doorKey(): string
    {
        $venue = self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId);

        return self::getContainer()->get(VenueDoorKeys::class)->keyOf($venue);
    }

    private function checkIn(null|string $name = null, null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|string $insteadOf = null, null|string $doorKey = null, bool $host = false, null|string $rememberedCheckInId = null, null|int $rememberedSince = null, null|string $clientIp = null, null|string $deviceWaitToken = null): VenueCheckInOutcome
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
            clientIp: $clientIp,
            deviceWaitToken: $deviceWaitToken,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        return $outcome;
    }

    private function refusal(null|string $name = null, null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|string $doorKey = null, bool $host = false, null|string $rememberedCheckInId = null, null|int $rememberedSince = null, null|string $insteadOf = null, null|string $clientIp = null, null|string $deviceWaitToken = null): null|VenueCheckInRefusal
    {
        try {
            $this->checkIn($name, $playerId, $passcode, $insteadOf, $doorKey, $host, $rememberedCheckInId, $rememberedSince, $clientIp, $deviceWaitToken);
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

    private function waitTokenOf(string $typedName): string
    {
        $token = $this->database->fetchOne("SELECT wait_token FROM online_check_in_request WHERE typed_name = :name AND status = 'pending'", ['name' => $typedName]);
        self::assertIsString($token);

        return $token;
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
