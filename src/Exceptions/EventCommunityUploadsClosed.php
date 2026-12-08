<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A Community upload to an event that takes none (docs/features/galleries.md §4.2, §4.5): Community uploads are switched
 * off (EVENT_COMMUNITY_UPLOADS) or the event is not publicly visible - not found, like any page of a draft
 */
final class EventCommunityUploadsClosed extends NotFoundHttpException
{
}
