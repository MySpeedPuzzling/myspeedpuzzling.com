<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

final class RankingImportFormData
{
    #[NotNull(message: 'league_ranking.import.file_required')]
    #[File(maxSize: '10m')]
    public null|UploadedFile $file = null;
}
