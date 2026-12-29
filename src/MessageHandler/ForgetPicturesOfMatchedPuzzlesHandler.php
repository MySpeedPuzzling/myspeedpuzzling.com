<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\UnlistedPairing;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\ForgetPicturesOfMatchedPuzzles;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * docs/features/data-import/unlisted-puzzles.md "Added by hand": until then the Undo of the match brings the puzzle back to the list,
 * with its picture. One that something unlisted is still left on stands on the list and keeps it.
 */
#[AsMessageHandler]
readonly final class ForgetPicturesOfMatchedPuzzlesHandler
{
    public function __construct(
        private UnlistedPuzzleRepository $unlistedRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int puzzles whose picture is gone
     */
    public function __invoke(ForgetPicturesOfMatchedPuzzles $message): int
    {
        $files = [];
        $forgotten = 0;

        foreach ($this->unlistedRepository->withAPictureMatchedBefore($this->clock->now()->modify(sprintf('-%d days', UnlistedPairing::UNDO_DAYS))) as $puzzle) {
            // An Undo tapped in the last minute of the 30 days may still be at work
            if ($this->unlistedRepository->holdsSomethingUnlisted($puzzle) || $this->unlistedRepository->workingPairingOf($puzzle) !== null) {
                continue;
            }

            $files = [...$files, ...$puzzle->pictureForgotten()];
            $forgotten++;
        }

        // After the commit: a turn that is rolled back must not lose the files
        if ($files !== []) {
            $this->messageBus->dispatch(new DeleteCopyPhotoObjects($files), [new DispatchAfterCurrentBusStamp()]);
        }

        return $forgotten;
    }
}
