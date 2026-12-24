<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Query\GetVenueAttendance;
use SpeedPuzzling\Web\Results\VenueAccountOffer;
use SpeedPuzzling\Web\Results\VenueAttendanceRow;
use SpeedPuzzling\Web\Results\VenueNameCandidate;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueAccountMatches;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueNameMatcher;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueDoorPasscode;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorSignedIn;
use SpeedPuzzling\Web\Value\VenueDoorWho;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The door switch "Signed-in people not on my list" (venue.md §3 "As built: signed-in people not on the list", Jan
 * 2026-12-22), decided by CheckInToVenueHandler under the event's lock for a signed-in player linked to nobody of the
 * event: "Is this you?" among the free names like their profile name (nothing written before the answer), "Yes, I'm …"
 * links and lets them in (attendance says so, a take-back unlinks), no such name or "None of these" = a new participant at
 * once; a name that is another account's, a managed registration, a name taken meanwhile and the switch on "Wait" = a
 * host decides. The presets' values and the fallback of a door stored before the switch are pinned here too.
 */
final class OnlineVenueSignedInDoorTest extends KernelTestCase
{
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    // Signed in, on nobody's row of the event
    private const string PLAYER = PlayerFixture::PLAYER_ADMIN;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private string $venueId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->venueId = OnlineVenueScene::build($this->database, $this->messageBus);
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
    }

    public function testThePresetsAndADoorFromBeforeTheSwitch(): void
    {
        self::assertSame(VenueDoorSignedIn::Wait, VenueDoorPolicy::mostSecure()->signedIn);
        self::assertSame(VenueDoorSignedIn::PickOrJoin, VenueDoorPolicy::balanced()->signedIn);
        self::assertSame(VenueDoorSignedIn::PickOrJoin, VenueDoorPolicy::mostConvenient()->signedIn);

        // Stored before the switch: the preset its other switches are keeps its preset, anything else waits for a host
        foreach ([VenueDoorPolicy::mostSecure(), VenueDoorPolicy::balanced(), VenueDoorPolicy::mostConvenient()] as $preset) {
            $old = $preset->toArray();
            unset($old['signed_in']);
            self::assertTrue(VenueDoorPolicy::fromArray($old)->equals($preset));
        }

        $custom = OnlineVenueScene::anyoneWithThePasscode()->toArray();
        unset($custom['signed_in']);
        self::assertSame(VenueDoorSignedIn::Wait, VenueDoorPolicy::fromArray($custom)->signedIn);
        self::assertSame(VenueDoorSignedIn::PickOrJoin, VenueDoorPolicy::fromArray(['signed_in' => 'pick'] + $custom)->signedIn);
    }

    public function testAFreeNameLikeTheirsIsOneTapAwayAndATakeBackUnlinksIt(): void
    {
        $this->nameThePlayer('Arthur Anonymous');

        // Asked first, nothing written
        self::assertSame(VenueCheckInRefusal::WhichOneIsYou, $this->refusal());
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM online_check_in_request'));
        $offer = $this->offer();
        self::assertSame([self::ARTHUR], array_map(static fn (VenueNameCandidate $one): string => $one->participantId, $offer->offered));
        $token = $offer->tokenOf($offer->offered[0]);
        // The token names the place for this account only - never its id
        self::assertStringNotContainsString(self::ARTHUR, $token);

        $in = $this->checkIn(match: $token);
        self::assertTrue($in->isIn());
        self::assertSame(self::ARTHUR, $in->participantId);
        self::assertSame(self::PLAYER, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));
        self::assertSame('venue_match', $this->database->fetchOne('SELECT connected_via FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));
        // Through the door by the passcode (an account linked to nobody proves nothing yet)
        self::assertSame('passcode', $this->database->fetchOne('SELECT via FROM online_check_in_request WHERE id = :id', ['id' => $in->checkInId]));

        // The hosts' list says how they got in
        self::assertTrue($this->attendanceOf(self::ARTHUR)->pickedTheirName);

        // The next time their account is known (step 3), no question - and the list still says how they came to it
        self::assertTrue($this->checkIn()->isIn());
        self::assertTrue($this->attendanceOf(self::ARTHUR)->pickedTheirName);

        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, self::ARTHUR, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertNull($this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));
        self::assertFalse($this->attendanceOf(self::ARTHUR)->pickedTheirName);
    }

    public function testOnlyNamesLikeTheirsAreOfferedAndAnotherAccountsNeverIs(): void
    {
        OnlineVenueScene::addParticipant($this->database, 'Bea Somebody');
        $swapped = OnlineVenueScene::addParticipant($this->database, 'Anonymous Arthur');
        $this->nameThePlayer('Arthur Anonymous');

        $offered = array_map(static fn (VenueNameCandidate $one): string => $one->participantId, $this->offer()->offered);
        sort($offered);
        $expected = [self::ARTHUR, $swapped];
        sort($expected);
        self::assertSame($expected, $offered);

        // Another account asks the organiser for Arthur's place: the link would pass over it - not offered
        $this->database->executeStatement(
            "INSERT INTO participant_link_request (id, competition_id, participant_id, player_id, status, kind, player_name, player_code, releases_own_registration, created_at)
             VALUES (:id, :competition, :participant, :player, 'pending', 'claim', 'Somebody Else', 'else', false, " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => OnlineVenueScene::COMPETITION, 'participant' => self::ARTHUR, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        self::assertSame([$swapped], array_map(static fn (VenueNameCandidate $one): string => $one->participantId, $this->offer()->offered));

        // Olivia's place is her account's: never offered - a host decides
        $this->nameThePlayer('Olivia Online');
        self::assertSame([], $this->offer()->offered);
        $asked = $this->checkIn();
        self::assertFalse($asked->isIn());
        self::assertSame('pending', $this->statusOf($asked->checkInId));
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => self::OLIVIA]));
    }

    public function testARefusedPairIsNeverOfferedAndThreeRefusalsEndTheirOwnWayIn(): void
    {
        // A name one letter apart is similar - offered too
        $similar = OnlineVenueScene::addParticipant($this->database, 'Arthur Anonymus');
        $this->nameThePlayer('Arthur Anonymous');
        $offered = array_map(static fn (VenueNameCandidate $one): string => $one->participantId, $this->offer()->offered);
        self::assertContains($similar, $offered);

        // The organiser said "Not this person" to the player on Arthur's place: never offered again
        $this->refuse(self::ARTHUR, 'not_this_person');
        self::assertSame([$similar], array_map(static fn (VenueNameCandidate $one): string => $one->participantId, $this->offer()->offered));

        // Three refusals by the organiser at the event: no question, no new place - a host decides
        $this->refuse($similar, 'declined');
        $this->refuse(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'declined');
        self::assertTrue($this->offer()->claimsEnded);
        $asked = $this->checkIn();
        self::assertFalse($asked->isIn());
        self::assertSame('pending', $this->statusOf($asked->checkInId));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE player_id = '" . self::PLAYER . "' AND competition_id = '" . OnlineVenueScene::COMPETITION . "'"));
    }

    /**
     * The profile name is the player's own to change: one tap takes only a name close enough (Jan's "pick or join",
     * narrowed in the review of 2026-12-22); anything looser, or more than three, is a host's decision
     */
    public function testOneTapTakesOnlyACloseNameAndAtMostThree(): void
    {
        // The rule itself
        foreach (
            [
            ['Arthur Anonymous', 'Arthur Anonymous', true],
            ['Arthur Anonymous', 'Anonymous Arthur', true],
            ['Arthur Anonymous', 'Arthur Anonymus', true],
            ['Anna Novak', 'Anna Marie Novak', true],
            ['Arthur Anonymous', 'Artur Anonymus', true],
            ['Anonymous', 'Arthur Anonymous', false],
            ['Arthur Anonymous', 'Anonymous', false],
            ['Zelma', 'Zelda', false],
            ['Arthur Anonymous', 'Arthur Anonymxyz', false],
            ['Arthur A', 'Arthur Anonymous', false],
            ] as [$profile, $list, $oneTap]
        ) {
            self::assertSame($oneTap, VenueNameMatcher::isOneTapMatch($profile, $list), $profile . ' / ' . $list);
        }

        // A one-word profile name matching a longer name of the list: no question, a host decides - and no new place
        $this->nameThePlayer('Anonymous');
        self::assertSame([], $this->offer()->offered);
        $asked = $this->checkIn();
        self::assertFalse($asked->isIn());
        self::assertSame('pending', $this->statusOf($asked->checkInId));
        self::assertSame(0, $this->placesOfThePlayer());
        $this->database->executeStatement('DELETE FROM online_check_in_request');

        // A typo on a one-word name: a host decides
        OnlineVenueScene::addParticipant($this->database, 'Zelda');
        $this->nameThePlayer('Zelma');
        self::assertSame([], $this->offer()->offered);
        self::assertSame('pending', $this->statusOf($this->checkIn()->checkInId));
        $this->database->executeStatement('DELETE FROM online_check_in_request');

        // A close name offered next to a loose one: "None of these, I'm new" is no way past the loose one
        $loose = OnlineVenueScene::addParticipant($this->database, 'Arthur');
        $this->nameThePlayer('Arthur Anonymous');
        $offer = $this->offer();
        self::assertSame([self::ARTHUR], array_map(static fn (VenueNameCandidate $one): string => $one->participantId, $offer->offered));
        self::assertTrue($offer->hostDecides);
        $none = $this->checkIn(match: CheckInToVenue::MATCH_NEW);
        self::assertFalse($none->isIn());
        self::assertSame('pending', $this->statusOf($none->checkInId));
        $this->database->executeStatement('DELETE FROM online_check_in_request');
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $loose]);

        // Four places of their exact name: none offered, a host decides
        for ($i = 0; $i < VenueAccountMatches::MOST_OFFERED; $i++) {
            OnlineVenueScene::addParticipant($this->database, 'Arthur Anonymous');
        }

        self::assertSame([], $this->offer()->offered);
        $many = $this->checkIn();
        self::assertFalse($many->isIn());
        self::assertSame('pending', $this->statusOf($many->checkInId));
        self::assertSame(0, $this->placesOfThePlayer());
    }

    private function placesOfThePlayer(): int
    {
        return $this->number("SELECT COUNT(*) FROM competition_participant WHERE player_id = '" . self::PLAYER . "' AND competition_id = '" . OnlineVenueScene::COMPETITION . "'");
    }

    public function testNobodyLikeThemOrNoneOfTheseIsANewParticipantAtOnce(): void
    {
        // "None of these, I'm new" past a free name like theirs
        $this->nameThePlayer('Arthur Anonymous');
        $joined = $this->checkIn(match: CheckInToVenue::MATCH_NEW);
        self::assertTrue($joined->isIn());
        self::assertNotSame(self::ARTHUR, $joined->participantId);
        self::assertSame(self::PLAYER, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => $joined->participantId]));
        self::assertNull($this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));

        // Nobody of a name like theirs: in at once, no question
        $this->database->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => 'Zed Brandnew', 'id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
        $new = $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertTrue($new->isIn());
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => $new->participantId]));
    }

    public function testAManagedRegistrationANameTakenMeanwhileAndWaitAreAHostsDecision(): void
    {
        $this->nameThePlayer('Arthur Anonymous');

        // Taken by another account between the question and the yes: a request about it
        $token = $this->offer()->tokenOf($this->offer()->offered[0]);
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, connected_via = 'claim' WHERE id = :id", ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => self::ARTHUR]);
        $raced = $this->checkIn(match: $token);
        self::assertFalse($raced->isIn());
        self::assertSame('pending', $this->statusOf($raced->checkInId));
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));
        $this->database->executeStatement('UPDATE competition_participant SET player_id = NULL, connected_via = NULL WHERE id = :id', ['id' => self::ARTHUR]);
        $this->database->executeStatement('DELETE FROM online_check_in_request');

        // A managed registration (a paid event): no question, a host decides
        $this->database->executeStatement('UPDATE competition SET registration_managed = true WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        $managed = $this->checkIn();
        self::assertFalse($managed->isIn());
        self::assertSame('pending', $this->statusOf($managed->checkInId));
        $this->database->executeStatement('UPDATE competition SET registration_managed = false WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        $this->database->executeStatement('DELETE FROM online_check_in_request');

        // "Wait for me": as before the switch
        OnlineVenueScene::door($this->messageBus, new VenueDoorPolicy(VenueDoorWho::ListAndAsked, VenueDoorPasscode::Strangers, true, 60, false, VenueDoorSignedIn::Wait));
        $waits = $this->checkIn();
        self::assertFalse($waits->isIn());
        self::assertSame('pending', $this->statusOf($waits->checkInId));
        $this->database->executeStatement('DELETE FROM online_check_in_request');
        $this->nameThePlayer('Zed Brandnew');
        self::assertFalse($this->checkIn()->isIn());
        self::assertNull($this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));
    }

    /**
     * Registered without an account by somebody's own e-mail (registration.md "Without an account"), registration no longer
     * managed: their name alone connects no account to the place - a host decides, also past "None of these"
     */
    public function testARegistrationWithoutAnAccountIsNeverLinkedByItsName(): void
    {
        $this->nameThePlayer('Arthur Anonymous');
        $token = $this->offer()->tokenOf($this->offer()->offered[0]);
        $this->database->executeStatement(
            "INSERT INTO guest_registration (id, competition_id, participant_id, name, email, locale, round_ids, requested_at, confirmed_at)
             VALUES (:id, :competition, :participant, 'Arthur Anonymous', 'arthur@example.com', 'en', '[]', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => OnlineVenueScene::COMPETITION, 'participant' => self::ARTHUR],
        );

        self::assertSame([], $this->offer()->offered);

        foreach ([null, $token, CheckInToVenue::MATCH_NEW] as $answer) {
            $asked = $this->checkIn(match: $answer);
            self::assertFalse($asked->isIn());
            self::assertSame('pending', $this->statusOf($asked->checkInId));
            self::assertNull($this->database->fetchOne('SELECT player_id FROM competition_participant WHERE id = :id', ['id' => self::ARTHUR]));
            $this->database->executeStatement('DELETE FROM online_check_in_request');
        }
    }

    private function refuse(string $participantId, string $action): void
    {
        $this->database->executeStatement(
            'INSERT INTO participant_link_log (id, competition_id, participant_id, participant_name, player_id, player_name, action, method, by_player_id, at)
             VALUES (:id, :competition, :participant, :participantName, :player, :playerName, :action, NULL, :by, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => OnlineVenueScene::COMPETITION, 'participant' => $participantId, 'participantName' => 'Somebody', 'player' => self::PLAYER, 'playerName' => 'Arthur Anonymous', 'action' => $action, 'by' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
    }

    private function nameThePlayer(string $name): void
    {
        $this->database->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => $name, 'id' => self::PLAYER]);
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
    }

    private function offer(): VenueAccountOffer
    {
        $name = $this->database->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => self::PLAYER]);
        self::assertIsString($name);

        return self::getContainer()->get(VenueAccountMatches::class)->of(OnlineVenueScene::COMPETITION, self::PLAYER, $name);
    }

    private function attendanceOf(string $participantId): VenueAttendanceRow
    {
        $people = self::getContainer()->get(GetVenueAttendance::class)->ofCompetition(OnlineVenueScene::COMPETITION)['people'];
        $row = array_find($people, static fn (VenueAttendanceRow $row): bool => $row->participantId === $participantId);
        self::assertNotNull($row);

        return $row;
    }

    private function checkIn(null|string $match = null, string $playerId = self::PLAYER): VenueCheckInOutcome
    {
        $outcome = $this->messageBus->dispatch(new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: OnlineVenueScene::PASSCODE,
            playerId: $playerId,
            typedName: null,
            insteadOfName: null,
            waitToken: OnlineToken::generate(),
            match: $match,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        return $outcome;
    }

    private function refusal(): null|VenueCheckInRefusal
    {
        try {
            $this->checkIn();
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueCheckInRefused ? $previous->refusal : null;
        }

        return null;
    }

    private function statusOf(string $checkInId): string
    {
        $status = $this->database->fetchOne('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $checkInId]);
        self::assertIsString($status);

        return $status;
    }

    private function number(string $sql): int
    {
        $value = $this->database->fetchOne($sql);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
