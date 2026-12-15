<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Fit v12 (OwnRecordModel) on the stored predictions - after FitCandidatePredictionModel, in a transaction of its own, so
 * whatever happens here costs neither that fit nor yesterday's v12.
 */
readonly final class FitOwnRecordModel
{
}
