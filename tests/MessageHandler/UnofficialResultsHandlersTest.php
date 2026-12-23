<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Message\AddUnofficialResult;
use SpeedPuzzling\Web\Message\AnswerUnofficialResult;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\DeleteUnofficialResults;
use SpeedPuzzling\Web\Message\PruneUnofficialResults;
use SpeedPuzzling\Web\Message\RemoveUnofficialResult;
use SpeedPuzzling\Web\Message\SendUnofficialResult;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Query\GetUnofficialResultRounds;
use SpeedPuzzling\Web\Query\GetUnofficialRoundResults;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\UnofficialResultAnswer;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use SpeedPuzzling\Web\Value\VenueDoorPolicy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Unofficial results (docs/features/online-competitions/venue-parts.md §5 "Rules"): sending one through the venue (the
 * window from the round's end for its days, the passcode, one per person and round, nobody with a result, a change
 * until it is accepted), the hosts' Add / Accept / Refuse / Correct / Remove, the sender's notification, and that none
 * of it ever touches an official result.
 */
final class UnofficialResultsHandlersTest extends KernelTestCase
{
    private const string COMPETITION = OnlineVenueScene::COMPETITION;
    private const string ROUND = OnlineVenueScene::SOLO;

    private MessageBusInterface $bus;
    private Connection $database;
    private string $venueId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->venueId = OnlineVenueScene::build($this->database, $this->bus);
        UnofficialResultsScene::ended($this->database);
    }

    public function testAGuestSendsATimeThatWaitsForTheHostAndChangesItUntilItIsAccepted(): void
    {
        $officialBefore = $this->officialResults();

        self::assertNull($this->send(['  Zoe   Zed '], seconds: 3600, key: 'key-zoe'));
        $row = $this->onlyRow();
        self::assertSame('waiting', $row['status']);
        self::assertSame('sent', $row['source']);
        self::assertSame(['Zoe Zed'], json_decode($row['names'], true), 'trimmed, spaces collapsed');
        self::assertSame(3600, $row['seconds']);
        self::assertFalse($row['on_the_list'], 'a name nobody has on the list may send - marked for the host');
        self::assertNull($row['player_id']);
        self::assertSame(hash('sha256', 'unofficial-result:key-zoe'), $row['sender_key_hash'], 'only the hash of the browser\'s key is stored');

        // The same browser sends again: the same row changes
        self::assertNull($this->send(['Zoe Zed'], seconds: 3500, key: 'key-zoe'));
        self::assertSame(3500, $this->onlyRow()['seconds']);

        // Another browser under the same name: one per person
        self::assertSame(UnofficialResultRefusal::AlreadySent, $this->send(['zoe zed'], seconds: 3000, key: 'key-other'));

        $this->bus->dispatch(new AnswerUnofficialResult($row['id'], self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Accept));
        self::assertSame('accepted', $this->onlyRow()['status']);
        self::assertSame(UnofficialResultRefusal::AlreadyAccepted, $this->send(['Zoe Zed'], seconds: 3300, key: 'key-zoe'));
        self::assertSame(3500, $this->onlyRow()['seconds']);

        self::assertSame($officialBefore, $this->officialResults(), 'An unofficial result never becomes an official one.');
    }

    public function testNothingIsTakenOutsideTheWindowOrWithoutThePasscode(): void
    {
        self::assertSame(UnofficialResultRefusal::Door, $this->send(['Zoe Zed'], passcode: 'wrong'));

        // Before the round's end: nothing is offered and nothing is said about the round
        OnlineVenueScene::start($this->database, self::ROUND);
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_stopped_at = NULL WHERE id = :id', ['id' => self::ROUND]);
        self::assertSame(UnofficialResultRefusal::Closed, $this->send(['Zoe Zed']));
        self::assertSame([], $this->openRounds());

        // After the days for sending in
        UnofficialResultsScene::ended($this->database);
        self::assertSame([self::ROUND], $this->openRounds(), 'open again once it ended');
        $this->database->executeStatement('UPDATE online_round SET unofficial_days = 1 WHERE round_id = :round', ['round' => self::ROUND]);
        self::assertSame(UnofficialResultRefusal::Closed, $this->send(['Zoe Zed']));
        self::assertSame([], $this->openRounds());

        // 0 = off, set in the round's Online timing settings
        $this->bus->dispatch($this->settings(0));
        self::assertSame(0, $this->number('SELECT unofficial_days FROM online_round WHERE round_id = :round', ['round' => self::ROUND]));
        $this->bus->dispatch($this->settings(14));
        self::assertCount(1, $this->openRounds());

        self::assertSame(0, $this->rowCount());
    }

    public function testADoorForAccountsOnlyTakesNoTimeFromAGuest(): void
    {
        OnlineVenueScene::door($this->bus, VenueDoorPolicy::mostSecure());

        self::assertSame(UnofficialResultRefusal::AccountRequired, $this->send(['Zoe Zed']));
        self::assertSame(0, $this->rowCount());

        // Guests welcome again: the same send is taken
        OnlineVenueScene::door($this->bus, VenueDoorPolicy::balanced());
        self::assertNull($this->send(['Zoe Zed']));
    }

    /**
     * Closing check-in stops only new arrivals (venue-parts.md §5 "As built: late times"): a late time follows its round's
     * "Allow late times" - the passcode and an accounts-only door still count
     */
    public function testAClosedCheckInStillTakesLateTimesAndTheRoundsSwitchDecides(): void
    {
        $this->bus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));

        self::assertSame(UnofficialResultRefusal::Door, $this->send(['Zoe Zed'], passcode: 'wrong'));
        self::assertNull($this->send(['Zoe Zed']));
        self::assertSame('waiting', $this->onlyRow()['status']);

        OnlineVenueScene::door($this->bus, VenueDoorPolicy::mostSecure());
        self::assertSame(UnofficialResultRefusal::AccountRequired, $this->send(['Yan Yew'], key: 'key-yan'));
        OnlineVenueScene::door($this->bus, VenueDoorPolicy::balanced());

        // "Allow late times" No = 0 days: nothing is taken, check-in open or not
        $this->bus->dispatch($this->settings(0));
        $whileClosed = $this->send(['Yan Yew'], key: 'key-yan-closed');
        $this->bus->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, true));
        $whileOpen = $this->send(['Yan Yew'], key: 'key-yan-open');
        self::assertSame(UnofficialResultRefusal::Closed, $whileClosed);
        self::assertSame(UnofficialResultRefusal::Closed, $whileOpen);
        self::assertSame(1, $this->rowCount());
    }

    public function testSomebodyWithAResultInTheRoundSendsNone(): void
    {
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 3000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::assertSame(UnofficialResultRefusal::HasResult, $this->send(['Arthur Anonymous']));

        // A signed-in player whose own participant has a result - under whatever name
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 2900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::assertSame(UnofficialResultRefusal::HasResult, $this->send(['Someone Else'], playerId: PlayerFixture::PLAYER_REGULAR));

        // Somebody on the list without a result may: linked to the one matching participant, on the list
        self::assertNull($this->send(['Nora Notoken']));
        self::assertTrue($this->onlyRow()['on_the_list']);
        self::assertSame(OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, $this->onlyRow()['participant_id']);

        self::assertSame(UnofficialResultRefusal::ResultMissing, $this->send(['Zoe Zed'], seconds: null));
        self::assertSame(UnofficialResultRefusal::ResultInvalid, $this->send(['Zoe Zed'], seconds: null, pieces: 3000), 'all pieces placed is a time, not an unfinished result');
        self::assertSame(UnofficialResultRefusal::TooManyNames, $this->send(['Zoe Zed', 'Her Friend']), 'a solo round takes one name');
    }

    public function testTheHostsAnswerAndTheSignedInSenderIsTold(): void
    {
        self::assertNull($this->send(['Ignored Name'], playerId: PlayerFixture::PLAYER_WITH_STRIPE, key: 'key-stripe'));
        $id = $this->onlyRow()['id'];
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->onlyRow()['player_id']);
        self::assertSame(0, $this->notifications('UnofficialResultRefused'));

        $this->bus->dispatch(new AnswerUnofficialResult($id, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Refuse));
        self::assertSame('refused', $this->onlyRow()['status']);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->onlyRow()['decided_by_id']);
        self::assertSame(1, $this->notifications('UnofficialResultRefused'));

        // Refused again: nothing new to tell
        $this->bus->dispatch(new AnswerUnofficialResult($id, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Refuse));
        self::assertSame(1, $this->notifications('UnofficialResultRefused'));

        // Corrected = accepted with the host's numbers
        $this->bus->dispatch(new AnswerUnofficialResult($id, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Correct, names: ['Stripe Person'], seconds: 4000));
        $row = $this->onlyRow();
        self::assertSame('accepted', $row['status']);
        self::assertSame(4000, $row['seconds']);
        self::assertSame(1, $this->notifications('UnofficialResultAccepted'));

        $this->bus->dispatch(new RemoveUnofficialResult($id, self::COMPETITION, self::ROUND));
        self::assertSame(0, $this->rowCount());
    }

    public function testAHostAddsOneAcceptedAtOnceFromTheListOrByName(): void
    {
        $officialBefore = $this->officialResults();

        $this->bus->dispatch(new AddUnofficialResult(Uuid::uuid7()->toString(), self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, OnlineRoundsFixture::PARTICIPANT_CONNECTED, [], 3333, null, 2, 'came late'));
        $row = $this->onlyRow();
        self::assertSame('accepted', $row['status']);
        self::assertSame('host', $row['source']);
        self::assertSame(['Olivia Online'], json_decode($row['names'], true));
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $row['player_id'], 'from the list: the participant\'s account');
        self::assertSame(2, $row['missing_pieces']);

        // A typed name never links an account; the same person twice is refused
        $this->bus->dispatch(new AddUnofficialResult(Uuid::uuid7()->toString(), self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, null, ['Walk In'], null, 1200, null, null));
        self::assertSame(2, $this->rowCount());
        self::assertSame(UnofficialResultRefusal::AlreadySent, $this->refusalOf(new AddUnofficialResult(Uuid::uuid7()->toString(), self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, null, ['olivia online'], 3000, null, null, null)));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM round_unofficial_result WHERE player_id IS NOT NULL AND names::text LIKE '%Walk In%'"));

        self::assertSame($officialBefore, $this->officialResults(), 'An unofficial result never becomes an official one.');
    }

    public function testAPhotoIsKeptForTheHostsAndGoesWithItsRow(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);

        self::assertNull($this->send(['Zoe Zed'], key: 'key-photo', photo: $this->picture()));
        $first = $this->onlyRow()['photo_path'];
        self::assertIsString($first);
        self::assertStringStartsWith('private/unofficial-results/' . self::ROUND . '/', $first);
        self::assertTrue($filesystem->fileExists($first));

        // A change without a picture keeps it, a new picture replaces it
        self::assertNull($this->send(['Zoe Zed'], seconds: 3500, key: 'key-photo'));
        self::assertSame($first, $this->onlyRow()['photo_path']);
        self::assertNull($this->send(['Zoe Zed'], seconds: 3400, key: 'key-photo', photo: $this->picture()));
        $second = $this->onlyRow()['photo_path'];
        self::assertIsString($second);
        self::assertNotSame($first, $second);
        self::assertFalse($filesystem->fileExists($first), 'the replaced picture is deleted');

        // Something that is no picture: refused, nothing stored
        $text = tempnam(sys_get_temp_dir(), 'unofficial_') . '.jpg';
        file_put_contents($text, 'not a picture');
        self::assertSame(UnofficialResultRefusal::PhotoUnreadable, $this->send(['Other Person'], key: 'key-other', photo: new UploadedFile($text, 'photo.jpg', 'image/jpeg', null, true)));
        self::assertSame(1, $this->rowCount());

        $this->bus->dispatch(new RemoveUnofficialResult($this->onlyRow()['id'], self::COMPETITION, self::ROUND));
        self::assertFalse($filesystem->fileExists($second), 'removing the result deletes its picture');
    }

    public function testOnlyAPhotoOfTheSitesTypesAndSizeIsTakenReadFromItsHeader(): void
    {
        $photos = self::getContainer()->get(UnofficialResultPhotos::class);

        self::assertTrue($photos->isAcceptable($this->picture()));

        $svg = $this->upload('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>', 'image/svg+xml');
        self::assertFalse($photos->isAcceptable($svg), 'no SVG - its script and its entities never reach Imagick');

        $pdf = $this->upload('photo.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n", 'application/pdf');
        self::assertFalse($photos->isAcceptable($pdf), 'no PDF');

        // 15,000 x 15,000 = 225 Mpx in a few kB: a decompression bomb, refused by its header before any decoding
        self::assertFalse($photos->isAcceptable($this->upload('photo.png', self::hugePng(15_000), 'image/png')));
    }

    public function testARefusedRowNeverBlocksTheRealPersonAndLetsGoOfItsPhoto(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);

        // Somebody sends under another's name, with a picture - the host refuses it
        self::assertNull($this->send(['Zoe Zed'], key: 'key-impostor', photo: $this->picture()));
        $impostor = $this->onlyRow();
        self::assertIsString($impostor['photo_path']);
        $this->bus->dispatch(new AnswerUnofficialResult($impostor['id'], self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Refuse));
        self::assertNull($this->onlyRow()['photo_path'], 'a refused row keeps no photo');
        self::assertFalse($filesystem->fileExists($impostor['photo_path']), 'its object is deleted after the commit');

        // The real Zoe sends hers
        self::assertNull($this->send(['Zoe Zed'], seconds: 3100, key: 'key-zoe'));
        self::assertSame(2, $this->rowCount());

        // Accepting the refused one now would make two of her
        self::assertSame(
            UnofficialResultRefusal::AlreadySent,
            $this->refusalOf(new AnswerUnofficialResult($impostor['id'], self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Accept)),
        );
    }

    public function testAcceptingChecksAgainThatNobodyOfItGotAnOfficialResult(): void
    {
        self::assertNull($this->send(['Arthur Anonymous'], seconds: 3600, key: 'key-arthur'));
        $id = $this->onlyRow()['id'];

        // After the send the organiser enters his official result
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 3500 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);

        self::assertSame(
            UnofficialResultRefusal::OfficialResultSince,
            $this->refusalOf(new AnswerUnofficialResult($id, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Accept)),
        );
        self::assertSame(
            UnofficialResultRefusal::OfficialResultSince,
            $this->refusalOf(new AnswerUnofficialResult($id, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Correct, names: ['Arthur Anonymous'], seconds: 3400)),
        );
        self::assertSame('waiting', $this->onlyRow()['status']);
        self::assertSame(3600, $this->onlyRow()['seconds']);

        // Refusing it stays possible
        self::assertNull($this->refusalOf(new AnswerUnofficialResult($id, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Refuse)));
        self::assertSame('refused', $this->onlyRow()['status']);
    }

    public function testAGuestRowBecomesTheAccountsWhenTheSameBrowserSendsItSignedIn(): void
    {
        self::assertNull($this->send(['Stripe Person'], key: 'key-browser'));
        self::assertNull($this->onlyRow()['player_id']);

        self::assertNull($this->send(['Ignored Name'], seconds: 3300, key: 'key-browser', playerId: PlayerFixture::PLAYER_WITH_STRIPE));
        $row = $this->onlyRow();
        self::assertSame(3300, $row['seconds'], 'the same row changed');
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $row['player_id'], 'and is the account\'s now - notifications and account deletion reach it');

        // Another account on the same browser never takes it over
        self::assertNull($this->send(['Someone Else'], seconds: 3200, key: 'key-browser', playerId: PlayerFixture::PLAYER_ADMIN));
        self::assertSame(2, $this->rowCount());
        self::assertSame(3300, $this->number('SELECT seconds FROM round_unofficial_result WHERE player_id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]));

        // "What you sent" by the same rule: the browser's key shows an account's row only to that account
        $sent = self::getContainer()->get(GetUnofficialRoundResults::class);
        $secondsOf = static fn (array $rows): array => array_map(static fn ($row): null|int => $row->seconds, $rows);
        self::assertSame([3200], $secondsOf($sent->ofSender(OnlineVenueScene::ORGANIZATION, PlayerFixture::PLAYER_ADMIN, 'key-browser', [self::ROUND])));
        self::assertSame([], $sent->ofSender(OnlineVenueScene::ORGANIZATION, null, 'key-browser', [self::ROUND]), 'signed out, the browser sees no account\'s row');
    }

    public function testAPhotoOfASendThatIsNotSavedDoesNotStay(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $resultId = Uuid::uuid7()->toString();
        self::assertNull($this->send(['Zoe Zed'], key: 'key-zoe', resultId: $resultId));

        // Refused by a rule: the photo stored before the rules is deleted again
        self::assertSame(UnofficialResultRefusal::AlreadySent, $this->send(['Zoe Zed'], key: 'key-other', photo: $this->picture()));
        self::assertSame([], $this->storedPhotos($filesystem));

        // The write fails after the rules (here: the same id twice) - the transaction rolls back, the photo goes too
        $failed = null;

        try {
            $this->send(['Other Person'], key: 'key-third', photo: $this->picture(), resultId: $resultId);
        } catch (HandlerFailedException $exception) {
            $failed = $exception;
        }

        self::assertNotNull($failed, 'The second row with the same id is not saved.');
        self::assertSame(1, $this->rowCount());

        self::assertSame([], $this->storedPhotos($filesystem));
    }

    public function testOnlyRoundsOfAnOrganisationWithAVenueTakeUnofficialResultsByThemselves(): void
    {
        self::assertSame('0', $this->database->fetchOne("SELECT column_default FROM information_schema.columns WHERE table_name = 'online_round' AND column_name = 'unofficial_days'"), 'older rounds: off');

        $roundId = OnlineVenueScene::addSecondRound($this->database, $this->bus, []);
        self::assertSame(OnlineRound::VENUE_UNOFFICIAL_DAYS, $this->number('SELECT unofficial_days FROM online_round WHERE round_id = :round', ['round' => $roundId]));
    }

    public function testRowsAndPhotosGoNinetyDaysAfterTheWindowClosed(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        self::assertNull($this->send(['Zoe Zed'], key: 'key-zoe', photo: $this->picture()));
        $photo = $this->onlyRow()['photo_path'];
        self::assertIsString($photo);

        // Ended 100 days ago + 14 days for sending = closed 86 days ago: kept
        UnofficialResultsScene::ended($this->database, daysAgo: 100);
        self::assertSame(['rows' => 0, 'kept' => 0, 'objects' => 0], $this->prune());
        self::assertSame(1, $this->rowCount());

        // Ended 105 days ago = closed 91 days ago: the row and its photo go
        UnofficialResultsScene::ended($this->database, daysAgo: 105);
        self::assertSame(['rows' => 1, 'kept' => 0, 'objects' => 0], $this->prune());
        self::assertSame(0, $this->rowCount());
        self::assertFalse($filesystem->fileExists($photo));
    }

    /**
     * Jan, 2026-12-20: an accepted unofficial result is kept like an official one - the public results keep showing it.
     * At the 90 days it loses only what the public never sees: the note, the photo, the sending browser's key.
     */
    public function testAnAcceptedOneStaysWithWhatThePublicSeesAndARefusedOneGoes(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        self::assertNull($this->send(['Zoe Zed'], key: 'key-zoe', playerId: PlayerFixture::PLAYER_WITH_STRIPE, photo: $this->picture()));
        self::assertNull($this->send(['Other Person'], seconds: 3700, key: 'key-other'));
        $rows = $this->database->fetchAllKeyValue('SELECT names::text, id FROM round_unofficial_result');
        $accepted = $rows['["Zoe Zed"]'];
        $refused = $rows['["Other Person"]'];
        self::assertIsString($accepted);
        self::assertIsString($refused);
        $this->database->executeStatement("UPDATE round_unofficial_result SET note = 'For the hosts only' WHERE id = :id", ['id' => $accepted]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->bus->dispatch(new AnswerUnofficialResult($accepted, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Accept));
        $this->bus->dispatch(new AnswerUnofficialResult($refused, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Refuse));
        $photo = $this->database->fetchOne('SELECT photo_path FROM round_unofficial_result WHERE id = :id', ['id' => $accepted]);
        self::assertIsString($photo);

        UnofficialResultsScene::ended($this->database, daysAgo: 105);
        self::assertSame(['rows' => 1, 'kept' => 1, 'objects' => 0], $this->prune());

        /** @var array{status: string, names: string, seconds: int, player_id: string, note: null|string, photo_path: null|string, sender_key_hash: null|string, decided_by_id: string} $row */
        $row = $this->database->fetchAssociative('SELECT status, names::text AS names, seconds, player_id, note, photo_path, sender_key_hash, decided_by_id FROM round_unofficial_result');
        self::assertSame(1, $this->rowCount(), 'the refused one is gone');
        self::assertSame('accepted', $row['status']);
        self::assertSame('["Zoe Zed"]', $row['names']);
        self::assertSame(3600, $row['seconds']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $row['player_id']);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row['decided_by_id']);
        self::assertNull($row['note']);
        self::assertNull($row['photo_path']);
        self::assertNull($row['sender_key_hash']);
        self::assertFalse($filesystem->fileExists($photo), 'its photo is deleted');

        // Years later it is still there, and the next prune has nothing to do
        UnofficialResultsScene::ended($this->database, daysAgo: 800);
        self::assertSame(['rows' => 0, 'kept' => 0, 'objects' => 0], $this->prune());
        self::assertSame(1, $this->rowCount());
    }

    public function testARowAcceptedAfterThePruneReadItIsNotDeleted(): void
    {
        // The prune read it while it waited; a host accepted it before the delete ran - kept like an official result
        self::assertNull($this->send(['Zoe Zed'], key: 'key-zoe'));
        $id = $this->database->fetchOne('SELECT id FROM round_unofficial_result');
        self::assertIsString($id);
        $this->bus->dispatch(new AnswerUnofficialResult($id, self::COMPETITION, self::ROUND, PlayerFixture::PLAYER_ADMIN, UnofficialResultAnswer::Accept));

        $deleted = $this->bus->dispatch(new DeleteUnofficialResults([$id]))->last(HandledStamp::class)?->getResult();

        self::assertSame(0, $deleted, 'only rows really deleted are counted');
        self::assertSame(1, $this->rowCount());
        self::assertSame('accepted', $this->database->fetchOne('SELECT status FROM round_unofficial_result'));
    }

    public function testThePruneSweepsPhotosNoRowHolds(): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $old = TestClock::now()->modify('-2 days')->getTimestamp();
        $directory = UnofficialResultPhotos::DIRECTORY . self::ROUND . '/';

        // A row gone by a database cascade (its round or event deleted) leaves its object behind
        $orphan = $directory . 'cascaded.jpg';
        $filesystem->write($orphan, 'jpeg', ['timestamp' => $old]);
        // A row's photo stays, and so does an object just written (its row may not have committed yet)
        $held = $directory . 'held.jpg';
        $filesystem->write($held, 'jpeg', ['timestamp' => $old]);
        UnofficialResultsScene::seed($this->database, ['Zoe Zed']);
        $this->database->executeStatement('UPDATE round_unofficial_result SET photo_path = :path', ['path' => $held]);
        $fresh = $directory . 'fresh.jpg';
        $filesystem->write($fresh, 'jpeg', ['timestamp' => TestClock::now()->modify('-1 hour')->getTimestamp()]);

        self::assertSame(['rows' => 0, 'kept' => 0, 'objects' => 1], $this->prune());
        self::assertFalse($filesystem->fileExists($orphan));
        self::assertTrue($filesystem->fileExists($held));
        self::assertTrue($filesystem->fileExists($fresh));
    }

    /**
     * @return array{rows: int, kept: int, objects: int}
     */
    private function prune(): array
    {
        $handled = $this->bus->dispatch(new PruneUnofficialResults())->last(HandledStamp::class);
        self::assertNotNull($handled);
        /** @var array{rows: int, kept: int, objects: int} $result */
        $result = $handled->getResult();

        return $result;
    }

    /**
     * @return list<string>
     */
    private function storedPhotos(Filesystem $filesystem): array
    {
        $paths = [];

        foreach ($filesystem->listContents(UnofficialResultPhotos::DIRECTORY, true) as $item) {
            if ($item->isFile()) {
                $paths[] = $item->path();
            }
        }

        return $paths;
    }

    private function settings(int $unofficialDays): UpdateOnlineRoundSettings
    {
        return new UpdateOnlineRoundSettings(
            roundId: self::ROUND,
            detectionMode: OnlineDetectionMode::Off,
            videoEnabled: false,
            participantsSeeEachOther: false,
            studioEnabled: false,
            recordingEnabled: false,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesLeft,
            missingPieceRule: OnlineMissingPieceRule::CompleteRequired,
            unofficialDays: $unofficialDays,
        );
    }

    /**
     * @param list<string> $names
     */
    private function send(array $names, null|int $seconds = 3600, null|int $pieces = null, string $key = 'key-default', null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|UploadedFile $photo = null, null|string $resultId = null): null|UnofficialResultRefusal
    {
        return $this->refusalOf(new SendUnofficialResult(
            resultId: $resultId ?? Uuid::uuid7()->toString(),
            venueId: $this->venueId,
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            passcode: $passcode,
            playerId: $playerId,
            senderKey: $key,
            names: $names,
            seconds: $seconds,
            piecesPlaced: $pieces,
            note: null,
            photo: $photo,
        ));
    }

    private function upload(string $name, string $contents, string $type): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'unofficial_');
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, $type, null, true);
    }

    /**
     * A real PNG of $side x $side black-and-white pixels - tiny, since every row is the same
     */
    private static function hugePng(int $side): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $row = "\0" . str_repeat("\0", intdiv($side + 7, 8));

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $side, $side, 1, 0, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat($row, $side), 9))
            . $chunk('IEND', '');
    }

    private function picture(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'unofficial_') . '.jpg';
        $image = imagecreatetruecolor(40, 30);
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'finished.jpg', 'image/jpeg', null, true);
    }

    private function refusalOf(object $message): null|UnofficialResultRefusal
    {
        // The rows the test changed by SQL are read again, as a new request would
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        try {
            $this->bus->dispatch($message);
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            while ($previous instanceof HandlerFailedException) {
                $previous = $previous->getPrevious();
            }

            if ($previous instanceof UnofficialResultRefused) {
                return $previous->refusal;
            }

            throw $failed;
        }

        return null;
    }

    /**
     * @return array{id: string, status: string, source: string, names: string, seconds: null|int, on_the_list: bool, player_id: null|string, participant_id: null|string, sender_key_hash: null|string, decided_by_id: null|string, missing_pieces: null|int, photo_path: null|string}
     */
    private function onlyRow(): array
    {
        $rows = $this->database->fetchAllAssociative(
            'SELECT id, status, source, names, seconds, on_the_list, player_id, participant_id, sender_key_hash, decided_by_id, missing_pieces, photo_path FROM round_unofficial_result WHERE round_id = :round',
            ['round' => self::ROUND],
        );
        self::assertCount(1, $rows);
        /** @var array{id: string, status: string, source: string, names: string, seconds: null|int, on_the_list: bool, player_id: null|string, participant_id: null|string, sender_key_hash: null|string, decided_by_id: null|string, missing_pieces: null|int, photo_path: null|string} $row */
        $row = $rows[0];

        return $row;
    }

    /**
     * @param array<string, string> $params
     */
    private function number(string $sql, array $params = []): int
    {
        $value = $this->database->fetchOne($sql, $params);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function rowCount(): int
    {
        return $this->number('SELECT COUNT(*) FROM round_unofficial_result');
    }

    private function notifications(string $type): int
    {
        return $this->number(
            'SELECT COUNT(*) FROM notification WHERE type = :type AND player_id = :player AND target_competition_round_id = :round',
            ['type' => $type, 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'round' => self::ROUND],
        );
    }

    /**
     * @return list<string>
     */
    private function openRounds(): array
    {
        $rounds = self::getContainer()->get(GetUnofficialResultRounds::class)->ofOrganization(OnlineVenueScene::ORGANIZATION, TestClock::now());

        return array_map(static fn ($round): string => $round->roundId, $rounds);
    }

    private function officialResults(): string
    {
        return (string) json_encode($this->database->fetchAllAssociative(
            'SELECT id, result_seconds, result_pieces_placed, result_missing_pieces FROM competition_participant_round WHERE round_id = :round ORDER BY id',
            ['round' => self::ROUND],
        ));
    }
}
