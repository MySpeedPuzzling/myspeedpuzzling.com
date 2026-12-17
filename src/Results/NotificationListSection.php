<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\NotificationSection;

/**
 * A heading of the notifications list with the rows under it
 */
final readonly class NotificationListSection
{
    /**
     * @param non-empty-list<NotificationGroup> $groups
     * @param bool $continued the page before ended in this section: no second heading
     */
    public function __construct(
        public NotificationSection $section,
        public array $groups,
        public bool $hasNew,
        public bool $continued,
    ) {
    }
}
