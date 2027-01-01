<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Value\PlainNumber;
use SpeedPuzzling\Web\Value\ShowAll;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What stands under a list after its next rows came (templates/_show_more.html.twig), as ready texts and addresses for the script
 * that puts them there (puzzle_load_more_controller.js)
 */
readonly final class EndOfList
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param callable(bool $all): string $address of the rows after these
     *
     * @return array{hasMore: bool, nextUrl: null|string, allUrl: null|string, buttonLabel: string, countLabel: string}
     */
    public function after(int $shown, int $total, int $step, callable $address): array
    {
        $left = max(0, $total - $shown);

        return [
            'hasMore' => $left > 0,
            'nextUrl' => $left > 0 ? $address(false) : null,
            'allUrl' => $left > $step && $total <= ShowAll::UP_TO ? $address(true) : null,
            'buttonLabel' => $this->translator->trans('show_more_end.step', ['%count%' => min($step, $left)]),
            'countLabel' => $this->translator->trans('show_more_end.count', [
                '%shown%' => PlainNumber::format($shown),
                '%total%' => PlainNumber::format($total),
            ]),
        ];
    }
}
