<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionDisplay;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayLimitReached;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayNotFound;
use SpeedPuzzling\Web\Exceptions\DisplayPicturesNotCopied;
use SpeedPuzzling\Web\Message\AddCopiedCompetitionDisplay;
use SpeedPuzzling\Web\Message\CopyCompetitionDisplayToEvent;
use SpeedPuzzling\Web\Message\DeleteCompetitionDisplayImages;
use SpeedPuzzling\Web\Repository\CompetitionDisplayRepository;
use SpeedPuzzling\Web\Repository\CompetitionDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CopiedCompetitionDisplay;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayDesignForAnotherEvent;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayDesignSanitizer;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayDesignToCheck;
use SpeedPuzzling\Web\Services\CompetitionToolkit\DisplayImages;
use SpeedPuzzling\Web\Value\DisplayFollowMode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

/**
 * Writes nothing itself (HandledOutsideTransaction): it copies the pictures under the target's own prefix - the sanitizer
 * takes no other event's upload, and either event can be deleted without the other - and hands the finished design to
 * AddCopiedCompetitionDisplay. When that adds nothing, the copied files are deleted again.
 */
#[AsMessageHandler]
readonly final class CopyCompetitionDisplayToEventHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private CompetitionDisplayRepository $displayRepository,
        private CompetitionDivisionRepository $divisionRepository,
        private DisplayDesignSanitizer $sanitizer,
        private Filesystem $filesystem,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws CompetitionDisplayNotFound
     * @throws CompetitionDisplayLimitReached
     * @throws DisplayPicturesNotCopied
     */
    public function __invoke(CopyCompetitionDisplayToEvent $message): CopiedCompetitionDisplay
    {
        $source = $this->displayRepository->get($message->sourceDisplayId);
        $target = $this->competitionRepository->get($message->targetCompetitionId);

        // Inside one event it is DuplicateCompetitionDisplay's work
        if ($source->competition->id->equals($target->id)) {
            throw new CompetitionDisplayNotFound();
        }

        // Before any file is copied - counted again under the event's lock
        $existing = $this->displayRepository->find($message->newDisplayId->toString());

        if ($existing === null && $this->displayRepository->countOf($target) >= CompetitionDisplay::MAX_PER_COMPETITION) {
            throw new CompetitionDisplayLimitReached();
        }

        if ($existing !== null) {
            return $existing->competition->id->equals($target->id) ? new CopiedCompetitionDisplay() : throw new CompetitionDisplayNotFound();
        }

        $showsLiveResults = DisplayDesignSanitizer::usesLiveResults($source->design);
        $divisions = $this->divisionsByName($source->competition, $target);
        $divisionMissing = false;
        /** @var array<string, null|string> $copied the source's path => the copy's (null = not in the storage) */
        $copied = [];

        try {
            $design = DisplayDesignForAnotherEvent::of(
                $message->showLiveResults ? $source->design : DisplayDesignToCheck::withResultsOncePublished($source->design),
                picture: function (string $path) use ($target, &$copied): null|string {
                    if (!array_key_exists($path, $copied)) {
                        $copied[$path] = $this->copyPicture($path, $target);
                    }

                    return $copied[$path];
                },
                division: static function (string $id) use ($divisions, &$divisionMissing): null|string {
                    $divisionMissing = $divisionMissing || !isset($divisions[$id]);

                    return $divisions[$id] ?? null;
                },
                standing: static fn (string $id): string => 'auto',
            );

            // A path of the other event left in it would be refused here, not at the first save in the editor
            $design = $this->sanitizer->normaliseArray($design, $target->id->toString());

            $added = $this->messageBus->dispatch(new AddCopiedCompetitionDisplay(
                displayId: $message->newDisplayId,
                competitionId: $target->id->toString(),
                kind: $source->kind,
                name: $source->name,
                nameWhenTaken: $message->nameWhenTaken,
                locale: $source->locale,
                design: $design,
                actorPlayerId: $message->actorPlayerId,
            ))->last(HandledStamp::class)?->getResult();
        } catch (Throwable $exception) {
            $this->forget($copied);

            throw $exception;
        }

        // The same form twice at once: the other one's display stands, with its own files
        if ($added !== true) {
            $this->forget($copied);

            return new CopiedCompetitionDisplay();
        }

        return new CopiedCompetitionDisplay(
            typedTexts: DisplayDesignToCheck::typedTexts($design),
            hasOwnQrAddress: DisplayDesignToCheck::hasOwnQrAddress($design),
            roundLeftBehind: ($source->followMode === DisplayFollowMode::Pinned && $source->pinnedRound !== null) || $source->followRoundIds !== null,
            divisionMissing: $divisionMissing,
            liveResultsOff: $showsLiveResults && !$message->showLiveResults,
            picturesMissing: in_array(null, $copied, true),
        );
    }

    /**
     * @return array<string, string> the source's division id => the target's of the same name (names are unique in an event)
     */
    private function divisionsByName(Competition $source, Competition $target): array
    {
        $byName = [];

        foreach ($this->divisionRepository->ofCompetition($target) as $division) {
            $byName[mb_strtolower($division->name)] = $division->id->toString();
        }

        $divisions = [];

        foreach ($this->divisionRepository->ofCompetition($source) as $division) {
            $id = $byName[mb_strtolower($division->name)] ?? null;

            if ($id !== null) {
                $divisions[$division->id->toString()] = $id;
            }
        }

        return $divisions;
    }

    /**
     * @return null|string null = the picture is not in the storage any more
     * @throws DisplayPicturesNotCopied
     */
    private function copyPicture(string $path, Competition $target): null|string
    {
        $copyPath = DisplayImages::copyPath($path, $target->id->toString());

        if ($copyPath === null) {
            return null;
        }

        try {
            $this->filesystem->copy($path, $copyPath);

            return $copyPath;
        } catch (FilesystemException $exception) {
            if ($this->isGone($path) === false) {
                throw new DisplayPicturesNotCopied($exception);
            }

            $this->logger->warning('A display picture could not be copied to another event, it is not in the storage.', [
                'exception' => $exception,
                'path' => $path,
            ]);

            return null;
        }
    }

    private function isGone(string $path): bool
    {
        try {
            return $this->filesystem->fileExists($path) === false;
        } catch (FilesystemException) {
            return false;
        }
    }

    /**
     * @param array<string, null|string> $copied
     */
    private function forget(array $copied): void
    {
        $paths = array_values(array_filter($copied, is_string(...)));

        if ($paths !== []) {
            $this->messageBus->dispatch(new DeleteCompetitionDisplayImages($paths));
        }
    }
}
