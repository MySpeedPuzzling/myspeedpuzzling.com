<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Fit v13 (UsualChangeModel) on the stored predictions - after FitOwnRecordModel, in a transaction of its own, so whatever
 * happens here costs neither that fit nor yesterday's v13.
 */
readonly final class FitUsualChangeModel
{
}
