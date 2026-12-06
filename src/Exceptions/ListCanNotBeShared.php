<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * "Only people I choose" is for custom collections and the main collection; the wishlist, unsolved, solved and
 * lend/borrow lists stay public or private (docs/features/collections/home-collection/sharing.md).
 */
final class ListCanNotBeShared extends UnprocessableEntityHttpException
{
}
