<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Repository\OnlineEntryMediaRepository;
use SpeedPuzzling\Web\Value\OnlineResultPhotoChoice;
use SpeedPuzzling\Web\Value\OnlineResultPhotoPick;
use SpeedPuzzling\Web\Value\OnlineResultStill;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The finish photo of an online result on its way to the profile (docs/features/online-competitions/venue-parts.md §1
 * "The photo"): which still it is (OnlineResultPhotoPick over the entry's verified evidence), a short-lived address for
 * the window after Done, and the still as a file for the add (copied into the result's own storage there through
 * ImageOptimizer like any photo - the 7 days of the evidence do not matter).
 *
 * None when the player removed it, withdrew the consent to the photos, or the round has no camera (no evidence). Reading
 * it never blocks the result: a still that can not be read now is left out (logged).
 *
 * Keeps the temporary files it made until forget() (or the end of the request / message - ResetInterface).
 */
final class OnlineResultPhotos implements ResetInterface
{
    // Stills around the finish: a burst starts up to 5 s before its tap
    private const int BEFORE_MOMENT_MS = 10_000;

    /** @var list<string> */
    private array $temporaryFiles = [];

    public function __construct(
        private readonly OnlineEntryMediaRepository $mediaRepository,
        private readonly OnlineMediaStorage $storage,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The still the result takes - null for none
     *
     * @param CompetitionParticipant $holder the participant whose row holds the online entry (their consent counts)
     */
    public function stillOf(OnlineEntry $onlineEntry, CompetitionParticipant $holder): null|OnlineResultStill
    {
        if ($holder->hasWithdrawnOnlineMediaConsent() || $onlineEntry->resultPhotoChoice === OnlineResultPhotoChoice::None) {
            return null;
        }

        $momentMs = $onlineEntry->confirmedMomentMs;

        // The photo of Done of a solve recorded in advance (venue-parts.md §7), chosen by its release: there is no confirmed
        // moment of the live round to measure it against
        if ($onlineEntry->resultPhotoMedia?->advanceRun !== null && $onlineEntry->resultPhotoMedia->verifiedBytes !== null) {
            return new OnlineResultStill($onlineEntry->resultPhotoMedia);
        }

        // The still found before (the window showed it): the same one again
        if ($onlineEntry->resultPhotoMedia !== null && $onlineEntry->resultPhotoMedia->verifiedBytes !== null) {
            $again = OnlineResultPhotoPick::from([$onlineEntry->resultPhotoMedia], $momentMs);

            if ($again !== null) {
                return $again;
            }
        }

        $candidates = $this->mediaRepository->finishStillsBetween(
            $onlineEntry->id->toString(),
            $momentMs === null ? 0 : $momentMs - self::BEFORE_MOMENT_MS,
            PHP_INT_MAX,
        );

        return OnlineResultPhotoPick::from($candidates, $momentMs);
    }

    /**
     * A short-lived address of the still's object (a burst's whole object: the window slices the frame itself)
     */
    public function addressOf(OnlineResultStill $still): string
    {
        return $this->storage->presignGet($still->media, 15 * 60);
    }

    /**
     * The still as a JPEG file the add message takes - null when it can not be read now
     */
    public function fileOf(OnlineResultStill $still): null|UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'online-result-');

        if ($path === false) {
            return null;
        }

        $this->temporaryFiles[] = $path;

        try {
            $this->storage->downloadTo($still->media->store, $still->media->objectKey, $path);

            if ($still->isFrame()) {
                $bytes = (string) file_get_contents($path);
                $frame = substr($bytes, (int) $still->offset, (int) $still->length);

                if (strlen($frame) !== $still->length) {
                    return null;
                }

                file_put_contents($path, $frame);
            }
        } catch (\Throwable $e) {
            $this->logger->info('The finish photo of an online result could not be read - the result goes without it', [
                'media_id' => $still->media->id->toString(),
                'exception' => $e,
            ]);

            return null;
        }

        return new UploadedFile($path, 'finish.jpg', 'image/jpeg', UPLOAD_ERR_OK, test: true);
    }

    public function forget(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        $this->temporaryFiles = [];
    }

    public function reset(): void
    {
        $this->forget();
    }
}
