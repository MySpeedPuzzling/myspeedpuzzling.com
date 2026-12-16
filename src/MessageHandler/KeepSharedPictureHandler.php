<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\KeepSharedPicture;
use SpeedPuzzling\Web\Services\ResultPicture\SharedPictures;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class KeepSharedPictureHandler
{
    public function __construct(
        private SharedPictures $sharedPictures,
    ) {
    }

    public function __invoke(KeepSharedPicture $message): null|string
    {
        return $this->sharedPictures->keep($message->content);
    }
}
