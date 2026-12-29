<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Daily (myspeedpuzzling:prune-copy-photos): the private picture of an unlisted puzzle goes when its match can not be taken back
 * any more - the puzzle left the list, nobody would ever see it again.
 */
readonly final class ForgetPicturesOfMatchedPuzzles
{
}
