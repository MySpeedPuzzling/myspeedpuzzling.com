<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Somebody among the chosen people is not one the player may choose (ViewerLineUps::newLineUp()) - never said who or why
 */
final class CanNotChooseEstimatesPeople extends \Exception
{
}
