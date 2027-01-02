<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Events\StopwatchChanged;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Services\StopwatchNews;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Whatever way a stopwatch was changed, the pages of the others in it hear of it. Everybody else's costs nothing here: the
 * entity is the one just changed, and it says by itself that nobody is to be asked for
 */
#[AsMessageHandler]
readonly final class TellOthersOfStopwatchChange
{
    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private StopwatchNews $stopwatchNews,
    ) {
    }

    public function __invoke(StopwatchChanged $event): void
    {
        $stopwatch = $this->stopwatchRepository->find($event->stopwatchId->toString());

        if ($stopwatch === null) {
            return;
        }

        // Anybody in it may have been the one who tapped: who did knows it already, and the page sees that it does
        if ($stopwatch->kind === StopwatchKind::Together) {
            $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), tappedAtMs: $stopwatch->tappedAtMs);

            return;
        }

        if ($stopwatch->isShared()) {
            $this->stopwatchNews->tell($stopwatch, $this->stopwatchPersonRepository->withThoseGone($stopwatch), except: $stopwatch->player);

            return;
        }

        // Just begun with the common start: whoever began it, or joined, tells the others once for all the clocks
        if ($stopwatch->hasCommonStart() === false || self::hasJustBegun($stopwatch)) {
            return;
        }

        $person = $this->stopwatchPersonRepository->withClock($stopwatch);

        if ($person?->isJoined() === true) {
            $this->stopwatchNews->tell($person->stopwatch, $this->stopwatchPersonRepository->withThoseGone($person->stopwatch), except: $stopwatch->player);
        }
    }

    private static function hasJustBegun(Stopwatch $stopwatch): bool
    {
        return $stopwatch->status === StopwatchStatus::Running && $stopwatch->lapCount() === 1;
    }
}
