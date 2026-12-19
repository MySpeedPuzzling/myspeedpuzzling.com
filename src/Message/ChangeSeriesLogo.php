<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A new logo for a series, or none of its own (`remove`) - the league's logo (docs/features/leagues/README.md "Logo"):
 * it is stored on the league's series and every night's event without its own shows it (EventLogo). Only the logo: the
 * series' other fields stay as they are. The caller checks LEAGUE_EDIT (= the series' team). A new file wins over
 * `remove`; neither = nothing changes.
 */
readonly final class ChangeSeriesLogo
{
    public function __construct(
        public string $seriesId,
        public null|UploadedFile $logo,
        public bool $remove = false,
    ) {
    }
}
