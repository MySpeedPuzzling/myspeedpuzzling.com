<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Saving, moving the clock and releasing hidden results in a kernel test (docs/features/hidden-results.md).
 */
trait HiddenResultScenario
{
    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * A MockClock in tests (TestClock): sleep() moves it on at once
     */
    private function clock(): ClockInterface
    {
        return self::getContainer()->get(ClockInterface::class);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function rowCount(string $sql, array $params = []): int
    {
        $count = $this->db()->fetchOne($sql, $params);
        self::assertTrue(is_int($count) || (is_string($count) && ctype_digit($count)));

        return (int) $count;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * The stored payload (or another JSON column) of a waiting row
     *
     * @return array<mixed>
     */
    private function jsonOf(string $id, string $column = 'payload'): array
    {
        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        $json = $row[$column];
        self::assertIsString($json);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function asyncTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);

        return $transport;
    }

    private function inDays(int $days): HiddenUntil
    {
        $now = $this->clock()->now();

        return HiddenUntil::at($now->modify("+{$days} days"), 'Europe/Prague', $now);
    }

    /**
     * @param array<string, mixed> $payloadOverrides named arguments of HiddenResultPayload
     * @param null|list<string> $photoRefs
     */
    private function saveHidden(
        null|HiddenUntil $until = null,
        string $playerId = PlayerFixture::PLAYER_REGULAR,
        string $puzzleId = PuzzleFixture::PUZZLE_1500_02,
        array $payloadOverrides = [],
        null|string $id = null,
        null|UploadedFile $cover = null,
        null|string $stopwatchId = null,
        null|array $photoRefs = null,
    ): string {
        $id ??= Uuid::uuid7()->toString();

        $this->bus()->dispatch(new SaveHiddenResult(
            hiddenResultId: Uuid::fromString($id),
            playerId: $playerId,
            puzzleId: $puzzleId,
            hiddenUntil: $until ?? $this->inDays(2),
            // @phpstan-ignore argument.type (the overrides are the payload's own named parameters)
            payload: new HiddenResultPayload(...[
                'kind' => HiddenResultKind::Finished,
                'time' => '01:10:00',
                'comment' => 'Kept quiet until the event',
                'groupPlayers' => [],
                'finishedAt' => null,
                ...$payloadOverrides,
            ]),
            cover: $cover,
            photoRefs: $photoRefs,
            stopwatchId: $stopwatchId,
        ));

        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $id;
    }

    /**
     * What a dispatch threw, unwrapped from Messenger's wrapper
     */
    private function refusalOf(callable $dispatch): \Throwable
    {
        try {
            $dispatch();
        } catch (HandlerFailedException $e) {
            return $e->getPrevious() ?? $e;
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('Nothing was refused.');
    }

    /**
     * @return null|array<string, mixed>
     */
    private function hiddenRow(string $id): null|array
    {
        $row = $this->db()->fetchAssociative('SELECT * FROM hidden_result WHERE id = :id', ['id' => $id]);

        return $row === false ? null : $row;
    }

    /**
     * @return null|array<string, mixed>
     */
    private function resultRow(string $id): null|array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT id, player_id, puzzle_id, seconds_to_solve, comment, first_attempt, tracked_at FROM puzzle_solving_time WHERE id = :id',
            ['id' => $id],
        );

        return $row === false ? null : $row;
    }

    private function moveClockTo(DateTimeImmutable $moment): void
    {
        $seconds = $moment->getTimestamp() - $this->clock()->now()->getTimestamp();
        assert($seconds >= 0, 'The clock only moves forward');
        $this->clock()->sleep($seconds);
    }

    private function jpeg(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'hidden_photo_') . '.jpg';
        $image = imagecreatetruecolor(20, 20);
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'finished.jpg', 'image/jpeg', null, true);
    }
}
