<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\ResultPhotos\ResultCardPhoto;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `result_card_editor_key(time_id)` - the `?e=` of a result's share card for whoever may edit it (ResultCardPhoto):
 * only a template that already shows the result's own actions (`_time_actions_menu.html.twig`) asks for it.
 */
final class ResultCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ResultCardPhoto $resultCardPhoto,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('result_card_editor_key', fn (string $timeId): string => $this->resultCardPhoto->editorKey($timeId)),
        ];
    }
}
