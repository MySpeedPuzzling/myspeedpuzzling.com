<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * One switch or selector of Customize feed, saved on change (D-design 3) - also "Show fewer like this", its Undo and
 * "Stop showing these" of "Someone was faster than you", which move the same visible settings (D7, D-beat)
 */
readonly final class ChangeFeedSetting
{
    public const string FINISHES_FROM = 'finishes_from';
    public const string PIECES = 'pieces';
    // The chip Home opens on (the chip row, not Customize)
    public const string CHIP = 'chip';
    // + 'kind:<FeedCardKind value>'

    /**
     * @param string|list<string> $value
     */
    public function __construct(
        public string $playerId,
        public string $setting,
        public string|array $value,
    ) {
    }
}
