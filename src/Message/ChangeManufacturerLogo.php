<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\MergeDecisionSource;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A brand's logo, its first or a better one (docs/features/internal-api.md "Brands").
 */
readonly final class ChangeManufacturerLogo
{
    public function __construct(
        public string $manufacturerId,
        public string $reviewerId,
        public UploadedFile $logo,
        public MergeDecisionSource $decisionSource,
        public null|string $decisionNote = null,
    ) {
    }
}
