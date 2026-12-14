<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\UnpublishBlocker;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * MoveEventToSeries into a draft series of an event that has participants, official results or linked solving times:
 * a draft never holds those - every listing that reaches events through times or participants would show its name
 * (docs/features/organizations/README.md "Drafts"). The same for a public event and a series waiting for approval: its
 * people would lose its page. An event without any of them may move there.
 */
final class EditionNotMovableIntoDraft extends ConflictHttpException
{
    /**
     * @param list<UnpublishBlocker> $blockers
     */
    public function __construct(
        readonly public array $blockers,
    ) {
        parent::__construct(sprintf(
            'The target series is not public (a draft, or waiting for approval) and the event has %s, which would be hidden. Publish the series first, or move an event without them. Nothing was changed.',
            implode(', ', array_map(static fn (UnpublishBlocker $blocker): string => $blocker->value, $blockers)),
        ));
    }
}
