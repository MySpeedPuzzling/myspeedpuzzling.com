<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PlayerYearRecapNotFound extends NotFoundHttpException
{
    public function __construct()
    {
        parent::__construct('Year recap not found');
    }
}
