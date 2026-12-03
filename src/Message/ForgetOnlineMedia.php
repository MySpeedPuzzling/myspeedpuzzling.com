<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The rows of evidence objects already deleted from object storage (DeleteOnlineMediaOfParticipantHandler) - their
 * completeness checks cascade with them.
 */
readonly final class ForgetOnlineMedia
{
    /**
     * @param list<string> $mediaIds at most DeleteOnlineMediaOfParticipantHandler::BATCH_SIZE
     */
    public function __construct(
        public array $mediaIds,
    ) {
    }
}
