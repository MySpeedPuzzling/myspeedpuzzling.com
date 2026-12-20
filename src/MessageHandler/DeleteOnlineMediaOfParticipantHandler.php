<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\DeleteOnlineMediaOfParticipant;
use SpeedPuzzling\Web\Message\ForgetOnlineMedia;
use SpeedPuzzling\Web\Message\ForgetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Query\GetParticipantOnlineMedia;
use SpeedPuzzling\Web\Results\DeletedParticipantOnlineMedia;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Every evidence object of one competition entry, from object storage and its row
 * (docs/features/online-competitions/media-consent-withdrawal.md) - the same rules as the retention prune
 * (PruneOnlineMediaHandler):
 * - a row goes only once its object is gone: up to BATCH_SIZE keys per request and store, a key the store refuses (or a
 *   request that fails as a whole) keeps its row - counted as failed, with a warning; calling again tries those again;
 * - a row of a store that is not configured here (the second store, the own bucket) is left alone (skipped, logged as an
 *   error - the deletion is incomplete, `isComplete()` false, until that store is configured again);
 * - then the participant's own key prefixes are listed in every configured store, and an object no row holds (the rows
 *   read again at that point) is deleted too: an upload that arrived after its row was gone (its presigned URL was handed out before the consent
 *   was withdrawn). A store that does not answer the listing is a warning - the daily orphan sweep gets them later.
 *
 * With `timelapseOnly` only the time-lapse goes - its chunks and its videos (venue.md §5); the evidence rows stay and keep
 * their objects. The time-lapse videos' own rows (OnlineTimelapseVideo) go first in either case
 * (ForgetOnlineTimelapseVideos): a render still running then finds its row gone and deletes what it made.
 *
 * Handled outside a transaction (it waits for object storage); it writes nothing itself - the rows go through
 * ForgetOnlineMedia, each batch in a transaction of its own, so a run that stops midway keeps what it deleted.
 */
#[AsMessageHandler]
readonly final class DeleteOnlineMediaOfParticipantHandler
{
    public const int BATCH_SIZE = 1_000;

    public function __construct(
        private GetParticipantOnlineMedia $getParticipantOnlineMedia,
        private OnlineMediaStorage $onlineMediaStorage,
        private OnlineMediaStores $onlineMediaStores,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(DeleteOnlineMediaOfParticipant $message): DeletedParticipantOnlineMedia
    {
        $participantId = strtolower($message->participantId);
        // No video is made or kept any more for these entries - also one being rendered right now
        $this->messageBus->dispatch(new ForgetOnlineTimelapseVideos($participantId, keepAdvance: $message->timelapseOnly && $message->withAdvance === false));
        $objects = $this->getParticipantOnlineMedia->objects($participantId, $message->timelapseOnly, $message->withAdvance);

        // Only the time-lapse, and there is none: no store is asked (the switch turned off before any picture)
        if ($message->timelapseOnly && $objects === []) {
            return new DeletedParticipantOnlineMedia(
                participantId: $participantId,
                found: 0,
                deleted: 0,
                failed: 0,
                skipped: 0,
                leftoverObjectsDeleted: 0,
            );
        }

        /** @var array<string, list<array{id: string, store: OnlineMediaStore, objectKey: string}>> $byStore */
        $byStore = [];
        /** @var array<string, true> $keptKeys "store/key" of the rows that stay */
        $keptKeys = [];
        $skipped = 0;

        foreach ($objects as $object) {
            if ($this->onlineMediaStores->isConfigured($object['store']) === false) {
                $skipped++;
                $keptKeys[$object['store']->value . '/' . $object['objectKey']] = true;

                continue;
            }

            $byStore[$object['store']->value][] = $object;
        }

        if ($skipped > 0) {
            // An error (Sentry): a withdrawal or an account deletion that cannot finish until the store is configured
            // again (venue.md §6) - the result says so (isComplete() false)
            $this->logger->error('Online evidence of a withdrawn consent in a store that is not configured (second store, own bucket) - left alone, the deletion is incomplete', [
                'participant_id' => $participantId,
                'skipped' => $skipped,
            ]);
        }

        $deleted = 0;
        $failed = 0;

        foreach ($byStore as $storeValue => $storeObjects) {
            $store = OnlineMediaStore::from($storeValue);

            foreach (array_chunk($storeObjects, self::BATCH_SIZE) as $batch) {
                $keys = array_values(array_unique(array_map(static fn (array $object): string => $object['objectKey'], $batch)));

                try {
                    $failedKeys = array_flip($this->onlineMediaStorage->deleteObjects($store, $keys));
                } catch (\Throwable $e) {
                    $failed += count($batch);

                    foreach ($batch as $object) {
                        $keptKeys[$storeValue . '/' . $object['objectKey']] = true;
                    }

                    $this->logger->warning('Deleting online evidence of a withdrawn consent failed - the rows stay, ask again', [
                        'participant_id' => $participantId,
                        'store' => $storeValue,
                        'objects' => count($batch),
                        'exception' => $e,
                    ]);

                    continue;
                }

                $gone = [];

                foreach ($batch as $object) {
                    if (isset($failedKeys[$object['objectKey']])) {
                        $failed++;
                        $keptKeys[$storeValue . '/' . $object['objectKey']] = true;
                    } else {
                        $gone[] = $object['id'];
                    }
                }

                if (count($gone) < count($batch)) {
                    $this->logger->warning('The store kept some online evidence of a withdrawn consent - their rows stay, ask again', [
                        'participant_id' => $participantId,
                        'store' => $storeValue,
                        'failed' => count($batch) - count($gone),
                    ]);
                }

                if ($gone !== []) {
                    $this->messageBus->dispatch(new ForgetOnlineMedia($gone));
                    $deleted += count($gone);
                }
            }
        }

        // Every row there is now - a row made after the first read (a presign that raced the withdrawal) keeps its object,
        // and so does all the evidence when only the time-lapse goes
        foreach ($this->getParticipantOnlineMedia->objects($participantId) as $object) {
            $keptKeys[$object['store']->value . '/' . $object['objectKey']] = true;
        }

        $leftovers = $this->deleteLeftoverObjects($participantId, $keptKeys, $message->timelapseOnly);

        $this->logger->info('Online evidence of a withdrawn consent deleted', [
            'participant_id' => $participantId,
            'found' => count($objects),
            'deleted' => $deleted,
            'failed' => $failed,
            'skipped' => $skipped,
            'leftover_objects_deleted' => $leftovers,
        ]);

        return new DeletedParticipantOnlineMedia(
            participantId: $participantId,
            found: count($objects),
            deleted: $deleted,
            failed: $failed,
            skipped: $skipped,
            leftoverObjectsDeleted: $leftovers,
        );
    }

    /**
     * @param array<string, true> $keptKeys "store/key" of the rows that stay
     * @param bool $timelapseOnly only time-lapse objects (`….mjpeg`, `….mp4`) are leftovers
     */
    private function deleteLeftoverObjects(string $participantId, array $keptKeys, bool $timelapseOnly = false): int
    {
        $prefixes = $this->getParticipantOnlineMedia->objectKeyPrefixes($participantId);
        $stores = $this->onlineMediaStores->configured();
        $deleted = 0;

        foreach ($stores as $store) {
            foreach ($prefixes as $prefix) {
                try {
                    $startAfter = null;

                    do {
                        $page = $this->onlineMediaStorage->listObjects($store, $prefix, $startAfter, self::BATCH_SIZE);
                        $keys = [];

                        foreach ($page->objects as $object) {
                            if (
                                isset($keptKeys[$store->value . '/' . $object->key]) === false
                                && ($timelapseOnly === false || str_ends_with($object->key, '.mjpeg') || str_ends_with($object->key, '.mp4'))
                            ) {
                                $keys[] = $object->key;
                            }
                        }

                        if ($keys !== []) {
                            $deleted += count($keys) - count($this->onlineMediaStorage->deleteObjects($store, $keys));
                        }

                        $startAfter = $page->nextStartAfter;
                    } while ($startAfter !== null);
                } catch (\Throwable $e) {
                    $this->logger->warning('Listing the leftover online evidence of a withdrawn consent failed - the orphan sweep gets them', [
                        'participant_id' => $participantId,
                        'store' => $store->value,
                        'prefix' => $prefix,
                        'exception' => $e,
                    ]);
                }
            }
        }

        return $deleted;
    }
}
