<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Message\UpdateOnlineVenue;
use SpeedPuzzling\Web\Message\WithdrawVenueCheckIn;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Checking in at an organisation's online venue (docs/features/online-competitions/venue.md §3) and the hosts' answers:
 * the one free name that is in at once, every name that needs a host (linked to an account, already used, several,
 * similar), a swapped name, nobody on the list (the join link's rules), a wrong passcode and a closed venue answering
 * the same, a changed passcode, a signed-in player, "I'm playing instead of …" (the original's link dies, the account
 * link stays with them; nothing to hand over = a new person), a yes as a participant or a new person, a no, a
 * withdrawn check-in, and a taken-back one (a link the yes made is undone, any linked player's next tap needs a host).
 */
final class OnlineVenueCheckInTest extends KernelTestCase
{
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;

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

    public function testTheOneFreeNameIsInAtOnceAndNeedsAHostTheSecondTime(): void
    {
        $outcome = $this->checkIn(name: '  arthur   ANONYMOUS ');

        self::assertTrue($outcome->isIn());
        self::assertSame(self::ARTHUR, $outcome->participantId);
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $outcome->onlineToken);
        self::assertTrue($outcome->guestRow);
        self::assertNotNull($this->participant(self::ARTHUR)['checked_in_at']);
        self::assertSame('admitted', $this->statusOf($outcome->checkInId));

        // Somebody else typing the same name: the name is used now - the host decides, nobody gets the link
        $again = $this->checkIn(name: 'Arthur Anonymous');
        self::assertFalse($again->isIn());
        self::assertNotNull($again->waitToken);
        self::assertSame('pending', $this->statusOf($again->checkInId));
        self::assertSame(self::ARTHUR, $this->database->fetchOne('SELECT participant_id FROM online_check_in_request WHERE id = :id', ['id' => $again->checkInId]));
    }

    public function testAFreeNameWithoutALinkGetsOneAndFirstAndLastNameMaySwap(): void
    {
        $outcome = $this->checkIn(name: 'Notoken Nora');

        self::assertSame(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, $outcome->participantId);
        self::assertNotNull($outcome->onlineToken);
        self::assertSame($outcome->onlineToken, $this->participant(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN)['online_token']);
    }

    public function testANameLinkedToAnAccountNeverOpensItsEntry(): void
    {
        $outcome = $this->checkIn(name: 'Olivia Online');

        self::assertFalse($outcome->isIn());
        self::assertSame('pending', $this->statusOf($outcome->checkInId));
        self::assertNull($this->participant(self::OLIVIA)['checked_in_at']);

        // Nor can a host hand it to a guest
        self::assertSame(VenueAnswerRefusal::LinkedToAccount, $this->answerRefusal($outcome->checkInId, true, self::OLIVIA));
    }

    public function testSeveralOrOnlySimilarNamesNeedAHost(): void
    {
        OnlineVenueScene::addParticipant($this->database, 'Pat Twin');
        OnlineVenueScene::addParticipant($this->database, 'Pat Twin');
        self::assertFalse($this->checkIn(name: 'Pat Twin')->isIn());

        // A typo of a free name, and a part of it
        self::assertFalse($this->checkIn(name: 'Arthur Anonymus')->isIn());
        self::assertFalse($this->checkIn(name: 'Arthur')->isIn());
        self::assertNull($this->participant(self::ARTHUR)['checked_in_at']);

        // A free exact match beside a similar name is not unambiguous either
        OnlineVenueScene::addParticipant($this->database, 'Nora Notoken Jr');
        self::assertFalse($this->checkIn(name: 'Nora Notoken')->isIn());
    }

    public function testNobodyOnTheListJoinsByTheJoinLinksRulesOrWaitsForAHost(): void
    {
        // The join link is off: the round takes nobody by link - a host decides
        $waiting = $this->checkIn(name: 'Quinn Newcomer');
        self::assertFalse($waiting->isIn());
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Quinn Newcomer'"));

        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $joined = $this->checkIn(name: 'Rowan Newcomer');

        self::assertTrue($joined->isIn());
        $row = $this->participant((string) $joined->participantId);
        self::assertSame('join_link', $row['source']);
        self::assertNull($row['player_id']);
        self::assertNotNull($row['checked_in_at']);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => $joined->participantId, 'round' => OnlineVenueScene::SOLO]));
        self::assertTrue((bool) $this->database->fetchOne('SELECT created_participant FROM online_check_in_request WHERE id = :id', ['id' => $joined->checkInId]));
    }

    public function testAWrongPasscodeAndAClosedVenueAnswerTheSameAndAChangeWorksAtOnce(): void
    {
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Arthur Anonymous', passcode: 'tulip 8'));

        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Arthur Anonymous'));

        $this->messageBus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, true));
        $this->messageBus->dispatch(new UpdateOnlineVenue(OnlineVenueScene::ORGANIZATION, OnlineVenueScene::SLUG, 'Maple Leaf'));
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Arthur Anonymous'));
        // Case and spaces do not matter
        self::assertTrue($this->checkIn(name: 'Arthur Anonymous', passcode: 'MAPLELEAF')->isIn());

        self::assertSame(0, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE status <> 'admitted'"));
    }

    public function testAnEventOutsideTheWindowIsNotOneToCheckInTo(): void
    {
        $this->database->executeStatement(
            'UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '5 hours' WHERE id = :id",
            ['id' => OnlineVenueScene::SOLO],
        );

        self::assertSame(VenueCheckInRefusal::NotNow, $this->refusal(name: 'Arthur Anonymous'));
    }

    public function testASignedInPlayerOnTheListIsInWithOneTapAndAnUnlistedOneJoinsAsThemselves(): void
    {
        // PLAYER_REGULAR is Olivia's account
        $olivia = $this->checkIn(playerId: PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($olivia->isIn());
        self::assertSame(self::OLIVIA, $olivia->participantId);
        self::assertFalse($olivia->guestRow);
        self::assertNotNull($this->participant(self::OLIVIA)['checked_in_at']);

        // Not on the list, the join link off: a host
        self::assertFalse($this->checkIn(playerId: PlayerFixture::PLAYER_WITH_STRIPE)->isIn());
        // Asking again is the same request
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM online_check_in_request WHERE player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]));

        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $joined = $this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN);
        self::assertTrue($joined->isIn());
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->participant((string) $joined->participantId)['player_id']);
    }

    public function testASignedInPlayerWhoseNameIsOnTheListUnlinkedNeedsAHost(): void
    {
        OnlineVenueScene::addParticipant($this->database, PlayerFixture::PLAYER_WITH_FAVORITES_NAME);
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        $outcome = $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($outcome->isIn());

        // The host's yes links the player to that row
        $candidate = $this->database->fetchOne('SELECT participant_id FROM online_check_in_request WHERE id = :id', ['id' => $outcome->checkInId]);
        self::assertIsString($candidate);
        $this->answer($outcome->checkInId, true, $candidate);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->participant($candidate)['player_id']);
        self::assertNotNull($this->participant($candidate)['online_link_confirmed_at']);
    }

    public function testAHostLetsAWaitingGuestInAsTheParticipantOrAsSomebodyNew(): void
    {
        $twin = OnlineVenueScene::addParticipant($this->database, 'Pat Twin');
        OnlineVenueScene::addParticipant($this->database, 'Pat Twin');
        $outcome = $this->checkIn(name: 'Pat Twin');

        $answer = $this->answer($outcome->checkInId, true, $twin);
        self::assertSame($twin, $answer->participantId);
        self::assertNotNull($this->participant($twin)['online_token']);
        self::assertNotNull($this->participant($twin)['checked_in_at']);
        self::assertSame('accepted', $this->statusOf($outcome->checkInId));

        // Answered: a second host's answer changes nothing
        self::assertSame(VenueAnswerRefusal::NotPending, $this->answerRefusal($outcome->checkInId, false, null));

        // Somebody new, while the join link is off: a row of their own, entered in the solo round
        $newcomer = $this->checkIn(name: 'Quinn Newcomer');
        $new = $this->answer($newcomer->checkInId, true, null);
        $row = $this->participant((string) $new->participantId);
        self::assertSame('Quinn Newcomer', $row['name']);
        self::assertSame('manual', $row['source']);
        self::assertNotNull($row['online_token']);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id', ['id' => $new->participantId]));
    }

    public function testAHostSaysNoAndTheNameNeedsAHostAfterwards(): void
    {
        $outcome = $this->checkIn(name: 'Arthur',);
        $this->database->executeStatement('UPDATE online_check_in_request SET participant_id = :p WHERE id = :id', ['p' => self::ARTHUR, 'id' => $outcome->checkInId]);
        $this->answer($outcome->checkInId, false, null);

        self::assertSame('declined', $this->statusOf($outcome->checkInId));
        self::assertFalse($this->checkIn(name: 'Arthur Anonymous')->isIn());
    }

    public function testASubstituteTakesTheOriginalsPlaceAndTheOriginalKeepsTheirAccount(): void
    {
        $outcome = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Arthur Anonymous');
        self::assertFalse($outcome->isIn());
        self::assertSame(self::ARTHUR, $this->database->fetchOne('SELECT replaces_id FROM online_check_in_request WHERE id = :id', ['id' => $outcome->checkInId]));

        $answer = $this->answer($outcome->checkInId, true, null);
        self::assertSame([OnlineRoundsFixture::TOKEN_ANONYMOUS], $answer->replacedTokens);

        $substitute = $this->participant((string) $answer->participantId);
        self::assertSame('Sam Stand-in', $substitute['name']);
        self::assertNotNull($substitute['online_token']);
        // The entry is the substitute's now - the same row
        self::assertSame($answer->participantId, $this->database->fetchOne('SELECT participant_id FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]));

        $original = $this->participant(self::ARTHUR);
        self::assertNull($original['deleted_at']);
        self::assertNotSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $original['online_token']);
        self::assertIsString($original['online_token']);
        self::assertTrue(OnlineToken::looksValid($original['online_token']));
    }

    public function testASubstituteForSomebodyWithAnAccountLeavesThemLinked(): void
    {
        // Olivia has a phone record in the round: nothing to hand over
        $outcome = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Olivia Online');
        self::assertSame(VenueAnswerRefusal::NothingToHandOver, $this->answerRefusal($outcome->checkInId, true, null));

        $this->database->executeStatement('DELETE FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $answer = $this->answer($outcome->checkInId, true, self::OLIVIA);

        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->participant(self::OLIVIA)['player_id']);
        self::assertNotSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->participant(self::OLIVIA)['online_token']);
        self::assertNull($this->participant((string) $answer->participantId)['player_id']);
    }

    public function testATakenBackCheckInGetsANewLinkAndTheNameNeedsAHost(): void
    {
        $outcome = $this->checkIn(name: 'Arthur Anonymous');
        self::assertTrue($outcome->isIn());

        $replaced = $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, self::ARTHUR, PlayerFixture::PLAYER_WITH_STRIPE))->last(HandledStamp::class)?->getResult();

        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $replaced);
        $row = $this->participant(self::ARTHUR);
        self::assertNull($row['checked_in_at']);
        self::assertNotSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $row['online_token']);
        self::assertSame('taken_back', $this->statusOf($outcome->checkInId));

        // The same name again: a host
        self::assertFalse($this->checkIn(name: 'Arthur Anonymous')->isIn());

        // A check-in made another way (the organiser's sheet) is recorded as taken back too
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM online_check_in_request WHERE participant_id = :p AND status = 'taken_back'", ['p' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]));
    }

    public function testATakenBackPlayerHasNoWayBackToTheNewLinkWithoutAHost(): void
    {
        // The host's yes linked the player to an unlinked row - taking it back undoes that link
        $row = OnlineVenueScene::addParticipant($this->database, PlayerFixture::PLAYER_WITH_FAVORITES_NAME);
        $request = $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->answer($request->checkInId, true, $row);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->participant($row)['player_id']);

        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, $row, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertNull($this->participant($row)['player_id']);
        self::assertNull($this->participant($row)['online_link_confirmed_at']);
        self::assertSame('taken_back', $this->statusOf($request->checkInId));

        $again = $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($again->isIn());
        self::assertNull($again->onlineToken);
        self::assertSame('pending', $this->statusOf($again->checkInId));

        // A link the participant had before stays - but their account alone no longer lets anybody in as them
        $olivia = $this->checkIn(playerId: PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($olivia->isIn());
        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, self::OLIVIA, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->participant(self::OLIVIA)['player_id']);
        // Not confirmed any more: the event page stops handing her the new link (GetEventAttendance)
        self::assertNull($this->participant(self::OLIVIA)['online_link_confirmed_at']);

        $oliviaAgain = $this->checkIn(playerId: PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($oliviaAgain->isIn());

        // Until a host lets them in again: then one tap works as before
        $this->answer($oliviaAgain->checkInId, true, self::OLIVIA);
        self::assertTrue($this->checkIn(playerId: PlayerFixture::PLAYER_REGULAR)->isIn());
    }

    public function testASubstituteWithNothingToTakeOverMayStillComeInAsANewPerson(): void
    {
        // Olivia's phone already joined the round: nothing to hand over - the host lets the stand-in in as somebody new
        $outcome = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Olivia Online');
        self::assertSame(VenueAnswerRefusal::NothingToHandOver, $this->answerRefusal($outcome->checkInId, true, null));

        $answer = $this->answer($outcome->checkInId, true, null, asNewPerson: true);
        $row = $this->participant((string) $answer->participantId);
        self::assertSame('Sam Stand-in', $row['name']);
        self::assertSame('manual', $row['source']);
        self::assertSame([], $answer->replacedTokens);
        self::assertNull($this->database->fetchOne('SELECT replaces_id FROM online_check_in_request WHERE id = :id', ['id' => $outcome->checkInId]));
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->participant(self::OLIVIA)['online_token']);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => $answer->participantId, 'round' => OnlineVenueScene::SOLO]));

        // Instead of a name nobody has: the same way in
        $unknown = $this->checkIn(name: 'Tess Stand-in', insteadOf: 'Nobody Known');
        self::assertNotNull($this->answer($unknown->checkInId, true, null, asNewPerson: true)->participantId);
    }

    public function testAWithdrawnCheckInLeavesTheHostsQueue(): void
    {
        $waitToken = OnlineToken::generate();
        $outcome = $this->messageBus->dispatch(new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: OnlineVenueScene::PASSCODE,
            playerId: null,
            typedName: 'Quinn Newcomer',
            insteadOfName: null,
            waitToken: $waitToken,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        // Another event's id changes nothing
        $this->messageBus->dispatch(new WithdrawVenueCheckIn(CompetitionFixture::COMPETITION_WJPC_2024, $waitToken));
        self::assertSame('pending', $this->statusOf($outcome->checkInId));

        $this->messageBus->dispatch(new WithdrawVenueCheckIn(OnlineVenueScene::COMPETITION, $waitToken));
        self::assertSame('withdrawn', $this->statusOf($outcome->checkInId));
        self::assertSame(VenueAnswerRefusal::NotPending, $this->answerRefusal($outcome->checkInId, true, null));
    }

    private function checkIn(null|string $name = null, null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|string $insteadOf = null): VenueCheckInOutcome
    {
        $outcome = $this->messageBus->dispatch($this->message($name, $playerId, $passcode, $insteadOf))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        return $outcome;
    }

    private function refusal(string $name, string $passcode = OnlineVenueScene::PASSCODE): null|VenueCheckInRefusal
    {
        try {
            $this->messageBus->dispatch($this->message($name, null, $passcode, null));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueCheckInRefused ? $previous->refusal : null;
        }

        return null;
    }

    private function message(null|string $name, null|string $playerId, string $passcode, null|string $insteadOf): CheckInToVenue
    {
        return new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: $passcode,
            playerId: $playerId,
            typedName: $name,
            insteadOfName: $insteadOf,
            waitToken: OnlineToken::generate(),
        );
    }

    private function answer(string $requestId, bool $accept, null|string $participantId, bool $asNewPerson = false): VenueCheckInAnswer
    {
        $answer = $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $requestId, PlayerFixture::PLAYER_WITH_STRIPE, $accept, $participantId, $asNewPerson))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInAnswer::class, $answer);

        return $answer;
    }

    private function answerRefusal(string $requestId, bool $accept, null|string $participantId): null|VenueAnswerRefusal
    {
        try {
            $this->answer($requestId, $accept, $participantId);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueAnswerRefused ? $previous->refusal : null;
        }

        return null;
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

    /**
     * @param array<string, mixed> $parameters
     */
    private function text(string $sql, array $parameters = []): string
    {
        $value = $this->database->fetchOne($sql, $parameters);
        self::assertIsString($value);

        return $value;
    }

    private function statusOf(string $checkInId): string
    {
        return $this->text('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $checkInId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function participant(string $id): array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM competition_participant WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }
}
