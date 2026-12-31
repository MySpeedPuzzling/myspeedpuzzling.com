<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Value\RememberedFilters;
use SpeedPuzzling\Web\Value\RememberedLists;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * "Remember my filters" (docs/design-system/filters.md) on a list everybody can open: the marketplace, the puzzle database, a puzzle's
 * times, the MSP Rating, and on one's Insights, for whoever is signed in. Nothing of it is private and nothing is ever "added", so there is less to it than on one's own results
 * (PlayerSolvedPuzzles). The browser's part: remembered_list_controller.js, remembered_lists.js.
 */
trait RemembersFilters
{
    /** What the browser kept, handed over once by a page it loaded itself. A visit inside the site has it in the page's request */
    #[LiveProp(writable: true)]
    public string $toOpen = '';

    /** The list (listNow()) that opened with the filters from last time: the page says so while it is this one */
    #[LiveProp]
    public string $openedList = '';

    private null|RememberedFilters $fromTheRequest = null;

    private bool $opensAsLastTime = false;

    /** With them, but it is no opening: a reload, or a pull to refresh in the apps. A board says it all the same */
    private bool $isShownAgain = false;

    /** Its name in the browser, assets/remembered_lists.js */
    abstract private function rememberedAs(): string;

    /** Whose browser keeps it, null = this page remembers nothing */
    abstract private function rememberedFor(): null|string;

    /** The list's filters and order in one word: another list, another word */
    abstract private function listNow(): string;

    /** @return array<string, mixed> as the page's address says them, without what was typed */
    abstract private function filtersToRemember(): array;

    /** A search that changes the filters by coming or going. Where it leaves them alone: false */
    abstract private function isSearched(): bool;

    /**
     * Before the component checks its filters: these are checked like the ones of a tap
     */
    private function takeWhatWasRemembered(): null|RememberedFilters
    {
        $kept = $this->fromTheRequest ?? ($this->toOpen === '' ? null : RememberedFilters::fromJson($this->toOpen));
        $this->fromTheRequest = null;
        $this->toOpen = '';
        $player = $this->rememberedFor();
        $this->opensAsLastTime = $kept !== null && $player !== null && $kept->isOf($player);
        $this->isShownAgain = $kept?->again === true && in_array($this->rememberedAs(), RememberedLists::ALWAYS_SAID, true) === false;

        return $this->opensAsLastTime ? $kept : null;
    }

    /**
     * After the checks. Changed and changed back is no longer the list from last time
     */
    private function sayWhetherItIsAsLastTime(): void
    {
        $this->openedList = ($this->opensAsLastTime && $this->isShownAgain === false) || $this->isAsLastTime() ? $this->listNow() : '';
        $this->opensAsLastTime = false;
    }

    public function isAsLastTime(): bool
    {
        return $this->openedList !== '' && $this->openedList === $this->listNow();
    }

    /**
     * For filters/_remember.html.twig. `seen` never changes: nobody adds anything here that has to be in sight
     *
     * @return null|array{player: string, list: string, seen: array{newest: string, rows: int}}
     */
    public function getRemember(): null|array
    {
        $player = $this->rememberedFor();

        return $player === null ? null : ['player' => $player, 'list' => $this->rememberedAs(), 'seen' => ['newest' => '', 'rows' => 0]];
    }

    /**
     * What the browser keeps when they change something. `typed`: a search came or went, which is no change of the filters
     *
     * @return array{chosen: string, private: null, opened: bool, typed: bool}
     */
    public function getRememberedState(): array
    {
        return [
            'chosen' => http_build_query($this->filtersToRemember()),
            'private' => null,
            'opened' => $this->isAsLastTime(),
            'typed' => $this->isSearched(),
        ];
    }
}
