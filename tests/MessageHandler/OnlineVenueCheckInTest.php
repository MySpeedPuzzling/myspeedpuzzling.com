<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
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
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Results\VenueCheckInOutcome;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use SpeedPuzzling\Web\Value\VenueDoorSignedIn;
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
 * withdrawn check-in, an account link nobody confirmed (a name merely picked from the list), the rounds a substitute takes
 * over (one, both, one that started while the host was deciding, a substitute with a place of their own), and a taken-back one (a link the yes made is undone, any linked player's next tap needs a
 * host). The same form sent twice (the same outcome, and nobody else's), a new person of a name somebody has already, and
 * the page of who gave a round away.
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

    public function testTheSameFormSentTwiceGetsTheSameOutcome(): void
    {
        // In: the second request finds the name used - and still the first one's link, not a host's queue
        $key = OnlineToken::generate();
        $first = $this->checkIn(name: 'Arthur Anonymous', formKey: $key);
        $second = $this->checkIn(name: '  Arthur   Anonymous ', formKey: $key, repeatOnly: true);
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $first->onlineToken);
        self::assertSame($first->onlineToken, $second->onlineToken);
        self::assertSame($first->checkInId, $second->checkInId);
        self::assertTrue($second->guestRow);

        // Waiting for a host: the same request, and the same once a host said yes
        $key = OnlineToken::generate();
        $first = $this->checkIn(name: 'Olivia Online', formKey: $key);
        $second = $this->checkIn(name: 'Olivia Online', formKey: $key);
        self::assertFalse($first->isIn());
        self::assertSame($first->checkInId, $second->checkInId);
        self::assertSame($first->waitToken, $second->waitToken);
        $this->answer($first->checkInId, true, null, asNewPerson: true, shownName: 'Olivia Online (Leeds)');
        self::assertSame($first->waitToken, $this->checkIn(name: 'Olivia Online', formKey: $key)->waitToken);

        // A substitution
        $key = OnlineToken::generate();
        $first = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Nora Notoken', formKey: $key);
        self::assertSame($first->checkInId, $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Nora Notoken', formKey: $key)->checkInId);

        self::assertSame(3, $this->number('SELECT COUNT(*) FROM online_check_in_request'));
    }

    public function testTheSameFormIsNoKeyToAnybodyElsesCheckIn(): void
    {
        $key = OnlineToken::generate();
        $this->checkIn(name: 'Arthur Anonymous', formKey: $key);

        // A wrong passcode never gets that far
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal('Arthur Anonymous', passcode: 'wrong one', formKey: $key, repeatOnly: true));
        // Another name is another check-in, with a secret of its own
        self::assertSame(VenueCheckInRefusal::Expired, $this->refusal('Olivia Online', formKey: $key, repeatOnly: true));
        $other = $this->checkIn(name: 'Olivia Online', formKey: $key);
        self::assertFalse($other->isIn());
        self::assertNotSame($key, $other->waitToken);
        // So is a substitution, and a signed-in player's tap
        self::assertNull($this->checkIn(name: 'Arthur Anonymous', insteadOf: 'Nora Notoken', formKey: $key)->onlineToken);
        self::assertNotSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->checkIn(playerId: PlayerFixture::PLAYER_REGULAR, formKey: $key)->onlineToken);

        // Only while it is fresh
        $this->database->executeStatement('UPDATE online_check_in_request SET created_at = ' . TestClock::SQL_NOW . " - INTERVAL '6 minutes' WHERE wait_token = :key", ['key' => $key]);
        // Stale: not the first check-in's outcome again but a check-in of its own - and as Arthur's name already waits (the
        // substitution above, under its own secret) a browser without that request's cookie gets no second one
        self::assertSame(VenueCheckInRefusal::NameWaiting, $this->refusal('Arthur Anonymous', formKey: $key));
    }

    public function testAFormSentAgainAfterATakeBackOrANewLinkHandsOutNothing(): void
    {
        $key = OnlineToken::generate();
        $this->checkIn(name: 'Arthur Anonymous', formKey: $key);
        $this->database->executeStatement('UPDATE competition_participant SET online_token_created_at = ' . TestClock::SQL_NOW . " + INTERVAL '1 second' WHERE id = :id", ['id' => self::ARTHUR]);
        self::assertSame(VenueCheckInRefusal::Expired, $this->refusal('Arthur Anonymous', formKey: $key, repeatOnly: true));

        $this->takeBack(self::ARTHUR);
        self::assertSame(VenueCheckInRefusal::Expired, $this->refusal('Arthur Anonymous', formKey: $key, repeatOnly: true));
        self::assertFalse($this->checkIn(name: 'Arthur Anonymous', formKey: $key)->isIn());
    }

    public function testANewPersonNeverGetsANameSomebodyHasAlready(): void
    {
        $outcome = $this->checkIn(name: 'Olivia Online');
        // As typed, also the other way round, and with nothing added
        self::assertSame(VenueAnswerRefusal::NameTaken, $this->answerRefusal($outcome->checkInId, true, null));
        self::assertSame(VenueAnswerRefusal::NameTaken, $this->answerRefusal($outcome->checkInId, true, null, shownName: 'Online  olivia'));
        self::assertSame(VenueAnswerRefusal::NameTooLong, $this->answerRefusal($outcome->checkInId, true, null, shownName: str_repeat('x', 256)));
        self::assertSame('pending', $this->statusOf($outcome->checkInId));

        $answer = $this->answer($outcome->checkInId, true, null, asNewPerson: true, shownName: ' Olivia Online,  Leeds ');
        self::assertSame('Olivia Online, Leeds', $this->participant((string) $answer->participantId)['name']);

        // A substitute who becomes a new person the same
        $substitute = $this->checkIn(name: 'Olivia Online', insteadOf: 'Arthur Anonymous');
        self::assertSame(VenueAnswerRefusal::NameTaken, $this->answerRefusal($substitute->checkInId, true, null));
        self::assertSame([OnlineVenueScene::SOLO], $this->roundsOf(self::ARTHUR));
        $answer = $this->answer($substitute->checkInId, true, null, shownName: 'Olivia Online, York');
        self::assertSame('Olivia Online, York', $this->participant((string) $answer->participantId)['name']);
    }

    public function testWhoGaveTheFirstRoundAwayReadsWhichOneIsTheirs(): void
    {
        $second = OnlineVenueScene::addSecondRound($this->database, $this->messageBus, [self::ARTHUR]);
        $access = self::getContainer()->get(OnlineAccess::class);
        self::assertSame(OnlineVenueScene::SOLO, self::roundOf($access->forToken(OnlineRoundsFixture::TOKEN_ANONYMOUS)));

        $outcome = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Arthur Anonymous');
        $answer = $this->answer($outcome->checkInId, true, null);
        // Their link stays, what the phones' heartbeat remembers of it does not
        self::assertSame([], $answer->replacedTokens);
        self::assertSame([OnlineRoundsFixture::TOKEN_ANONYMOUS], $answer->changedTokens);

        $context = $access->forToken(OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertSame($second, self::roundOf($context));
        self::assertNotNull($context->entry);

        // Also while the round they gave away runs
        OnlineVenueScene::start($this->database, OnlineVenueScene::SOLO);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame($second, self::roundOf($access->forToken(OnlineRoundsFixture::TOKEN_ANONYMOUS)));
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
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());

        // The join link is off: the round takes nobody by link - a host decides
        $waiting = $this->checkIn(name: 'Quinn Newcomer');
        self::assertFalse($waiting->isIn());
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Quinn Newcomer'"));

        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));

        // The Balanced door (the default): a name the list does not have waits for a host, join link or not
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::balanced());
        $asked = $this->checkIn(name: 'Rowan Newcomer');
        self::assertFalse($asked->isIn());
        self::assertSame('pending', $this->statusOf($asked->checkInId));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM competition_participant WHERE name = 'Rowan Newcomer'"));
        $this->database->executeStatement('DELETE FROM online_check_in_request');

        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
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
        // Signed-in people not on the list "wait for me": a host decides, join link or not
        OnlineVenueScene::door($this->messageBus, self::balancedThatWaits());
        self::assertFalse($this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN)->isIn());
        $this->database->executeStatement('DELETE FROM online_check_in_request WHERE player_id = :player', ['player' => PlayerFixture::PLAYER_ADMIN]);

        // The Balanced door itself: signed-in people pick their name or join - nobody of theirs on the list, in at once
        // (OnlineVenueSignedInDoorTest has the whole switch)
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::balanced());
        $joined = $this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN);
        self::assertTrue($joined->isIn());
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->participant((string) $joined->participantId)['player_id']);
    }

    public function testASignedInPlayerWhoseNameIsOnTheListUnlinkedNeedsAHost(): void
    {
        OnlineVenueScene::addParticipant($this->database, PlayerFixture::PLAYER_WITH_FAVORITES_NAME);
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        // At a door whose signed-in people wait for a host (pick their name: OnlineVenueSignedInDoorTest)
        OnlineVenueScene::door($this->messageBus, self::balancedThatWaits());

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

        self::assertSame([OnlineRoundsFixture::TOKEN_ANONYMOUS], $replaced);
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
        OnlineVenueScene::door($this->messageBus, self::balancedThatWaits());
        $request = $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->answer($request->checkInId, true, $row);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->participant($row)['player_id']);

        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, $row, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertNull($this->participant($row)['player_id']);
        self::assertNull($this->participant($row)['online_link_confirmed_at']);
        self::assertSame('taken_back', $this->statusOf($request->checkInId));

        // Also where signed-in people pick their name: no "Is this you?", no new place - a host
        OnlineVenueScene::door($this->messageBus, VenueDoorPolicy::balanced());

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

        $this->resetHub();
        $answer = $this->answer($outcome->checkInId, true, null, asNewPerson: true);
        $row = $this->participant((string) $answer->participantId);
        self::assertSame('Sam Stand-in', $row['name']);
        // Somebody new in the round: its live board is told after the commit (venue-parts.md §2)
        self::assertContains(['type' => 'online.board', 'roundId' => OnlineVenueScene::SOLO], $this->liveSignals('online.board'));
        self::assertSame([['type' => 'online.venue', 'roundId' => OnlineVenueScene::SOLO]], $this->liveSignals('online.venue'));
        self::assertSame('manual', $row['source']);
        self::assertSame([], $answer->replacedTokens);
        self::assertNull($this->database->fetchOne('SELECT replaces_id FROM online_check_in_request WHERE id = :id', ['id' => $outcome->checkInId]));
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $this->participant(self::OLIVIA)['online_token']);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => $answer->participantId, 'round' => OnlineVenueScene::SOLO]));

        // Instead of a name nobody has: the same way in
        $unknown = $this->checkIn(name: 'Tess Stand-in', insteadOf: 'Nobody Known');
        self::assertNotNull($this->answer($unknown->checkInId, true, null, asNewPerson: true)->participantId);
    }

    public function testANameTheyOnlyPickedFromTheListNeverHandsOutItsLink(): void
    {
        // "This is me" on an unlinked name, with nobody's yes - anybody can do that while the claims are open
        $victim = OnlineVenueScene::addParticipant($this->database, 'Vera Victim');
        $this->database->executeStatement("UPDATE competition_participant SET online_token = 'VictimsOwnTestCupLink1', online_token_created_at = " . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $victim]);
        OnlineVenueScene::link($this->database, $victim, PlayerFixture::PLAYER_ADMIN, ParticipantLinkMethod::Claim);

        $outcome = $this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN);
        self::assertFalse($outcome->isIn());
        self::assertNull($outcome->onlineToken);
        self::assertSame('pending', $this->statusOf($outcome->checkInId));
        self::assertNull($this->participant($victim)['checked_in_at']);
        self::assertNull($this->participant($victim)['online_link_confirmed_at']);

        // A host who knows them says yes - from then on one tap is enough
        $this->answer($outcome->checkInId, true, $victim);
        self::assertNotNull($this->participant($victim)['online_link_confirmed_at']);
        self::assertTrue($this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN)->isIn());

        // A link the organiser made is a proof
        $listed = OnlineVenueScene::addParticipant($this->database, 'Lena Listed');
        OnlineVenueScene::link($this->database, $listed, PlayerFixture::PLAYER_WITH_STRIPE, ParticipantLinkMethod::Organiser);
        self::assertSame($listed, $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_STRIPE)->participantId);
    }

    public function testTakingACheckInBackUnlinksTheAccountThatCameAfterIt(): void
    {
        // Somebody gets in by Arthur's name and then signs in on the competition page
        self::assertTrue($this->checkIn(name: 'Arthur Anonymous')->isIn());
        OnlineVenueScene::link($this->database, self::ARTHUR, PlayerFixture::PLAYER_ADMIN, ParticipantLinkMethod::OnlineLink, TestClock::SQL_NOW . " + INTERVAL '5 minutes'");

        $this->takeBack(self::ARTHUR);
        self::assertNull($this->participant(self::ARTHUR)['player_id']);

        // Checked in on the organiser's sheet, linked after that: the same
        $nora = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $nora]);
        OnlineVenueScene::link($this->database, $nora, PlayerFixture::PLAYER_ADMIN, ParticipantLinkMethod::Claim, TestClock::SQL_NOW . " + INTERVAL '5 minutes'");
        $this->takeBack($nora);
        self::assertNull($this->participant($nora)['player_id']);

        // An account linked before the check-in is not the impostor's
        OnlineVenueScene::link($this->database, $nora, PlayerFixture::PLAYER_WITH_STRIPE, ParticipantLinkMethod::Organiser, TestClock::SQL_NOW . " - INTERVAL '1 day'");
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $nora]);
        $this->database->executeStatement('DELETE FROM online_check_in_request');
        $this->takeBack($nora);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->participant($nora)['player_id']);
    }

    public function testARowTheCheckInMadeForAPlayerStaysTheirsWhenItIsTakenBack(): void
    {
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
        $this->messageBus->dispatch(new EnableOnlineJoin(OnlineVenueScene::COMPETITION));
        $joined = $this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN);
        self::assertTrue($joined->isIn());

        $this->takeBack((string) $joined->participantId);
        // Unlinked it would be a free name on the list - theirs it waits for a host
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->participant((string) $joined->participantId)['player_id']);
        self::assertFalse($this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN)->isIn());
    }

    public function testASubstituteWithAPlaceOfTheirOwnKeepsItAndItsLink(): void
    {
        $own = OnlineVenueScene::addParticipant($this->database, 'Lena Listed');
        OnlineVenueScene::link($this->database, $own, PlayerFixture::PLAYER_WITH_STRIPE, ParticipantLinkMethod::Organiser, TestClock::SQL_NOW . " - INTERVAL '1 day'");
        $second = OnlineVenueScene::addSecondRound($this->database, $this->messageBus, [self::ARTHUR]);
        $this->database->executeStatement("UPDATE competition_participant SET online_token = 'SubstitutesOwnTestLink' WHERE id = :id", ['id' => $own]);

        $outcome = $this->checkIn(playerId: PlayerFixture::PLAYER_WITH_STRIPE, insteadOf: 'Arthur Anonymous');
        // They are in the first round themselves: only the second one can be handed over
        self::assertSame(VenueAnswerRefusal::NothingToHandOver, $this->answerRefusal($outcome->checkInId, true, null));
        $answer = $this->answer($outcome->checkInId, true, null, rounds: [OnlineVenueScene::SOLO, $second]);

        self::assertSame($own, $answer->participantId);
        self::assertTrue($answer->someRoundsStayed);
        self::assertSame([], $answer->replacedTokens);
        $row = $this->participant($own);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $row['player_id']);
        self::assertSame('SubstitutesOwnTestLink', $row['online_token']);
        self::assertNull($row['deleted_at']);
        self::assertSame([OnlineVenueScene::SOLO, $second], $this->roundsOf($own));
        self::assertSame([OnlineVenueScene::SOLO], $this->roundsOf(self::ARTHUR));
        self::assertFalse((bool) $this->database->fetchOne('SELECT created_participant FROM online_check_in_request WHERE id = :id', ['id' => $outcome->checkInId]));
    }

    public function testANameASubstituteMerelyPickedIsNotTheirOwnPlace(): void
    {
        $victim = OnlineVenueScene::addParticipant($this->database, 'Vera Victim');
        $this->database->executeStatement("UPDATE competition_participant SET online_token = 'VictimsOwnTestCupLink1' WHERE id = :id", ['id' => $victim]);
        OnlineVenueScene::link($this->database, $victim, PlayerFixture::PLAYER_ADMIN, ParticipantLinkMethod::Claim);

        $outcome = $this->checkIn(playerId: PlayerFixture::PLAYER_ADMIN, insteadOf: 'Arthur Anonymous');
        $answer = $this->answer($outcome->checkInId, true, null);

        // A row of their own - the picked name is free again, with its link and its round
        self::assertNotSame($victim, $answer->participantId);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->participant((string) $answer->participantId)['player_id']);
        self::assertNull($this->participant($victim)['player_id']);
        self::assertSame('VictimsOwnTestCupLink1', $this->participant($victim)['online_token']);
        self::assertSame([OnlineVenueScene::SOLO], $this->roundsOf($victim));
    }

    public function testASubstituteTakesOverOnlyTheRoundsTheHostTicked(): void
    {
        $second = OnlineVenueScene::addSecondRound($this->database, $this->messageBus, [self::ARTHUR]);
        $outcome = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Arthur Anonymous');
        self::assertSame(VenueAnswerRefusal::NoRoundChosen, $this->answerRefusal($outcome->checkInId, true, null, rounds: []));

        $answer = $this->answer($outcome->checkInId, true, null, rounds: [OnlineVenueScene::SOLO]);

        self::assertSame([OnlineVenueScene::SOLO], $this->roundsOf((string) $answer->participantId));
        // Arthur still plays the second round: the same personal link
        self::assertSame([$second], $this->roundsOf(self::ARTHUR));
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->participant(self::ARTHUR)['online_token']);
        self::assertSame([], $answer->replacedTokens);
        self::assertFalse($answer->someRoundsStayed);
    }

    public function testASubstituteForBothRoundsLeavesTheOriginalNoLink(): void
    {
        $second = OnlineVenueScene::addSecondRound($this->database, $this->messageBus, [self::ARTHUR]);
        $outcome = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Arthur Anonymous');
        $answer = $this->answer($outcome->checkInId, true, null, rounds: [$second, OnlineVenueScene::SOLO]);

        self::assertSame([OnlineVenueScene::SOLO, $second], $this->roundsOf((string) $answer->participantId));
        self::assertSame([], $this->roundsOf(self::ARTHUR));
        self::assertSame([OnlineRoundsFixture::TOKEN_ANONYMOUS], $answer->replacedTokens);
        self::assertNotSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->participant(self::ARTHUR)['online_token']);
    }

    public function testAGuestReplacedInEveryRoundNeedsAHostAlthoughTheirNameWasNeverUsed(): void
    {
        $tina = OnlineVenueScene::addParticipant($this->database, 'Tina Third');
        $this->answer($this->checkIn(name: 'Sam Stand-in', insteadOf: 'Tina Third')->checkInId, true, null);
        self::assertSame([], $this->roundsOf($tina));

        // Her name alone would open a page without a round
        $outcome = $this->checkIn(name: 'Tina Third');
        self::assertNull($outcome->onlineToken);
        self::assertSame('pending', $this->statusOf($outcome->checkInId));

        $answer = $this->answer($outcome->checkInId, true, $tina);
        self::assertSame('Tina Third', $answer->name);
        self::assertSame([OnlineVenueScene::SOLO], $this->roundsOf($tina));
    }

    public function testARoundThatStartedOrGotAResultWhileTheHostWasDecidingStaysWithTheOriginal(): void
    {
        $second = OnlineVenueScene::addSecondRound($this->database, $this->messageBus, [self::ARTHUR]);
        $outcome = $this->checkIn(name: 'Sam Stand-in', insteadOf: 'Arthur Anonymous');
        OnlineVenueScene::start($this->database, OnlineVenueScene::SOLO);

        $answer = $this->answer($outcome->checkInId, true, null, rounds: [OnlineVenueScene::SOLO, $second]);
        self::assertTrue($answer->someRoundsStayed);
        self::assertSame([$second], $this->roundsOf((string) $answer->participantId));
        // Arthur is in the middle of the first round: the page in front of them keeps working
        self::assertSame([OnlineVenueScene::SOLO], $this->roundsOf(self::ARTHUR));
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->participant(self::ARTHUR)['online_token']);

        // A result entered meanwhile: nothing of it moves
        $third = OnlineVenueScene::addParticipant($this->database, 'Tina Third');
        $this->database->executeStatement('UPDATE competition_participant_round SET round_id = :round, result_seconds = 3000 WHERE participant_id = :id', ['round' => $second, 'id' => $third]);
        $late = $this->checkIn(name: 'Nick Nearby', insteadOf: 'Tina Third');
        self::assertSame(VenueAnswerRefusal::NothingToHandOver, $this->answerRefusal($late->checkInId, true, null, rounds: [$second]));
        self::assertSame([$second], $this->roundsOf($third));
    }

    public function testThePasscodeIsReadAgainUnderTheLock(): void
    {
        // Loaded before the check-in waited for its turn - and changed, or closed, meanwhile
        self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId)->passcodeMatches(OnlineVenueScene::PASSCODE);
        $this->database->executeStatement("UPDATE online_venue SET passcode = 'Maple Leaf' WHERE id = :id", ['id' => $this->venueId]);
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Arthur Anonymous'));

        self::getContainer()->get(OnlineVenueRepository::class)->get($this->venueId);
        $this->database->executeStatement('UPDATE online_venue SET passcode = :passcode, is_open = false WHERE id = :id', ['passcode' => OnlineVenueScene::PASSCODE, 'id' => $this->venueId]);
        self::assertSame(VenueCheckInRefusal::Door, $this->refusal(name: 'Arthur Anonymous'));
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

    private function checkIn(null|string $name = null, null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|string $insteadOf = null, null|string $formKey = null, bool $repeatOnly = false): VenueCheckInOutcome
    {
        $outcome = $this->messageBus->dispatch($this->message($name, $playerId, $passcode, $insteadOf, $formKey, $repeatOnly))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInOutcome::class, $outcome);

        return $outcome;
    }

    private function refusal(string $name, string $passcode = OnlineVenueScene::PASSCODE, null|string $formKey = null, bool $repeatOnly = false): null|VenueCheckInRefusal
    {
        try {
            $this->messageBus->dispatch($this->message($name, null, $passcode, null, $formKey, $repeatOnly));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            return $previous instanceof VenueCheckInRefused ? $previous->refusal : null;
        }

        return null;
    }

    private function message(null|string $name, null|string $playerId, string $passcode, null|string $insteadOf, null|string $formKey = null, bool $repeatOnly = false): CheckInToVenue
    {
        return new CheckInToVenue(
            checkInId: Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: OnlineVenueScene::COMPETITION,
            passcode: $passcode,
            playerId: $playerId,
            typedName: $name,
            insteadOfName: $insteadOf,
            waitToken: $formKey ?? OnlineToken::generate(),
            repeatOnly: $repeatOnly,
        );
    }

    /**
     * @param list<string> $rounds what the host ticked for a substitute
     */
    private function answer(string $requestId, bool $accept, null|string $participantId, bool $asNewPerson = false, array $rounds = [OnlineVenueScene::SOLO], null|string $shownName = null): VenueCheckInAnswer
    {
        $answer = $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $requestId, PlayerFixture::PLAYER_WITH_STRIPE, $accept, $participantId, $asNewPerson, $rounds, $shownName))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(VenueCheckInAnswer::class, $answer);

        return $answer;
    }

    /**
     * @param list<string> $rounds
     */
    private function answerRefusal(string $requestId, bool $accept, null|string $participantId, array $rounds = [OnlineVenueScene::SOLO], null|string $shownName = null): null|VenueAnswerRefusal
    {
        try {
            $this->answer($requestId, $accept, $participantId, rounds: $rounds, shownName: $shownName);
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

    /**
     * @return list<string> the rounds the participant is entered in, by their start
     */
    private function roundsOf(string $participantId): array
    {
        /** @var list<string> $rounds */
        $rounds = $this->database->fetchFirstColumn(
            'SELECT cr.id FROM competition_participant_round cpr INNER JOIN competition_round cr ON cr.id = cpr.round_id WHERE cpr.participant_id = :id ORDER BY cr.starts_at',
            ['id' => $participantId],
        );

        return $rounds;
    }

    private static function roundOf(OnlineAccessContext $context): null|string
    {
        return $context->round?->id->toString();
    }

    private function takeBack(string $participantId): void
    {
        $this->messageBus->dispatch(new TakeBackVenueCheckIn(OnlineVenueScene::COMPETITION, $participantId, PlayerFixture::PLAYER_WITH_STRIPE));
    }

    private function statusOf(string $checkInId): string
    {
        return $this->text('SELECT status FROM online_check_in_request WHERE id = :id', ['id' => $checkInId]);
    }

    /**
     * Balanced, but signed-in people not on the list wait for a host (VenueDoorSignedIn::Wait) - the door these tests had
     * before the switch
     */
    private static function balancedThatWaits(): VenueDoorPolicy
    {
        $balanced = VenueDoorPolicy::balanced();

        return new VenueDoorPolicy($balanced->who, $balanced->passcode, $balanced->qrSkipsPasscode, $balanced->rememberDays, $balanced->accountRequired, VenueDoorSignedIn::Wait);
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

    /**
     * The data of the `online.board` / `online.people` signals published since the hub's last reset
     *
     * @return list<array<string, mixed>>
     */
    private function liveSignals(string $type): array
    {
        $hub = self::getContainer()->get(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class, $hub);
        $signals = [];

        foreach ($hub->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);

            if (is_array($data) && ($data['type'] ?? null) === $type) {
                /** @var array<string, mixed> $data */
                $signals[] = $data;
            }
        }

        return $signals;
    }

    private function resetHub(): void
    {
        $hub = self::getContainer()->get(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(\SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub::class, $hub);
        $hub->reset();
    }
}
