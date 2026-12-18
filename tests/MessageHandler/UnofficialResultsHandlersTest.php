<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Message\AddUnofficialResult;
use SpeedPuzzling\Web\Message\AnswerUnofficialResult;
use SpeedPuzzling\Web\Message\RemoveUnofficialResult;
use SpeedPuzzling\Web\Message\SendUnofficialResult;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Query\GetUnofficialResultRounds;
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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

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
    private function send(array $names, null|int $seconds = 3600, null|int $pieces = null, string $key = 'key-default', null|string $playerId = null, string $passcode = OnlineVenueScene::PASSCODE, null|UploadedFile $photo = null): null|UnofficialResultRefusal
    {
        return $this->refusalOf(new SendUnofficialResult(
            resultId: Uuid::uuid7()->toString(),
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
