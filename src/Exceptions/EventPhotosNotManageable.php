<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Only the event's team (CompetitionEditVoter::COMPETITION_EDIT) or an admin manages its photos - for anybody else the
 * action is not found (docs/features/galleries.md D11)
 */
final class EventPhotosNotManageable extends NotFoundHttpException
{
}
