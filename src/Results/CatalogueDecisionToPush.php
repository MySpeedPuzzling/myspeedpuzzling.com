<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\NotificationType;

readonly final class CatalogueDecisionToPush
{
    public function __construct(
        public string $notificationId,
        public NotificationType $type,
    ) {
    }
}
