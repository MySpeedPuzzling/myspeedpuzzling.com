<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one person decided about the photo of an online result on their profile (OnlineEntry::photoAnswersOf()) - null =
 * not answered: the photo goes along and their own default for new photos decides who sees it
 */
readonly final class OnlineResultPhotoAnswers
{
    public function __construct(
        public null|OnlineResultPhotoChoice $choice = null,
        public null|bool $public = null,
    ) {
    }

    public function isRemoved(): bool
    {
        return $this->choice === OnlineResultPhotoChoice::None;
    }
}
