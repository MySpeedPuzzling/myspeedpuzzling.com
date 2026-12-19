<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class CollectUserFeedback
{
    /**
     * @param list<string> $screenshotTokens PhotoStash tokens of the player's screenshots - attached to the e-mail
     * @param int $lostScreenshots screenshots the player added that could not even be kept - the e-mail says so
     * @param string $platform where it was sent from, as people read it: "Web", "iOS App 1.2.1 (1600)", "Android App …"
     */
    public function __construct(
        public string $url,
        public string $message,
        public array $screenshotTokens = [],
        public int $lostScreenshots = 0,
        public string $platform = 'Web',
    ) {
    }
}
