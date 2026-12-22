<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Validator;

use Attribute;
use Symfony\Component\Validator\Constraint;

/**
 * Refuses the handful of passwords every guessing run tries first
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class NotCommonPassword extends Constraint
{
    public string $message = 'auth.password_too_common';
}
