<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The person withdrew their consent to the evidence photos of this entry (WithdrawOnlineMediaConsent) - no new upload
 * is taken (`media_consent_withdrawn`; the phone's outbox drops the item as refused). An HTTP exception, so
 * UnwrapHttpExceptionMiddleware hands it to the controller as itself.
 */
final class OnlineMediaConsentWithdrawn extends ConflictHttpException
{
}
