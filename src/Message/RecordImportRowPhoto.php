<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\DataImport\ImportRowPhoto;

/**
 * What came of the photo of one row (FetchImportPhotos) - a small transaction of its own.
 */
readonly final class RecordImportRowPhoto
{
    public function __construct(
        public string $rowId,
        public ImportRowPhoto $photo,
    ) {
    }
}
