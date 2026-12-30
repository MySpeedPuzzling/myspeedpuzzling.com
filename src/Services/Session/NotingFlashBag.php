<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Session;

use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;

/**
 * Symfony's own store of one-time messages, which also says what lay in it before a page took something
 */
final class NotingFlashBag extends FlashBag
{
    public function __construct(
        private readonly TakenMessages $taken,
    ) {
        parent::__construct();
    }

    /**
     * @param array<mixed> $default
     *
     * @return array<mixed>
     */
    public function get(string $type, array $default = []): array
    {
        if ($this->has($type)) {
            $this->taken->aboutToTake($this->peekAll());
        }

        return parent::get($type, $default);
    }

    /**
     * @return array<mixed>
     */
    public function all(): array
    {
        if ($this->peekAll() !== []) {
            $this->taken->aboutToTake($this->peekAll());
        }

        return parent::all();
    }
}
