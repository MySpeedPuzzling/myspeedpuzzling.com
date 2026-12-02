<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\ContentReportReason;

final class ContentReportFormData
{
    public null|ContentReportReason $reason = null;
    public null|string $details = null;
}
