<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Remember my filters" on a page whose address is its filters: what its template and remembered_page_controller.js need to know
 */
final readonly class RememberedPage
{
    /**
     * @param list<string> $places every address that is this page without a filter: one switch is for all of them
     */
    public function __construct(
        private string $player,
        private string $list,
        /** The filters that are on, as the address says them */
        public string $chosen,
        /** They came from the browser, not from the address */
        public bool $isFromLastTime,
        /** This page as a link of its own would say it */
        public string $address,
        private array $places,
    ) {
    }

    /**
     * For filters/_remember.html.twig. `seen` never changes: nobody adds anything here that has to be in sight
     *
     * @return array{player: string, list: string, seen: array{newest: string, rows: int}}
     */
    public function switch(): array
    {
        return ['player' => $this->player, 'list' => $this->list, 'seen' => ['newest' => '', 'rows' => 0]];
    }

    /**
     * @return array{chosen: string, private: null, opened: bool}
     */
    public function state(): array
    {
        return ['chosen' => $this->chosen, 'private' => null, 'opened' => $this->isFromLastTime];
    }

    // An address has no space in it, so one line holds them all
    public function places(): string
    {
        return implode(' ', $this->places);
    }
}
