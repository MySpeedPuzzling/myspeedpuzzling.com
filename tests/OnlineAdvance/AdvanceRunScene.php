<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Message\AllowSolvingInAdvance;
use SpeedPuzzling\Web\Message\DecideAdvanceRun;
use SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry;
use SpeedPuzzling\Web\Message\PrepareAdvanceRun;
use SpeedPuzzling\Web\Message\RecordAdvanceRunEvents;
use SpeedPuzzling\Web\Message\RegisterAdvanceMedia;
use SpeedPuzzling\Web\Message\SendAdvanceRun;
use SpeedPuzzling\Web\Message\StartAdvanceRun;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Arthur Anonymous of the Online Test Cup (OnlineRoundsFixture) solves its round in advance - through the messages his
 * phone and the hosts send, the clock moving on as it would (venue-parts.md §7). The round starts 21 days later.
 * Needs OnlineTimelapseScene::env() (the recording is the evidence).
 */
final readonly class AdvanceRunScene
{
    public const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    public const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    public const string PERSON = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    public const string TOKEN = OnlineRoundsFixture::TOKEN_ANONYMOUS;
    public const string HOST = PlayerFixture::PLAYER_ADMIN;
    public const string DEVICE = 'advance-test-device';
    // Found nowhere else: whoever prints it has read the run
    public const string NOTE = 'Grandma watched me the whole time zqx';

    // A host who confirms whatever their page may say
    private const array EVERY_LOOK = ['late', 'clock_ahead', 'several_taps', 'box_checking', 'box_missing', 'pictures_checking', 'gaps', 'no_finish_pictures', 'missing_pictures'];

    public function __construct(
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private Connection $database,
        private EntityManagerInterface $entityManager,
        private FakeOnlineMediaStorage $storage,
    ) {
    }

    public function allow(OnlineAdvanceAccess $access = OnlineAdvanceAccess::Everybody, null|string $from = null, null|int $limit = null, int $afterDays = 0): void
    {
        $this->database->executeStatement("UPDATE online_round SET camera_mode = 'required' WHERE round_id = :round", ['round' => self::ROUND]);
        $this->bus->dispatch(new AllowSolvingInAdvance(self::COMPETITION, self::ROUND, $access, $from, $limit, $afterDays));
    }

    /**
     * "Show my code" - the page tells of the consent ticked before it right after
     */
    public function prepare(string $participantId = self::PERSON, bool $consent = true): OnlineAdvanceRun
    {
        $run = $this->handled(new PrepareAdvanceRun(Uuid::uuid7()->toString(), self::COMPETITION, self::ROUND, $participantId));

        if ($consent) {
            $this->event($run, 'consent.given', participantId: $participantId);
        }

        return $run;
    }

    public function another(OnlineAdvanceRun $run): void
    {
        $this->bus->dispatch(new GiveAnotherAdvanceTry(self::COMPETITION, self::ROUND, $run->id->toString(), self::HOST, $run->status));
    }

    public function start(OnlineAdvanceRun $run, string $participantId = self::PERSON): OnlineAdvanceRun
    {
        $this->picture($run, OnlineMediaKind::Start, $participantId);

        return $this->handled(new StartAdvanceRun(self::COMPETITION, self::ROUND, $participantId, $run->id->toString(), self::DEVICE));
    }

    /**
     * Prepared, the box shown, Start pressed, the countdown over, pictures of the first minute
     */
    public function running(string $participantId = self::PERSON): OnlineAdvanceRun
    {
        $run = $this->start($this->prepare($participantId), $participantId);
        $this->pass(OnlineAdvanceRun::COUNTDOWN_SECONDS + 60);
        $this->picture($run, OnlineMediaKind::TimelapseChunk, $participantId, self::manifest((int) $run->startedAtMs, 20));

        return $run;
    }

    /**
     * Done after so many seconds on the clock, with its picture - the tap reaches the server `$reportedLater` seconds later
     */
    public function done(OnlineAdvanceRun $run, int $seconds = 1800, int $reportedLater = 0, string $participantId = self::PERSON): string
    {
        $momentMs = (int) $run->startedAtMs + $seconds * 1000;
        $this->passUntil($momentMs + $reportedLater * 1000);
        $tap = $this->event($run, 'finish.button', $momentMs, participantId: $participantId);
        $this->picture($run, OnlineMediaKind::Button, $participantId, takenMs: $momentMs, relatedEventId: $tap);

        return $tap;
    }

    public function send(OnlineAdvanceRun $run, null|string $note = self::NOTE, string $participantId = self::PERSON, null|bool $firstTry = null): OnlineAdvanceRun
    {
        return $this->handled(new SendAdvanceRun(self::COMPETITION, self::ROUND, $participantId, $run->id->toString(), $note, $firstTry));
    }

    public function sent(int $seconds = 1800, string $participantId = self::PERSON, null|bool $firstTry = null): OnlineAdvanceRun
    {
        $run = $this->running($participantId);
        $this->done($run, $seconds, participantId: $participantId);
        $this->pass(15);

        return $this->send($run, participantId: $participantId, firstTry: $firstTry);
    }

    /**
     * A recording nothing is missing of: filmed from the start to Done but for the holes (from and to in seconds of the clock)
     *
     * @param list<array{int, int}> $holes
     */
    public function filmed(int $seconds = 120, array $holes = [], string $participantId = self::PERSON): OnlineAdvanceRun
    {
        $run = $this->start($this->prepare($participantId), $participantId);
        $this->pass(OnlineAdvanceRun::COUNTDOWN_SECONDS + $seconds);
        $manifest = [];

        for ($at = 0; $at < $seconds; $at += 3) {
            if (array_any($holes, static fn (array $hole): bool => $at > $hole[0] && $at < $hole[1]) === false) {
                $manifest[] = ['offset' => count($manifest) % 20 * 100, 'length' => 100, 'captureMs' => (int) $run->startedAtMs + $at * 1000];
            }
        }

        foreach (array_chunk($manifest, 20) as $chunk) {
            $this->picture($run, OnlineMediaKind::TimelapseChunk, $participantId, $chunk);
        }

        $this->done($run, $seconds, participantId: $participantId);
        $this->pass(15);

        return $this->send($run, participantId: $participantId);
    }

    public function accept(OnlineAdvanceRun $run, null|int $seconds = null, bool $looked = true): OnlineAdvanceRun
    {
        return $this->decide($run, accept: true, seconds: $seconds, looked: $looked);
    }

    public function refuse(OnlineAdvanceRun $run, string $reason = 'The table was not in the picture.'): OnlineAdvanceRun
    {
        return $this->decide($run, accept: false, reason: $reason);
    }

    /**
     * @param null|list<string> $looks what the host's page showed and they confirmed
     */
    public function decide(OnlineAdvanceRun $run, bool $accept, null|int $seconds = null, null|int $pieces = null, null|string $reason = null, bool $looked = true, null|array $looks = null, null|OnlineAdvanceRunStatus $seen = null): OnlineAdvanceRun
    {
        return $this->handled(new DecideAdvanceRun(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            runId: $run->id->toString(),
            actingPlayerId: self::HOST,
            accept: $accept,
            seenStatus: $seen ?? $run->status,
            looks: $looks ?? ($looked ? self::EVERY_LOOK : []),
            seconds: $seconds,
            piecesPlaced: $pieces,
            reason: $reason,
        ));
    }

    /**
     * @param array<string, mixed> $data
     * @return string the event's id
     */
    public function event(OnlineAdvanceRun $run, string $type, null|int $clientMs = null, array $data = [], string $participantId = self::PERSON): string
    {
        $id = Uuid::uuid7()->toString();
        $answer = $this->recorded($run, [$this->body($id, $type, $clientMs ?? $this->nowMs(), $data)], $participantId);

        if ($answer['acks'] !== [$id]) {
            throw new \LogicException(sprintf('"%s" was not taken: %s', $type, json_encode($answer, JSON_THROW_ON_ERROR)));
        }

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array{acks: list<string>, refused: list<array{id: null|string, reason: string}>}
     */
    public function recorded(OnlineAdvanceRun $run, array $events, string $participantId = self::PERSON): array
    {
        $answer = $this->bus->dispatch(new RecordAdvanceRunEvents(self::COMPETITION, self::ROUND, $participantId, $run->id->toString(), self::DEVICE, $events))
            ->last(HandledStamp::class)?->getResult();
        assert(is_array($answer));

        /** @var array{acks: list<string>, refused: list<array{id: null|string, reason: string}>} $answer */
        return $answer;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function body(string $id, string $type, int $clientMs, array $data = []): array
    {
        return ['id' => $id, 'type' => $type, 'clientMs' => $clientMs, 'perfMs' => 1000.0, 'roundId' => self::ROUND, 'clockOffsetMs' => 0.0, 'clockRttMs' => 20.0, 'data' => $data];
    }

    /**
     * A picture registered, put into the store, reported and checked - as a phone's upload
     *
     * @param null|list<array{offset: int, length: int, captureMs: int}> $manifest
     */
    public function picture(OnlineAdvanceRun $run, OnlineMediaKind $kind, string $participantId = self::PERSON, null|array $manifest = null, null|int $takenMs = null, null|string $relatedEventId = null): OnlineEntryMedia
    {
        $bytes = $manifest === null ? 1000 : array_sum(array_column($manifest, 'length'));
        $timelapse = $kind === OnlineMediaKind::TimelapseChunk;
        $media = $this->bus->dispatch(new RegisterAdvanceMedia(
            mediaId: Uuid::uuid7()->toString(),
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            participantId: $participantId,
            runId: $run->id->toString(),
            kind: $kind,
            takenMs: $takenMs ?? $manifest[0]['captureMs'] ?? $this->nowMs(),
            bytes: $bytes,
            contentType: $timelapse ? 'application/octet-stream' : 'image/jpeg',
            relatedEventId: $relatedEventId,
        ))->last(HandledStamp::class)?->getResult();
        assert($media instanceof OnlineEntryMedia);

        $this->storage->putContent($media->store, $media->objectKey, str_repeat('x', $bytes), $media->contentType);
        $data = ['mediaId' => $media->id->toString(), 'bytes' => $bytes, 'kind' => $kind->value];
        $this->event($run, 'media.uploaded', data: $manifest === null ? $data : [...$data, 'manifest' => $manifest], participantId: $participantId);
        $this->bus->dispatch(new VerifyOnlineMedia($media->id->toString()), [new ReceivedStamp('async')]);

        return $media;
    }

    /**
     * @return list<array{offset: int, length: int, captureMs: int}>
     */
    public static function manifest(int $fromMs, int $frames, int $everyMs = 3000): array
    {
        return array_map(
            static fn (int $index): array => ['offset' => $index * 100, 'length' => 100, 'captureMs' => $fromMs + 1000 + $index * $everyMs],
            range(0, $frames - 1),
        );
    }

    /**
     * The round runs - and, with minutes more than its limit of 60, has ended
     */
    public function roundRan(int $startedMinutesAgo): void
    {
        $startedAt = $this->clock->now()->modify(sprintf('-%d minutes', $startedMinutesAgo))->format('Y-m-d H:i:s');
        $this->database->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at, starts_at = :at WHERE id = :round",
            ['at' => $startedAt, 'round' => self::ROUND],
        );
        $this->entityManager->clear();
    }

    public function pass(int $seconds): void
    {
        $this->clock->sleep($seconds);
    }

    public function nowMs(): int
    {
        return RoundClock::milliseconds($this->clock->now());
    }

    private function passUntil(int $ms): void
    {
        $this->pass(max(0, (int) ceil(($ms - $this->nowMs()) / 1000)));
    }

    private function handled(object $message): OnlineAdvanceRun
    {
        $run = $this->bus->dispatch($message)->last(HandledStamp::class)?->getResult();
        assert($run instanceof OnlineAdvanceRun);

        return $run;
    }
}
