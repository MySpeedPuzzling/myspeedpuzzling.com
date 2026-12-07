<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Rows of galleries and event photos for the clean-up tests (docs/features/galleries.md §4.6, §4.7), and what the
 * `async` transport (in memory in tests) was given
 */
trait EventPhotoCleanUpScenario
{
    private static function eventPhoto(Connection $database, string $competitionId, string $kind, string $uploaderId): string
    {
        $path = $kind === 'official' ? EventPhotoLimits::pathForOfficial($competitionId) : EventPhotoLimits::pathForCommunity($competitionId);

        $database->executeStatement(
            'INSERT INTO event_photo (id, competition_id, kind, path, community_uploader_id, official_uploader_id, upload_metadata, sort, rights_confirmed_at, created_at, held_for_reveal) VALUES (:id, :event, :kind, :path, :community, :official, NULL, NULL, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ', false)',
            [
                'id' => Uuid::uuid7()->toString(),
                'event' => $competitionId,
                'kind' => $kind,
                'path' => $path,
                'community' => $kind === 'community' ? $uploaderId : null,
                'official' => $kind === 'official' ? $uploaderId : null,
            ],
        );

        return $path;
    }

    private static function galleryOf(Connection $database, string $ownerId, string $source = 'album'): string
    {
        $id = Uuid::uuid7()->toString();
        $database->executeStatement(
            'INSERT INTO gallery (id, owner_id, source, title, description, visibility, share_token, link_shared_while_private, created_at, updated_at) VALUES (:id, :owner, :source, :title, NULL, \'link\', :token, false, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $id, 'owner' => $ownerId, 'source' => $source, 'title' => $source === 'album' ? 'Album' : null, 'token' => OnlineToken::generate()],
        );

        return $id;
    }

    /**
     * @template T of object
     * @param class-string<T> $messageClass
     * @return list<T>
     */
    private static function queued(string $messageClass): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);
        $queued = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof $messageClass) {
                $queued[] = $message;
            }
        }

        return $queued;
    }
}
