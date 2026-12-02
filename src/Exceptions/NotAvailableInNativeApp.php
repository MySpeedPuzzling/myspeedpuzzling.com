<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A purchase page or action requested from a native app (#[NotInNativeApp], docs/features/mobile-apps/README.md D5).
 * Answered 404: inside the app it does not exist.
 */
final class NotAvailableInNativeApp extends NotFoundHttpException
{
    public function __construct()
    {
        parent::__construct('Not available in the app.');
    }
}
