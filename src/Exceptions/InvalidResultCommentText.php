<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Empty after trimming, or longer than ResultCommentText::MAX_LENGTH (docs/features/home-feed/phase-4-comments.md
 * "Text") - the controller validates first and answers 422 with the message; this guards the handler.
 */
final class InvalidResultCommentText extends \DomainException
{
}
