<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use SpeedPuzzling\Web\Value\OnlineJoinRefusal;

/**
 * The join link refused a join (JoinOnlineRoundHandler) - thrown before anything changed. $memberIndex names the
 * partner field a form mistake is about (0 = the first partner), null = the whole form.
 */
final class OnlineJoinRefused extends \Exception
{
    public function __construct(
        public readonly OnlineJoinRefusal $refusal,
        public readonly null|int $memberIndex = null,
    ) {
        parent::__construct(sprintf('Joining refused (%s)', $refusal->value));
    }
}
