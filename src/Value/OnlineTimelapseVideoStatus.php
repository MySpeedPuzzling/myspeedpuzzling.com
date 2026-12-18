<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A time-lapse video's state (venue.md §5): taken by the worker (`rendering`), in the own bucket (`ready`), or not made
 * (`failed` - recorded, tried again only by a later trigger while OnlineTimelapseVideo::MAX_ATTEMPTS is not reached)
 */
enum OnlineTimelapseVideoStatus: string
{
    case Rendering = 'rendering';
    case Ready = 'ready';
    case Failed = 'failed';
}
