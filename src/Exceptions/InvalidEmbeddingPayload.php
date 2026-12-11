<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * A stored embedding analysis whose vector cannot go into puzzle_embedding (Siglip2Embedding) - never shown to anybody:
 * the analysis itself is stored as it came, its vector is skipped and logged as a warning.
 */
final class InvalidEmbeddingPayload extends RuntimeException
{
}
